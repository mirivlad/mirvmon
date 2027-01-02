# Архитектура MirvMon

## Принципы

- наблюдаемые серверы работают за NAT и инициируют исходящие HTTPS-запросы;
- production deployment состоит ровно из контейнеров `app` и `db`;
- TLS и публичный домен принадлежат внешнему nginx;
- прикладной код не зависит от FrankenPHP, Caddy API или worker mode;
- числовые временные ряды и JSON-снимки процессов хранятся раздельно;
- сетевые уведомления не выполняются в транзакции приёма метрик;
- токены и пароли не имеют встроенных значений по умолчанию.

## Контейнеры и трафик

```text
┌────────────────┐  outbound HTTPS   ┌────────────────┐
│ MirvMon agents ├──────────────────►│ внешний nginx  │
└────────────────┘                   └───────┬────────┘
                                             │ HTTP, trusted proxy headers
                                             ▼
                                    ┌──────────────────┐
браузер ───────── HTTPS ───────────►│ app / FrankenPHP│
                                    └────────┬─────────┘
                                             │ PDO PostgreSQL
                                             ▼
                                    ┌──────────────────┐
                                    │ db / TimescaleDB │
                                    └──────────────────┘
```

`app` слушает container port 8080 и по умолчанию публикуется на
`127.0.0.1:8080`. `db` находится только во внутренней Compose network.

FrankenPHP запускается в classic mode. `public/index.php` только загружает
autoload и вызывает `Bootstrap`; создание контейнера, маршруты и middleware
находятся в `src/Application`.

## HTTP-ядро

Основные уровни:

```text
public/index.php
  └─ Bootstrap
      ├─ Container (ленивые зависимости)
      └─ AppFactory
          ├─ routes/controllers
          ├─ authentication and CSRF
          ├─ request/session limits
          ├─ trusted proxy normalization
          └─ stable error responses
```

Ключевые правила:

- HTML-ошибки и API-ошибки имеют стабильные форматы, детали исключений скрыты;
- каждый ответ получает `X-Request-ID` и security headers;
- executable inline scripts используют уникальный CSP nonce на каждый ответ;
  event-handler attributes и `script-src 'unsafe-inline'` запрещены;
- forwarded host/scheme принимаются только от доверенной сети;
- session ID меняется после входа и первоначальной настройки;
- cookies имеют `HttpOnly`, `SameSite=Lax`, а через HTTPS также `Secure`;
- POST/PUT/PATCH/DELETE защищены серверным CSRF-токеном;
- logout, delete, resolve, token regeneration и test notification не используют
  GET;
- `/api/v1/agent/{id}/processes` требует пользовательскую аутентификацию;
- `/livez` проверяет web runtime, `/readyz` — также БД.

## Данные

PostgreSQL 17 + TimescaleDB 2.28:

- relational: `users`, `server_groups`, `servers`, `metric_names`,
  `metric_thresholds`, `agent_tokens`, `installer_tokens`, `agent_configs`,
  `service_status`, `alerts`, `observations`, `notification_settings`, `app_settings`;
- idempotency: `ingested_samples`;
- current read model: `current_metric_values`;
- hypertables: `metric_samples`, `process_snapshots`, `website_probe_samples`,
  `storage_health_samples`;
- delivery: `notification_outbox`;
- security/audit support: `login_attempts`, `schema_migrations`.

Числовые метрики находятся в `metric_samples` как `DOUBLE PRECISION`.
Процессы находятся в `process_snapshots` как `JSONB`, поэтому они не загрязняют
числовые агрегаты. Состояние RAID/SMART хранится отдельно в
`storage_health_samples` (history hypertable) и `storage_health_current`
(последний снимок), не смешиваясь с числовыми метриками.

`current_metric_values` содержит ровно одну последнюю точку на пару
server/metric. Ingestion обновляет её только более новым `(sample_time,
sample_id)`. Dashboard читает этот компактный read model, а не сканирует
историю hypertable.

Непрерывные агрегаты:

- `metric_samples_hourly`;
- `metric_samples_daily`.

Raw samples и process snapshots хранятся 60 дней, hourly aggregates — 730
дней. Старые chunks переводятся в columnstore политикой TimescaleDB.

SQL-миграции в `migrations/` применяет `bin/migrate`. Runner удерживает
PostgreSQL advisory lock, выполняет файл транзакционно и сохраняет checksum.
Healthcheck БД отличает временный postmaster этапа `initdb/tune` от основного
процесса PID 1, поэтому приложение не стартует в коротком окне перезапуска
TimescaleDB.

## Агентский поток

Агент собирает CPU, RAM, диски, сеть, температуру, uptime, изменившиеся
состояния сервисов и ограниченный снимок процессов. Он отправляет envelope
`version=2` с UUID `sample_id`, UTC `sample_time`, числовыми `metrics` и
credential в HTTPS body на публичный `POST /api/v1/metrics`.

Целевая последовательность ingestion:

1. проверить agent token и envelope;
2. зарегистрировать `(server_id, sample_id)` для идемпотентности;
3. разрешить metric IDs одним batch-запросом;
4. записать sample rows и optional snapshot;
5. обновить changed service states и `last_metrics_at`;
6. создать alert/outbox rows только при переходе состояния;
7. завершить HTTP без ожидания Telegram/SMTP.

Фоновые процессы выбирают outbox через `FOR UPDATE SKIP LOCKED`, выполняют
доставку с ограниченными retry и обрабатывают offline transitions. Отдельный
`observation-worker` bulk-чтением истории строит server-local baselines и disk
trends, записывает advisory observations и не участвует в agent ingestion path. При разрыве
соединения с БД worker отбрасывает весь PDO-dependent object graph и создаёт
новое соединение после паузы; неизвестная программная ошибка завершает процесс
для контролируемого restart через supervisor.

## Проактивный анализ

`observations` отделены от `alerts`: incident означает уже наступившее пороговое/availability-событие, observation — необычное поведение или прогноз обслуживания до порога. Analyzer не меняет thresholds и не выполняет remediation.

CPU/RAM `level_shift_v2` сравнивает свежие 5-minute buckets с contextual baseline из последних 56 дней hourly aggregates: lower envelope строится по историческим hourly minima, median — по hourly averages, upper envelope — по hourly maxima, чтобы регулярная внутридневная волатильность не исчезала из модели после усреднения. Контекст вычисляется в `APP_TIMEZONE`: тот же weekday и час с окном ±1 имеет приоритет, затем weekday/weekend + час, затем hour-of-day; одной общей медианы недостаточно для создания anomaly. Если contextual history ещё не созрела, detector остаётся невооружённым. Disk detector перед анализом объединяет mount aliases одного filesystem по совпадающим `disk_total_gb_*`, current usage и hourly history, затем берёт canonical `disk_used_*`, отбрасывает историю до последней заметной очистки и оценивает текущий линейный trend с quality gate. Детекторы возвращают versioned fingerprint и explainable evidence, достаточный для UI/notification без повторного вычисления объяснения.

Lifecycle использует `active`, `handled`, `accepted_normal`, `resolved`, но identity различается по типу observation. Prediction остаётся fingerprint-driven. Для anomaly fingerprint описывает обучаемый pattern, а текущий episode определяется open row для `server + metric + detector`: изменение value band обновляет ту же row и не создаёт новое уведомление. `handled` означает проверенный текущий episode и не обучает normal pattern; после recovery следующий episode создаётся отдельно и снова может уведомить. Для `level_shift_v2` generic missing-grace не используется: состояние `elevated` сохраняет episode, `incident_owned` передаёт приоритет обычному alert pipeline без закрытия observation, а `clear` требует часа последовательных 5-minute buckets ниже recovery boundary текущего contextual baseline. Это позволяет плановой смене ночного/дневного режима завершить старый episode только после устойчивого часа, а не мгновенно на границе контекста. `accepted_normal` для v2 сопоставляется по weekday/hour и ограниченному value range; maintenance/DR/data gap не считается recovery. Observation outbox jobs используют `observation_id` и существующий recipient resolution, не создавая fake alert row. Formatter при наличии `PUBLIC_BASE_URL` добавляет direct server link и, для observation, отдельный observation anchor.

## URL и установщики

Канонический URL берётся из `PUBLIC_BASE_URL`. Если он не задан, URL
определяется по текущему запросу после trusted-proxy normalization. В коде нет
предустановленного домена.

Для Linux и Windows создаются независимые installer credentials: каждый
одноразовый и действует один час. Linux погашает credential при выдаче скрипта.
Windows EXE можно повторно скачать в течение срока действия; credential
погашает только нативный `POST /api/v1/agent/install` после проверки целевой ОС.
Ответ содержит текущий permanent agent token и не меняет его. Новый token
создаётся только после явного отзыва администратором; тогда прежний сразу
становится недействительным. Permanent token хранится на сервере только как
SHA-256 hash и никогда не попадает в query string или Windows EXE.

Агент использует outbound HTTPS, стандартные proxy environment variables и
локальную bounded persistent retry queue; входящий сетевой доступ ему не нужен.
Та же модель используется для распределённых website probes: сервер возвращает
назначенные `probe_jobs` в обычном config poll, агент планирует их независимо от
частоты host metrics и кладёт результаты в тот же version-2 envelope/queue.
Центральный `website-check-worker` остаётся встроенной probe point; raw result
каждой выбранной точки хранится отдельно, а transport state вычисляется по
site-level failure quorum перед существующим `3 failures / 2 successes` state
machine. Отдельного listener, daemon или Compose service для probes нет.
Рядом с queue сохраняется `health.json` с последним безопасным состоянием;
transport errors разделяются на auth, DNS, timeout/network, TLS, server и local
configuration/runtime categories, чтобы работающий service не маскировал
неработающую доставку. На Linux процесс работает под отдельным
`mirvmon-agent`, на Windows code и state разделены между `Program Files` и
`ProgramData`.

Linux runtime — статический Go 1.26.12 x64 binary. Windows 10/11 и Server 2016+
используют ту же версию Go; Windows 7 SP1/8/8.1 и Server 2008 R2 SP1/2012/2012
R2 — Go 1.20.14 x64 binary. Сервер динамически собирает неподписанный
персонализированный NSIS EXE с обеими catalog-verified сборками,
`bootstrap.json` и короткоживущим credential. Скриптов в пакете нет. NSIS
выбирает binary по версии Windows и напрямую запускает его `install-windows`;
выбранный Go-процесс нативно проверяет точную версию ОС, получает конфигурацию
по HTTPS, проверяет manifest size/SHA-256 и binary identity, мигрирует
старые configuration/queue в staging и проверяет результат. Только после этого
он отключает от повторного запуска и останавливает старый runtime, повторяет
миграцию уже неподвижной очереди, переключает state и регистрирует либо
перенастраивает Windows service через SCM. Запуск проверяется через SCM, а post-commit
ошибка восстанавливает service metadata и файлы из transaction rollback copy.

Начиная с `v0.4.3`, envelope также сообщает точный artifact key и capability
`self_update_v1`. Администратор создаёт одну typed-команду обновления для одного
сервера; она хранится в `agent_update_commands` и возвращается агенту при его
обычном outbound config poll. Состояния монотонны: `pending`, `accepted`,
`downloading`, `installing`, `awaiting_restart`, затем `succeeded` либо
`failed`. Последующий envelope с target version (либо более новой) и точным artifact является
авторитетным подтверждением результата и завершает команду как `succeeded` из
любой стадии, в том числе после ручной установки. При старте уже установленной
target version агент не повторяет обновление, а завершает локальный stale state
и продолжает отправку метрик.

Config poll дополнительно устраняет устаревшую активную команду: repository под
row lock переводит старый `pending` в `failed/target_superseded`, но не создаёт
новый UUID автоматически. Агент мог сохранить local `accepted` до неуспешного
HTTP-report, поэтому безопасная новая команда создаётся только явным повтором
администратора после local cleanup. Состояния `accepted` и далее сервер не
меняет, потому что обновление уже могло начаться на наблюдаемом узле.

Команда содержит UUID, target version, allowlisted artifact key, размер и
SHA-256. URL и исполняемый текст отсутствуют. Public artifact скачивается с
того же origin без permanent token; Bearer используется только для config и
progress endpoints. Linux path/one-shot unit отделяет непривилегированную
загрузку от root-замены. Windows helper является копией доверенного текущего
бинарника. Обе реализации ожидают health target version и возвращают один
rollback binary при неуспешном старте.

Замена установленного бинарника атомарна и не оставляет окна без исполняемого
файла: `.previous` — независимая синхронизированная копия, POSIX `rename`
сопровождается fsync каталога, Windows использует write-through `MoveFileEx`.
Durable-журнал `.update-transaction` с SHA-256 previous/target пишется до
остановки службы и сохраняется до подтверждённого восстановления файла и
службы. Замена и recovery сериализуются эксклюзивным процессным lock-файлом
(flock/LockFileEx), который освобождается ОС при kill, имеет bounded wait и
защищает активную транзакцию от ложного rollback. Recovery выполняется
доверенным helper `<installed>-recovery` через `recover-update`: Linux
launcher/update-service, SysV watcher и boot unit с `[Install]`
`WantedBy=multi-user.target` и `ConditionPathExists` журнала, Windows watchdog,
SCM failure actions (`--ensure-service` для restart без журнала) и boot task.
Privileged entry автоматически мигрирует launcher/unit/watcher существующих
установок до новой транзакции (Systemd напрямую или через privileged transient
unit при read-only sandbox; SysV переписывает и перезапускает watcher; Windows
обновляет service recovery actions/task). Recovery не зависит от сети, новой
команды, staged или работоспособности нового бинарника и может вернуть
`.previous` старой версии; незавершённая подготовка откатывает `.previous`, а
подтверждённая committed-транзакция завершается без отката. Rollback и recovery
сначала атомарно восстанавливают и проверяют файл `.previous`, затем
перезапускают и проверяют службу, отдельно сообщая ошибку её запуска; при
неподтверждённой службе или неоднозначном timeout остановки журнал
сохраняется. Проверка `version` кандидата и команды управления службой/ожидания
SCM ограничены по времени, а Unix-команды завершаются вместе с process group.

## Уведомления

Telegram и SMTP являются независимыми transports. Telegram proxy применяется
только к Telegram channel и поддерживает `http`, `https`, `socks4`, `socks4a`,
`socks5`, `socks5h`. Bot token и proxy password шифруются с использованием
`APP_KEY`; тем же ключом защищён SMTP password. UI не возвращает сохранённые
секреты открытым текстом. SMTP и Telegram используют проверку TLS и ограниченные
connect/request timeouts. Тестовая отправка проходит через тот же outbox и
worker, что production-события.

## Масштабирование

- dashboard reads выполняются set-based, без запроса на каждую карточку;
- current values читаются из `current_metric_values`, поэтому объём истории не
  влияет на dashboard query;
- интервалы до 48 часов читаются из raw hypertable, до 90 дней — из hourly
  aggregate, более длинные — из daily aggregate;
- ingestion и notification delivery разделены;
- observation analysis выполняется set-based/bulk queries, а не запросом на каждый сервер;
- один `app` контейнер содержит web runtime и управляемые supervisor workers, включая `observation-worker`.

Website monitoring использует тот же границу: один `app` запускает
централизованный `website-check-worker`, а production Compose по-прежнему имеет
ровно `app` и `db`. Native agent не выполняет website probes. Текущая сводка
читает `website_state` и `website_endpoint_state`; карточка сайта дополнительно
вычисляет доступность за 24 часа по raw `website_check_samples`. Исторические
графики используют raw данные и hourly/daily aggregates с
retention ориентиром 30 days / 365 days. Internal targets разрешены лишь в
trusted-admin модели и проходят SSRF/redirect проверки. RDAP — основной источник
domain expiry, WHOIS — fallback; self-signed TLS является явным предупреждением.

Bootstrap, Font Awesome, Chart.js, Hammer.js и chart zoom plugin фиксируются
через npm lockfile, но готовые bundles входят в image и обслуживаются самим
приложением. Production-контейнер не содержит Node.js и не зависит от CDN.
Persistent `/app/var` используется для runtime-state; Twig cache очищается
entrypoint при старте нового контейнера, чтобы не переживать обновление image.

`bin/benchmark-dashboard` воспроизводимо проверяет set-based query на 50 и
1000 синтетических серверах. Все benchmark fixtures создаются в транзакции и
откатываются.

При росте нагрузки application image остаётся stateless относительно БД.
Ограничение двумя контейнерами относится к стандартному deployment, поэтому
отдельные broker/cache компоненты не требуются.
