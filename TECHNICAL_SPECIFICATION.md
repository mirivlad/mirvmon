# Техническая спецификация MirvMon

## Назначение

MirvMon принимает push-метрики серверов, отображает их текущее и историческое
состояние, создаёт алерты и проактивные наблюдения, доставляет уведомления. Система предназначена для
публичной публикации и собственного production-использования, а не для
одноразового прототипа.

## Обязательный стек

| Слой | Требование |
|---|---|
| Runtime | PHP 8.5, Slim 4, Twig 3 |
| Primary HTTP adapter | FrankenPHP 1.12 classic mode |
| Database | PostgreSQL 17 + TimescaleDB 2.28 |
| Agent | native Go: 1.26.12 для modern x64; 1.20.14 для Windows 7/8/8.1 и Server 2008 R2/2012/2012 R2 x64 |
| UI | Bootstrap 5, Chart.js 4, локально закреплённые assets |
| Deployment | два контейнера: `app`, `db` |
| TLS | внешний nginx reverse proxy |

Application/domain code должен оставаться переносимым на nginx + PHP-FPM.

## Функциональные требования

### Пользователи и безопасность

- стандартные логин и пароль отсутствуют;
- первый administrator создаётся через `/setup` с `SETUP_TOKEN`;
- после создания первого пользователя повторный bootstrap запрещён;
- password hashing использует `password_hash()` и автоматический rehash;
- login attempts ограничиваются по username и HMAC источника;
- session ID меняется после login/setup;
- состояние изменяется только небезопасными HTTP verbs с CSRF;
- API возвращает JSON 4xx/5xx без stack trace и секретных значений;
- forwarded headers доверяются только явно заданным proxy networks.
- роли имеют явную иерархию: `user` — read-only наблюдатель, `operator` — эксплуатационные
  действия (maintenance, thresholds/services, resolve alerts, agent config), `admin` —
  структурные изменения, users/system/DR и любые agent credentials/update actions;
- backend-решения `admin`/`operator` используют единый `RolePolicy`; route middleware и
  defensive controller checks не содержат собственных расходящихся матриц ролей;

### Серверы и группы

- CRUD групп и серверов;
- per-server offline timeout и notification policy;
- per-metric warning/critical threshold и duration;
- управление monitored services;
- отображение current state, active alerts, proactive observations и last sample time.

### Метрики

Protocol v2 envelope должен содержать:

- `version=2`;
- `sample_id` — UUID;
- `sample_time` — UTC timestamp, не старше семи дней и не более чем на пять
  минут в будущем;
- `token` — agent credential только в HTTPS body;
- `agent_version` и `os_version` — версии агента и ОС, если агент их знает;
- `agent_artifact` — allowlisted build key, а `agent_capabilities` — bounded
  список возможностей; `v0.4.3+` сообщает `self_update_v1`;
- `metrics` — до 100 конечных чисел с именами
  `^[a-z][a-z0-9_]{0,99}$`; пустой объект допустим только вместе с
  `probe_results` или `storage_health`;
- optional `process_snapshot` не более 64 KiB, до 20 процессов в каждом top;
- optional `services` — до 500 изменившихся состояний;
- optional `storage_health` — bounded RAID/SMART снимок до 32 KiB (до 64
  массивов и 64 накопителей), с явными `unsupported`, `no_access`, `unknown`,
  `degraded` и `failed` статусами, необязательным хешированным stable id и
  freshness/alert-правилами сервера; старые агенты его не отправляют.

Повторная доставка одного sample не создаёт повторных rows, alerts или
notifications. Запоздалый допустимый sample записывается в историю, но не
откатывает `current_metric_values`, состояние сервисов или алерты. Время сервера
не заменяет accepted sample timestamp.

### Агент

- только исходящие HTTPS-запросы, без polling агента извне;
- URL сервиса задаётся `PUBLIC_BASE_URL` либо origin установщика;
- Linux и Windows installers;
- отдельный непривилегированный пользователь на Linux;
- TLS verification включена по умолчанию;
- proxy environment поддерживается HTTP client;
- persistent retry queue ограничена 1000 пакетами, записывается атомарно с
  режимом `0600` и переживает restart;
- Linux installer поддерживает systemd x64 Debian 11+, Ubuntu 20.04+,
  CentOS/RHEL/Oracle Linux 7+, AlmaLinux/Rocky Linux 8+ и NethServer 7;
- Windows 10/11 и Server 2016/2019/2022/2025 используют Go 1.26.12; Windows 7
  SP1/8/8.1 и Server 2008 R2 SP1/2012/2012 R2 — Go 1.20.14; Windows Server
  2008 без R2 и x86 системы исключены;
- единый неподписанный Windows EXE собирается NSIS на сервере и содержит обе
  catalog-verified x64-сборки, защищённый `bootstrap.json` и отдельный одноразовый
  activation credential, но не permanent agent token и не PowerShell/BAT;
- URL скачивания Windows installer содержит только одноразовый download ticket:
  он погашается при первом успешном начале генерации EXE, после чего сервер
  выпускает отдельный часовой activation credential; ticket и activation secret
  имеют разные таблицы/назначение и не взаимозаменяемы;
- NSIS выбирает совместимый EXE и напрямую вызывает `install-windows`;
  выбранный Go-процесс получает конфигурацию через HTTPS и выполняет всю
  локальную транзакцию;
- native installer назначает ACL через well-known SID `S-1-5-18` и
  `S-1-5-32-544`, проверяет все критические Windows API/native operations и
  сохраняет старый runtime неизменным до успешных `check` и `migrate`;
- commit legacy-установки сохраняет timestamped backups, проверяет Windows
  service `Running` через SCM и выполняет rollback файлов/service metadata при
  post-commit ошибке;
- старые EOL ОС поддерживаются только как compatibility target агента и не
  считаются безопасными production platform;
- конфигурация и queue записываются атомарно с ограниченными правами;
- `health.json` рядом с queue хранит безопасный operator-visible state, времена
  последней коллекции/доставки и очищенный `last_error`;
- transport failures классифицируются как `authentication_error`, `dns_error`,
  `network_timeout`, `network_error`, `tls_error`, `server_error`,
  `configuration_error` или `runtime_error`;
- логи и диагностические сообщения не содержат token, proxy credential или URL
  query secrets.

Удалённое обновление:

- первый capable release — `v0.4.3`; старые версии требуют одно ручное
  обновление установщиком;
- admin создаёт одиночную команду через CSRF-protected
  `POST /servers/{id}/agent/update`;
- массовое действие `POST /servers/agents/update-outdated` не вводит отдельный
  rollout: оно повторяет тот же request flow только для устаревших compatible
  `self_update_v1` agents, пропуская active/current/manual-only состояния;
- агент получает её только через outbound authenticated config poll и сообщает
  прогресс в `POST /api/v1/agent/update/{command}/status`;
- command schema не допускает arbitrary URL, path или executable text;
- target version должна быть строго новее, artifact обязан совпадать с build
  identity, а файл — с manifest size и SHA-256;
- Linux применяет замену root one-shot unit, Windows — trusted LocalSystem
  helper; config, token и metrics queue остаются неизменными;
- замена бинарника атомарна (без окна отсутствия installed path), сохраняет
  независимую копию `.previous` и durable-журнал `.update-transaction` с SHA-256
  версий, записываемый до остановки службы; подтверждённая committed-транзакция
  не откатывается, незавершённая восстанавливает `.previous`;
- доверенный helper `<installed>-recovery` и команда `recover-update` выполняют
  recovery без сети, новой команды, staged и работоспособности нового бинарника
  через Linux launcher/boot-unit (enableable `[Install]` unit, без ordering-
  цикла) / SysV watcher и Windows watchdog/SCM recovery actions
  (`--ensure-service` перезапускает службу после обычного crash без журнала) /
  boot task; журнал и update-state сохраняются, пока файл `.previous` не
  восстановлен и служба не подтверждена, включая неоднозначный timeout
  остановки; startup/health failure восстанавливает `.previous` атомарной
  заменой с проверкой SHA-256 и отдельно сообщает ошибку перезапуска
  предыдущей службы;
- замена/recovery сериализуются эксклюзивным межпроцессным lock-файлом
  (flock/LockFileEx) с bounded wait и освобождением ОС при kill; reentrant
  вызов не откатывает активную транзакцию;
- privileged entry автоматически мигрирует launcher/units/watcher существующих
  установок до новой транзакции (Linux напрямую или privileged transient unit
  при read-only sandbox; SysV watcher; Windows service recovery/task) без
  изменения config/queue; первый переход из updater, не знающего журнал,
  защищается только начиная со следующего обновления либо повторным install.sh;
- проверка `version` и команды управления службой ограничены по времени с
  завершением Unix process group и ограниченным `WaitDelay`; успех
  подтверждается новым metrics envelope с target version (либо более новой) и
  точным artifact; это подтверждение завершает любую незакрытую стадию, включая
  ручную установку target version;
- уже установленная target version не прерывает metrics cycle, а stale local
  update state переводится в terminal перед следующим обновлением;
- при config poll устаревшая команда атомарно завершается только в состоянии
  `pending`: row получает
  `target_superseded`, но новый UUID автоматически не создаётся; после local
  cleanup требуется явный retry администратора, а состояния `accepted` и далее
  автоматически не меняются.

Обзор парка агентов:

- read-only fleet view `/agents` строится из уже сохранённых `agent_version`,
  `agent_artifact`, `agent_capabilities`, OS metadata, `agent_tokens.last_used_at`,
  server health и последнего agent update command;
- сводка отдельно показывает актуальные/устаревшие версии, активные обновления,
  состояния ручного вмешательства и потерю контакта; эти счётчики могут
  пересекаться, потому что версия, transport/contact и update state — разные
  измерения состояния;
- `failed` update показывает сохранённый безопасный `error_code`, а
  `manual_required` объясняет необходимость ручного compatible update;
- fleet view не читает файлы агента и не требует входящего соединения к host;
- browser fleet view обновляет уже известные operational states через authenticated
  read-only polling `/api/agents/fleet-status`; это polling web UI к MirvMon, а не
  server-to-agent соединение;
- локальный `health.json` и durable retry queue остаются локальными: пока protocol
  не сообщает queue depth/oldest queued sample, UI не оценивает и не выдумывает
  эти значения;
- v0.5.4 не добавляет migration и не меняет metrics/config/update protocol.

Operational UI live refresh:

- server-rendered read-only фрагменты помечаются `data-live-fragment`; общий
  browser helper периодически читает тот же authenticated GET и заменяет только
  соответствующий свежий фрагмент, не дублируя status formatting и ACL в JS;
- live GET отправляет `X-MirvMon-Live-Fragment: 1`; `SessionMiddleware` не
  потребляет flash message на таком GET, но POST с тем же header сохраняет
  обычную семантику session flash;
- polling приостанавливается в скрытой вкладке; фрагмент с focused
  `input/select/textarea/contenteditable` не заменяется, чтобы не потерять ввод,
  но обычный focus кнопки, ссылки или canvas не блокирует refresh; при ошибке
  остаётся последнее известное состояние;
- live fragments применяются к dashboard attention/system health, server health
  list/detail overview/events/agent, group summaries, website list/overview/events,
  active incidents, notification queue и system diagnostics;
- website metrics обновляют данные раз в 30 секунд, сохраняя выбранный endpoint и
  период; server metrics используют тот же 30-секундный live refresh текущего
  server-rendered metrics fragment;
- перед заменой server metrics fragment browser сохраняет viewport каждого Chart.js-графика
  и timestamp правого края текущей series; после получения свежих данных вычисляется
  сдвиг правого края series, и zoom/pan viewport переносится на тот же временной delta
  без изменения своей ширины. Поэтому любой масштаб остаётся live: график продолжает
  двигаться вместе со свежим period window, пока `Reset zoom` только снимает масштаб;
- replacement можно отменить через `mirvmon:live-fragment-before-update`; metrics UI
  использует это только чтобы не заменять canvas во время реально активного zoom/pan gesture;
- audit/history, settings/forms и server services не перерисовываются автоматически:
  эти экраны либо исторические, либо содержат активное пользовательское состояние.

### Мониторинг сайтов

- центральный `website-check-worker` остаётся встроенной точкой HTTP(S)-проверки;
  дополнительно выбранные native agents выполняют назначенные transport probes;
- agent получает `probe_jobs` и `probe_revision` через существующий outbound
  `GET /api/v1/agent/config`; входящий agent listener не создаётся;
- результаты remote probes входят в тот же metrics envelope и bounded durable
  queue, а сервер принимает их только для всё ещё действующего `website ↔ agent`
  назначения;
- raw remote observations хранятся отдельно в Timescale hypertable
  `website_probe_samples`; central `website_check_samples_hourly/daily` и графики остаются central-only, а reliability динамически применяет distributed transport quorum к каждой центральной автоматической проверке;
- Central MirvMon всегда участвует в проверке; на сайте выбираются только дополнительные probe-enabled agents, а `probe_quorum` задаёт число свежих transport failures, необходимых для aggregate failure;
- старые probe observations старше `max(120s, 3 × endpoint interval)` не
  участвуют в следующем quorum evaluation; отсутствие observation само по себе
  не считается outage сайта;
- remote probe не получает auth secrets/custom headers и не поддерживает `allow_self_signed`; такой endpoint не выдаётся агентам и автоматически использует effective quorum `1`. Assertions, TLS expiry и domain expiry остаются central-only;
- production Compose не получает дополнительный service или входящий порт;
- один сайт может содержать несколько HTTP(S) endpoints;
- endpoint поддерживает expected status ranges, redirect policy, text assertion,
  дополнительные headers, explicit auth, timeout и пороги TTFB/total response;
- TLS check проверяет hostname, issuer и срок действия сертификата; self-signed
  сертификат разрешается только явной настройкой и остаётся operator-visible;
- domain expiry определяется через RDAP с ограниченным WHOIS fallback;
- website targets используют trusted-admin модель: administrator может указать
  любой HTTP(S)-адрес, достижимый из `app`, включая loopback/private/link-local и
  внутренние DNS-имена; это намеренно не является tenant/SSRF isolation boundary;
- исходящий checker запрещает URL credentials и не-HTTP(S) схемы, отключает
  ambient proxy, ограничивает redirect/deadline/body и снимает auth/secret headers
  на cross-origin redirect без явного administrator allowlist;
- response bodies и credentials не сохраняются в history;
- current state хранится отдельно от raw history; dashboard status не сканирует
  hypertable, но список сайтов использует raw samples для точной доступности
  за последние 24 часа;
- HTTP transport, assertions, performance, TLS и domain problems создают обычные
  incidents и используют существующие maintenance/notification semantics;
- maintenance подавляет delivery, но не скрывает факт события;
- detail page разделяет overview, metrics, events и settings;
- metrics включают transport availability, assertion success, TTFB и total
  response time с периодами от часа до года.

### Алерты и уведомления

- состояния `ok`, `warning`, `critical`, `offline` меняются только по явным
  transitions;
- ingestion записывает событие в transactional outbox;
- workers выполняют отправку асинхронно с retries и `SKIP LOCKED`;
- после restart/недоступности БД workers пересоздают PDO-зависимости, не
  зацикливаются на разорванном соединении;
- после десяти неудачных попыток outbox row переходит в `dead`;
- Telegram и SMTP настраиваются в dashboard;
- Telegram proxy: HTTP, HTTPS, SOCKS4, SOCKS4A, SOCKS5, SOCKS5H;
- bot/proxy/SMTP secrets шифруются, не отображаются обратно и очищаются только
  явным действием.
- соединения проверяют TLS certificate и имеют connect/request timeouts;
- тест из dashboard сохраняет форму и создаёт обычные outbox jobs без
  синхронного сетевого вызова;
- `NOTIFICATION_POLL_INTERVAL` и `NOTIFICATION_BATCH_SIZE` ограничены и
  валидируются worker при старте.

### Проактивные наблюдения

- `observations` — отдельный от `alerts` домен: observation не является incident и не изменяет warning/critical thresholds;
- v0.7.0 анализирует CPU/RAM level shifts и рост `disk_used_*` только по уже сохранённой истории; agent protocol не меняется;
- CPU/RAM `level_shift_v2` строит contextual baseline из последних 56 дней hourly aggregates в `APP_TIMEZONE`: p10 lower envelope рассчитывается по `min_value`, median по `avg_value`, p90 upper envelope по `max_value`; приоритет контекста: same weekday/hour ±1, затем weekday/weekend/hour ±1, затем hour-of-day ±1; global-only baseline не имеет права создавать anomaly;
- level-shift observation появляется только для устойчивого/повторяющегося отклонения ниже warning threshold и после достаточного contextual обучения; отсутствие contextual history означает `insufficient_data`, а не fallback к общей суточной медиане;
- lifecycle level-shift разделяет `triggered`, `elevated`, `incident_owned`, `clear`: исчезновение trigger не является recovery, warning threshold передаёт сигнал incident pipeline, а `clear` требует 12 последовательных 5-minute buckets ниже recovery boundary текущего contextual baseline;
- disk forecast после последнего существенного снижения usage строит новый trend segment, требует минимальные span/points, положительный slope и quality gate по R²;
- перед disk forecast эквивалентные `disk_used_*` mount aliases одного filesystem дедуплицируются по совпадающим current usage, `disk_total_gb_*` и достаточному участку hourly history; `disk_used_root` имеет canonical priority, а анализ использует минимальный warning threshold alias-группы;
- каждая запись сохраняет explainable evidence: current/baseline values, confidence, detector details и forecast time;
- versioned anomaly fingerprint описывает behavior pattern, но не identity непрерывного episode: пока существует `active/handled` anomaly для того же `server + metric + detector`, новые bands обновляют ту же observation и не создают повторных уведомлений;
- anomaly `handled` означает, что оператор проверил текущий episode; это не обучает normal pattern. После detector disappearance и `resolved` следующий независимый episode создаётся отдельно и снова может уведомить;
- anomaly можно отдельно перевести в `accepted_normal`; v2 сохраняет weekday/hour context и bounded value range, поэтому подтверждение периодического workload не подавляет materially different context; v1 accepted-normal fingerprints остаются compatibility hints до явного `reset-normal`;
- prediction остаётся fingerprint-driven: `handled` не возвращается в active, пока условие не исчезнет, после `resolved` следующий независимый цикл increment-ит notification cycle;
- generic auto-resolve по отсутствию candidate сохраняется для prediction/legacy rows, но запрещён для `level_shift_v2`; отсутствие входных данных, maintenance или DR gap не считаются recovery;
- `observation-worker` выполняет bulk queries по парку, использует shared DR lock, heartbeat и supervisor restart semantics; отдельного Compose service нет;
- notification outbox принимает observation jobs с `alert_id = NULL`, использует существующих server-specific recipients и maintenance suppression;
- при настроенном `PUBLIC_BASE_URL` formatter добавляет direct server link ко всем server-bound notifications; observation notification дополнительно содержит ссылку на `/observations#observation-{id}`;
- mutations `/observations/{id}/handle`, `/accept-normal`, `/reset-normal` — POST-only и требуют operator capability;
- operator feedback по observations записывается в append-only Audit Log с observation ID, server/metric и переходом статуса.
- `observation_assessments` хранит независимую оценку исхода по `(observation_id, recurrence_count)`; operator POST `/observations/{id}/assess` не меняет lifecycle, detector thresholds или notification cycle, требует CSRF и записывается в Audit Log.

### Отчёт о надёжности и публичный статус

- `/reports/reliability` требует пользовательскую сессию и показывает 7/30 дней для активных серверов и сайтов;
- server availability вычисляется по `server_availability_events` с переносом последнего состояния до начала окна; неизвестное время до первой записи не считается доступным;
- website availability вычисляется по немануальным центральным проверкам основного endpoint: transport пересчитывается по свежим Central + remote observations и failure quorum, а assertions остаются central-only;
- для каждого объекта показывается полнота наблюдений: полученные пакеты агента либо центральные проверки сайта относительно ожидаемых при текущем интервале; website availability показывается и при неполном периоде с явной пометкой, а server availability требует не менее 95% полноты и известной истории состояния;
- число и длительность инцидентов считаются по `alerts`, пересечения считаются отдельно; среднее время восстановления включает только закрытые инциденты;
- `/status` — stateless публичный GET без пользовательских сессий; по умолчанию список пуст, публикация возможна только после административного POST `/admin/public-status` с CSRF и журналированием;
- `public_status_items` содержит явно выбранные server/website ID и публичные названия; публичная страница не выдаёт адреса, URL, метрики, endpoint details или тексты инцидентов, а при устаревших данных показывает неизвестное состояние.

### Самодиагностика сетевой связности

- внешний connectivity probe проверяет настроенный список `host:port` как один
  параллельный TCP batch, а не последовательную цепочку соединений;
- все цели получают одинаковый per-target timeout, и весь batch ограничен тем же
  общим wall-clock deadline, поэтому 10 целей с timeout 10 секунд не могут
  блокировать worker примерно на 100 секунд;
- probe всегда сохраняет полный список успешных и неуспешных целей, после чего
  вычисляет configured quorum; ambient HTTP proxy для этих TCP probes отключён;
- настройки targets/quorum/timeout/interval остаются управляемыми из Settings и
  не требуют redeploy;
- только свежий connectivity state `online` разрешает MirvMon создавать новые
  server-offline transitions и выполнять централизованные сетевые проверки
  сайтов; `offline` и `unknown` fail closed и не используются как доказательство
  недоступности наблюдаемого объекта;
- после восстановления внешней связности server agents получают свой обычный
  `offline_timeout_seconds` для повторного контакта, а затем уже могут быть
  признаны реально недоступными;
- переход `offline -> online` ставит в общий notification outbox одно системное
  recovery-сообщение с началом, концом и длительностью outage; отдельные
  server offline/recovery события за недостоверное окно не создаются.

### Dashboard

- summary и server cards используют единый status algorithm;
- current metric — последняя по sample timestamp;
- загрузка dashboard имеет bounded query count;
- responsive layout работает от 390 px без обрезания значений;
- status выражен текстом, цвет не является единственным сигналом;
- доступны search/filter/sort и относительное время;
- frontend не зависит от CDN;
- frontend-зависимости закреплены в `package-lock.json`, а production bundle
  обслуживается из `public/vendor`;
- inline scripts разрешаются только по уникальному CSP nonce; inline event
  handlers и `script-src 'unsafe-inline'` не используются;
- при старте нового image persistent Twig cache очищается до запуска web
  runtime, поэтому redeploy не оставляет старые шаблоны.

## Хранение данных

- `metric_samples`, `process_snapshots` и `storage_health_samples` — Timescale
  hypertables;
- `storage_health_current` — компактный последний RAID/SMART снимок сервера;
- `website_check_samples` хранит raw историю HTTP(S)-проверок;
- `website_state` и `website_endpoint_state` являются компактными current read models;
- `observations` хранит отдельный lifecycle проактивных аномалий/прогнозов и operator feedback;
- website raw history хранится 30 дней, агрегированная история — не менее 365 дней;
- `current_metric_values` — компактная последняя точка каждой server/metric
  пары для dashboard и detail summary;
- raw/process/storage retention — 60 дней;
- hourly aggregate retention — 730 дней;
- daily aggregate хранит долгосрочные trends;
- columnstore policy применяется к закрытым chunks;
- история индексируется по server, metric и descending sample time;
- dashboard query не читает `metric_samples` и не зависит от размера истории.

## Deployment contract

Production Compose:

- содержит только `app` и `db`;
- не публикует PostgreSQL port;
- запускает `app` rootless с read-only filesystem, dropped capabilities и
  resource limits;
- по умолчанию устанавливает `SESSION_SECURE=1` для TLS на внешнем nginx;
- хранит persistent данные в volumes;
- требует `APP_KEY`, `SETUP_TOKEN`, `DB_PASSWORD`;
- использует pinned base/database images;
- healthcheck приложения вызывает `/readyz`;
- выполняет checksum-protected migrations при старте;
- supervisord внутри `app` запускает web runtime и background workers, включая `observation-worker`, без добавления третьего контейнера.

Portainer использует готовый `MIRVMON_IMAGE`. Локальная разработка добавляет
`docker/docker-compose.build.yml`.

## Quality gates

Обязательные проверки перед release:

```bash
composer test
composer analyse
composer validate --strict
composer audit
shellcheck docker/*.sh
docker compose config
docker build -f docker/Dockerfile .
```

PHPStan выполняется на уровне 6 без baseline и suppressions. GitHub Actions
повторяет PHP/TimescaleDB, frontend, agent и container checks; используемые
actions закреплены полными commit SHA.

Release tags `vX.Y.Z` публикуют multi-arch image в GHCR с SBOM и provenance.
Prerelease tags не обновляют `latest`.

Schema integration tests выполняются на чистой TimescaleDB и повторно после
всех миграций. Agent tests выполняются Go 1.26.12 и Go 1.20.14.
Dashboard проверяется browser tests на desktop и mobile viewport.

## Критерии приёмки

- clean two-container deployment становится healthy без ручного SQL;
- первый admin создаётся только с setup token;
- агент за NAT отправляет метрики через внешний HTTPS endpoint;
- duplicate envelope идемпотентен;
- website monitoring работает без отдельного Compose service и без изменения
  agent protocol;
- HTTP(S) endpoint failure создаёт incident и recovery через общий pipeline;
- CPU/RAM anomaly ниже warning threshold и disk-growth forecast создают observation, а не incident;
- accepted-normal anomaly не уведомляет повторно, handled prediction rearms only after detector condition disappears;
- недоступный Telegram не увеличивает latency ingestion;
- current status согласован на summary, cards и details;
- proxy credentials и application secrets отсутствуют в HTTP responses/logs;
- документация соответствует release compose и environment variables.
