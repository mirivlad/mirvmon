# Troubleshooting MirvMon

Практическая последовательность проверки, когда MirvMon или агент перестали
показывать свежие данные.

## Проверка сетевой связности самого MirvMon

Контрольные TCP-цели и параметры доступны в `/admin/defaults`.
MirvMon записывает переход в `offline` только после **трёх последовательных**
неуспешных циклов проверки и подтверждает восстановление после **двух
последовательных** успешных циклов. Одна неудачная проверка больше не создаёт
уведомления о восстановлении сети. Пока переход ожидает подтверждения,
предыдущее подтверждённое состояние не продлевается: зависимые проверки
переходят в `unknown`, когда истекает возраст последней достоверной записи.

Для диагностики используйте журнал `app`:

```bash
docker compose -f docker/docker-compose.yml logs --tail=300 app | grep -E 'connectivity_(probe_failed_targets|online|offline)'
```

Сообщение `connectivity_probe_failed_targets` содержит контрольные цели,
причины ошибок (`dns_error`, `timeout`, `tcp_connect_error` или код cURL),
длительность и последнее подтверждённое состояние. DNS и TCP проверяются
контейнером `app`, а не установленным на хосте агентом. Разделяйте доступность
сети и DNS: при подозрении на задержки resolver допускается использовать
известные публичные IP в форме `IP:443`. Если проблемы затрагивают только
имена, дополнительно проверяйте Docker DNS `127.0.0.11` и DNS хоста.

## Website monitoring

Проверка сайта выполняется worker-ом внутри `app`, а не native agent. Сначала
проверьте его heartbeat в `/admin/system` и логи:

```bash
docker compose -f docker/docker-compose.yml logs --tail=200 app | grep website
docker compose -f docker/docker-compose.yml exec -T app bin/website-check-worker --once
```

`unavailable` обычно означает DNS/network/TLS/HTTP transport failure,
`problem` — неверный status или content assertion, `slow`/`warning` — превышение
порога времени. `self-signed` работает только при явном разрешении в endpoint;
предупреждение о таком сертификате не следует трактовать как обычный healthy
TLS. Redirect проверяется на каждом hop и может быть отклонён из-за origin,
которого нет в allowlist.

После первого успешного ответа открытый инцидент ещё ожидает второго
последовательного успеха. Если он не закрывается, сравните время последней
проверки на странице сайта, состояние endpoint и heartbeat worker в
`/admin/system`: восстановление для внешнего клиента не подтверждает, что
проверка из контейнера MirvMon тоже успешна.

Счётчики последовательных результатов ограничены порогами перехода состояния:
три ошибки или два успеха. Если worker пишет
`website_check_worker_database_unavailable`, сопоставьте время сообщения с
журналом PostgreSQL: этот маркер также появляется при ошибке SQL-запроса,
когда сама БД доступна.

На `/admin/system` также показаны задания проверки сайтов: ожидающие,
обрабатываемые, просроченные и исчерпавшие попытки. После десятой неудачной
попытки задание переходит в `failed` и больше не мешает ручному запуску новой
проверки. Если worker завершился во время последней попытки, он переведёт
задание в `failed` после истечения аренды. Число последних отказов влияет на
статус системы только в течение часа; общий счётчик сохраняет историю.

Для domain expiry проверьте configured domain и записи RDAP; WHOIS fallback
может отсутствовать у registry. Ошибка источника оставляет безопасную причину
в состоянии domain target, но не публикует SQL, auth, headers или тело ответа.

Не используйте `curl` к arbitrary internal target для обхода SSRF-защиты:
внутренние targets допустимы только в trusted-admin deployment и проходят ту
же проверку адресов/redirects, что и worker. Для периода history: до 48 часов
используется raw path, далее hourly/daily aggregates; 30 days и 365 days — это
retention ориентиры, а не причина читать сырые таблицы на dashboard.

## 1. Сначала разделите «сервер MirvMon» и «агент»

На хосте MirvMon:

```bash
curl --fail http://127.0.0.1:8080/livez
curl --fail http://127.0.0.1:8080/readyz
```

- `/livez` проверяет HTTP runtime;
- `/readyz` проверяет приложение и БД.

Если оба endpoint отвечают, но один агент не доставляет метрики, начинайте с
агента, а не с БД/UI.

## 2. Проверка Linux-агента

```bash
sudo systemctl status mirvmon-agent --no-pager -l
sudo journalctl -u mirvmon-agent -n 100 --no-pager
sudo /opt/mirvmon-agent/mirvmon-agent version
```

Затем выполните server check:

```bash
sudo -u mirvmon-agent \
  /opt/mirvmon-agent/mirvmon-agent check \
  --config /etc/mirvmon-agent/config.json \
  --server
echo "check rc=$?"
```

И один рабочий цикл:

```bash
sudo -u mirvmon-agent \
  /opt/mirvmon-agent/mirvmon-agent once \
  --config /etc/mirvmon-agent/config.json \
  --require-delivery
echo "once rc=$?"
```

После этого посмотрите состояние и очередь:

```bash
sudo cat /var/lib/mirvmon-agent/health.json
sudo ls -lh /var/lib/mirvmon-agent/queue.json
```

Подробное описание команд и кодов возврата: [agent.md](agent.md).

## 3. Интерпретация типичных состояний

### `authentication_error`

Проверьте, что сервер не отключён в MirvMon и agent token не был отозван или
заменён. Не копируйте token в диагностику.

### `dns_error` или `network_timeout`

Сначала проверьте resolver:

```bash
getent ahostsv4 monitoring.example.com
time getent ahostsv4 monitoring.example.com
cat /etc/resolv.conf
```

Если установлен `dig`, проверьте каждый configured nameserver напрямую:

```bash
for dns in $(awk '/^nameserver/{print $2}' /etc/resolv.conf); do
    echo "--- $dns ---"
    dig @"$dns" monitoring.example.com A +time=2 +tries=1
 done
```

Полезно отдельно сравнить UDP и TCP DNS:

```bash
dig @1.1.1.1 monitoring.example.com A +time=2 +tries=1
dig @1.1.1.1 monitoring.example.com A +tcp +time=2 +tries=1
```

Если TCP отвечает, а обычный запрос timeout'ится, проблема может быть именно в
UDP/53, а не в маршруте до DNS-сервера.

Чтобы проверить HTTPS без системного DNS, временно подставьте известный IP:

```bash
curl -4 -v \
  --resolve monitoring.example.com:443:203.0.113.10 \
  --connect-timeout 5 \
  --max-time 20 \
  https://monitoring.example.com/livez \
  -o /dev/null
```

Замените `203.0.113.10` на фактический адрес вашей установки. Успешный запрос
через `--resolve` при обычном DNS timeout почти полностью локализует проблему в
resolver path.

### `tls_error`

Проверьте время на хосте, hostname/SAN сертификата и системный CA store:

```bash
date -u
curl -v https://monitoring.example.com/livez -o /dev/null
```

Не лечите production TLS отключением проверки сертификата.

### `server_error`

Проверьте HTTP status и server logs. Без token config endpoint обычно должен
быстро вернуть 401/403, а не зависать:

```bash
curl -v --max-time 20 \
  https://monitoring.example.com/api/v1/agent/config \
  -o /dev/null
```

На хосте MirvMon:

```bash
docker compose -f docker/docker-compose.yml logs --tail=200 app
```

### Очередь растёт

Рост `queue.json` означает, что агент собирает замеры быстрее, чем может их
доставить. Сначала исправьте transport/auth/server error; после восстановления
связи агент будет досылать старейшие элементы очереди.

Не удаляйте очередь просто для того, чтобы убрать симптом: это уничтожает
недоставленные замеры.

## 4. Proxy

Проверьте окружение service process:

```bash
sudo systemctl show mirvmon-agent -p Environment
sudo tr '\0' '\n' < /proc/$(pidof mirvmon-agent)/environ | grep -i proxy || true
```

Агент учитывает `HTTP_PROXY`, `HTTPS_PROXY` и `NO_PROXY`. Ошибочный proxy может
выглядеть как сетевой timeout или server error.

## 5. Проверка от имени service user

Root shell и service user могут иметь разные permissions/environment. Проверяйте
transport также от имени агента:

```bash
sudo -u mirvmon-agent curl -4 -v \
  --connect-timeout 5 \
  --max-time 20 \
  https://monitoring.example.com/livez \
  -o /dev/null
```

## 6. Агент работает, `once` успешен, но UI устарел

Если `check --server` и `once --require-delivery` дают `0`, а
`last_delivery_at` обновляется, проблема уже после агента. Проверьте:

- server/application logs на `POST /api/v1/metrics`;
- время последнего authenticated contact и sample time на странице сервера;
- clock skew наблюдаемого хоста;
- состояние БД и `/readyz`;
- фильтры/группу/выбранный период в UI.

## 7. Self-update Linux

```bash
sudo systemctl status mirvmon-agent-update.path mirvmon-agent-update.service
sudo journalctl -u mirvmon-agent-update.service -n 100 --no-pager
sudo cat /var/lib/mirvmon-agent/update-state.json
```

Незавершённая замена бинарника оставляет durable-журнал
`/opt/mirvmon-agent/mirvmon-agent.update-transaction`, `.previous` и lock-файл
`.update-lock` (блокировка освобождается ОС при завершении процесса). Доверенный
`/opt/mirvmon-agent/mirvmon-agent-recovery recover-update --installed
/opt/mirvmon-agent/mirvmon-agent` автоматически запускается update-service,
SysV watcher и enabled boot-unit, восстанавливает предыдущий бинарник и
перезапускает службу; на Windows recovery выполняют watchdog, SCM failure
actions и boot task. Активная транзакция защищена lock от параллельного
rollback. Журнал сохраняется до подтверждённого запуска службы. Не удаляйте
`.previous`, helper и журнал вручную до диагностики.

### Однократное восстановление старого Linux-агента v0.4.5

У `v0.4.5` локальный update state мог остаться в `awaiting_restart` уже после
успешной установки и блокировать следующую команду. Применяйте этот recovery
только если бинарник действительно сообщает `v0.4.5`, а
`update-state.json` содержит target `v0.4.5` и state `awaiting_restart`.

```bash
sudo systemctl stop mirvmon-agent-update.path mirvmon-agent-update.service mirvmon-agent.service
sudo sh -c 'recovery_dir="/var/lib/mirvmon-agent/recovery-v045-$(date -u +%Y%m%dT%H%M%SZ)"; install -d -m 0700 "$recovery_dir"; for file in update-state.json update-request.json update-handoff update-staged; do if [ -e "/var/lib/mirvmon-agent/$file" ]; then mv "/var/lib/mirvmon-agent/$file" "$recovery_dir/"; fi; done; printf "Backup: %s\n" "$recovery_dir"'
sudo systemctl start mirvmon-agent-update.path mirvmon-agent.service
```

Permanent token, config и metrics queue эта процедура не меняет.

## 8. Что приложить к bug report

Без секретов:

```bash
/opt/mirvmon-agent/mirvmon-agent version
systemctl status mirvmon-agent --no-pager -l
journalctl -u mirvmon-agent -n 100 --no-pager
cat /var/lib/mirvmon-agent/health.json
ls -lh /var/lib/mirvmon-agent/queue.json
```

Конфигурацию прикладывайте только с удалённым `token`.
