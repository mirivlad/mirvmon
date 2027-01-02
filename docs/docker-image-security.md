# Аудит безопасности Docker-образов (TMS #372)

Дата аудита: 02.01.2027. База: `master` `837808809e63c458785fdc4a34e26f8fcec0734c`.
Production-контейнеры, опубликованные теги GHCR и данные не изменялись.
Рабочая ветка: `fix/docker-security-audit-372`, отдельный draft PR.

## Область и входные данные

Проверены итоговый образ приложения MirvMon (собирается `docker/Dockerfile`),
входящие в него нативные агенты, базовые образы и build-стадии, а также
TimescaleDB PG17 из `docker/docker-compose.yml`.

| Параметр | Значение |
| --- | --- |
| Сканер | Trivy 0.77.0 |
| База уязвимостей | `trivy-db` обновлена 2026-12-31T07:08:14Z, загружена 2027-01-02 |
| CISA KEV | свежая загрузка при каждой проверке; на 2027-01-02 — 1883 CVE |
| До/после | raw-отчеты Trivy **без** ignore-файла, все severity |
| Проверка Debian CVE | `https://security-tracker.debian.org/tracker/<CVE>`: trixie помечен vulnerable |
| Официальные источники | php.net ChangeLog 8.5.13/8.5.14, GitHub Security Advisories FrankenPHP 1.14.3, Go release notes 1.26.9–1.26.12, Composer 2.10.3, PostgreSQL 17.12 release notes/security page, TimescaleDB 2.28.4–2.28.5 |

## Фактические версии образов

| Компонент | До | После |
| --- | --- | --- |
| Runtime app | `dunglas/frankenphp:1.13.2-php8.5-trixie`, PHP 8.5.12, Debian 13.7 | `dunglas/frankenphp:1.14.3-php8.5-trixie@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb`, PHP 8.5.14, Debian 13.8 |
| Runtime hardening | build toolchain и `linux-libc-dev` оставались в образе | `apt-get purge --auto-remove` удаляет gcc/g++/make/dev-заголовки после сборки расширений |
| Modern agent build | Go 1.26.6 (digest `116d58…`) | Go 1.26.12 (`golang:1.26.12-bookworm@sha256:d82c8c8dab5c865232fec0667bc1d1e7796800739ec1cac0c9ba88dd744adeb0`) |
| Legacy Windows agent | Go 1.20.14 (`golang:1.20.14-bookworm@sha256:9fa910…`) | без изменений: последняя линия с поддержкой Windows 7/8 и Server 2008 R2/2012 |
| Composer в образе | 2.10.2 | 2.10.3 (`composer:2.10.3@sha256:2cf275428757e5435a667bfc0d038b14520ca02be2b1b70d44a05c8c19e2de48`) |
| Database | `timescale/timescaledb:2.28.3-pg17@sha256:9372c578…`, PG 17.10, Alpine 3.23.5 | `timescale/timescaledb:2.28.5-pg17@sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135`, PG 17.12, Alpine 3.24.4 |

Все `FROM`-образы и опубликованный digest TimescaleDB закреплены digest в
`docker/Dockerfile`, `docker/docker-compose.yml`, `docker/docker-compose.build.yml`,
`.github/workflows/ci.yml` и `tests/Acceptance/run-backup-dr.sh`.

## Что изменено и почему

- FrankenPHP обновлён с 1.13.2 (PHP 8.5.12) до 1.14.3 (PHP 8.5.14). Релиз
  FrankenPHP 1.14.3 — security release: исправлены Mercure URL patterns
  (GHSA-rfxm-m5vr-5j49), worker mode case-insensitive path (GHSA-r5c7-jf6w-mgx6),
  extension workers (GHSA-73h6-mgvj-fg8v), FAT document root (GHSA-qvv6-x7vg-cj95),
  HTTP/3 early data (GHSA-gvm3-m7rw-gpvq) и `//` в `SCRIPT_NAME`
  (GHSA-7hvr-6rhf-jcf9). PHP 8.5.14 дополнительно закрывает CVE-2026-151113,
  CVE-2026-150630 (Apache), CVE-2024-8928, CVE-2026-150739, CVE-2026-150387 (GD),
  CVE-2026-151070, CVE-2026-151083, CVE-2026-150690, CVE-2026-150691,
  CVE-2026-151112, CVE-2026-151055, CVE-2026-151056, CVE-2026-150728,
  CVE-2026-128988, CVE-2026-150185 и др.; PHP 8.5.13 закрыл RCE/UAF в session,
  OPcache, DOM, PHP-FPM, shell escaping. Приложение работает в classic mode без
  Mercure, поэтому основные исправления FrankenPHP достижимы не все, но версия
  обновлена целиком без изменения архитектуры.
- В runtime удалены compiler/header packages (`gcc`, `g++`, `make`, `libc6-dev`,
  `linux-libc-dev` и зависимости), которые были в базовом образе и давали
  единственную группу исправимых HIGH/CRITICAL находок базового слоя (436 записей
  `linux-libc-dev`). Расширения PHP собираются до очистки; `php`, `makensis`,
  `composer check-platform-reqs` и все обязательные extensions проверены.
- Modern Go toolchain обновлён с 1.26.6 до 1.26.12 (исправления security в
  `mime`, `mime/multipart`, `net/http`, а также накопленные исправления 1.26.7–1.26.11).
  Legacy Go 1.20.14 сохранён намеренно: это последняя линия для Windows 7/8 и
  Server 2008 R2/2012; его 33 HIGH/CRITICAL stdlib находки ограничены
  path-scoped исключением только для legacy EXE.
- Composer обновлён с 2.10.2 до 2.10.3: исправлены CVE-2026-59944
  (GHSA-96h3-5x6v-m776, symlink path traversal package bin paths) и
  CVE-2026-84361 (GHSA-rvx4-ffvw-m9q3, command injection Perforce URL).
- TimescaleDB в 2.28.5-pg17 содержит PostgreSQL 17.12 с ноябрьскими security
  исправлениями PostgreSQL 17 (официальная страница security: CVE-2026-120139…154,
  CVE-2026-116304…336 и др.) и исправление TimescaleDB для background jobs на
  новых minor-релизах PostgreSQL (2.28.4/2.28.5). Patch-линия 2.28 выбрана
  вместо перехода на 2.32, чтобы не менять требующую обновления extension
  major/minor линию и не менять архитектуру БД.

## Trivy: до и после (raw, без ignore)

Сборка выполнялась `docker buildx build --pull --no-cache --platform linux/amd64`;
Go build-стадии локально ограничены `GOMAXPROCS=2 GOFLAGS=-p=2`. Все цифры ниже —
сырые отчёты Trivy 0.77.0 без `.trivyignore.yaml` и без `--ignore-unfixed`.

| Образ (amd64) | Всего | CRITICAL / HIGH | Fixable всего | Fixable CRITICAL / HIGH | Уникальных CVE |
| --- | ---: | ---: | ---: | ---: | ---: |
| App до (base `8378088`) | 5794 | 8 / 669 | 3838 | 6 / 505 | 4632 |
| App после (ветка) | 1307 | 3 / 139 | 89 | 2 / 31 | 467 |
| Base FrankenPHP 1.13.2 | 5567 | 7 / 600 | 3751 | 5 / 465 | 4514 |
| Base FrankenPHP 1.14.3 | 2249 | 3 / 181 | 436 | 1 / 47 | 1363 |
| Go builder 1.26.6 | 8142 | 21 / 923 | 5546 | 17 / 692 | 6741 |
| Go builder 1.26.12 | 2921 | 4 / 277 | 325 | 0 / 46 | 1839 |
| Go legacy builder 1.20.14 | 15493 | 78 / 2796 | 12897 | 74 / 2565 | 12319 |
| Composer 2.10.2 (build stage) | 269 | 4 / 72 | 269 | 4 / 72 | 139 |
| Composer 2.10.3 (build stage) | 194 | 4 / 40 | 194 | 4 / 40 | 96 |
| TimescaleDB 2.28.3-pg17 | 738 | 3 / 424 | 738 | 3 / 424 | 309 |
| TimescaleDB 2.28.5-pg17 | 177 | 1 / 67 | 177 | 1 / 67 | 124 |
| TimescaleDB 2.32.3-pg17 (для сравнения) | 107 | 1 / 53 | 107 | 1 / 53 | 84 |

- В App до: `linux-libc-dev` 390 HIGH/CRITICAL, 4 пакета Kerberos по 14,
  `frankenphp` Go stdlib 5, modern-агенты по 8 Go stdlib, legacy-агент 33 Go stdlib;
  уязвимости build-toolchain и Go-бинарников не остаются в новом runtime.
- В App после единственные fixable HIGH/CRITICAL — 33 CVE stdlib в
  `app/agent-dist/mirvmon-agent-windows-legacy-amd64.exe` (Go 1.20.14 compatibility
  pin); современных агентов и FrankenPHP Trivy считает чистыми (0). Все 41
  уникальных Debian HIGH/CRITICAL (`affected`/`fix_deferred`) не имеют
  исправленной версии в Debian trixie на 02.01.2027 и проверены по официальному
  Debian Security Tracker; они перечислены в `.trivyignore.yaml` до 2027-06-30.
- Отдельно остаётся LOW `CVE-2026-39824` в `golang.org/x/sys v0.30.0` у Windows
  агентов: исправленная версия `0.44.0` требует Go 1.25+, что несовместимо с
  обязательной линией Go 1.20 для legacy Windows 7/8; shared `agent/go.mod`
  сохраняет v0.30.0. Политика CI гейтит fixable HIGH/CRITICAL и все KEV, LOW
  остается в отчёте.
- Composer 2.10.3 и Go builder-образы содержат устаревшие Alpine/Bookworm
  пакеты только в build-стадиях; в итоговый runtime они не копируются (кроме
  бинарника Composer, обновлённого до 2.10.3). Для modern Go в runtime попадает
  только статический бинарник агента, Trivy `gobinary` — 0 находок; legacy
  бинарник остаётся с path-scoped исключением.
- TimescaleDB 2.28.5 (pinned digest) на обеих архитектурах содержит 177 fixable
  находок: 97 Alpine-пакетов (`libxml2`, `sqlite-libs`, `busybox`, `krb5`,
  `openssl` и др.) и Go stdlib внутри `gosu`, `timescaledb-tune`,
  `timescaledb-parallel-copy`; это 51 уникальный CVE (1 CRITICAL + 50 HIGH,
  68 package findings), KEV — 0. Сравнение с 2.32.3 (107 находок, те же 30 CVEs
  `gosu` и 5+5 `tune/parallel-copy`) показывает, что смена линии 2.28→2.32 сама
  по себе не устраняет fixable остаток и требует миграции extension; выбран
  patch 2.28.5 с PostgreSQL 17.12. Образ не пересобирался самовольно, чтобы не
  менять архитектуру/publication supply chain; остаточный upstream-риск
  отслеживается до пересборки официального тега или отдельной задачи.
- Secret findings: 0; Dockerfile misconfig findings: 0 (в итоговом образе
  `USER app`, есть HEALTHCHECK). `composer audit`/`composer validate`, Go tests,
  npm audit и остальные проверки — зелёные (см. CI точного SHA).

## Обоснованные исключения

`.trivyignore.yaml` (приложение) содержит 74 записи:
- 41 CVE Debian trixie с `affected`/`fix_deferred` и привязкой к package PURL;
  для каждой указана причина недостижимости/остаточного риска и ссылка на
  Debian tracker; срок — 2027-06-30. Критичная `CVE-2026-6653` (libxml2)
  достижима только через ограниченный HTML-разбор сайтов из административно
  настроенных проверок; остаточный риск принят до фикса Debian. Остальные группы:
  SQLite/FTS5 не используется приложением (PostgreSQL), expat/Kerberos/X11,
  python/supervisor и python3-pkg-resources обслуживают только локальный
  supervisor, util-linux/mount/nsenter/perl/dpkg/ncurses/systemd-homed не
  вызываются, curl ограничен HTTP(S) без SFTP/SCP/Negotiate, glibc CP1255 не
  используется.
- 33 CVE stdlib legacy Go 1.20.14: каждая запись дополнительно path-scoped на
  `app/agent-dist/mirvmon-agent-windows-legacy-amd64.exe`, PURL
  `pkg:golang/stdlib@v1.20.14`; причина — compatibility pin Windows 7/8 и
  Server 2008 R2/2012, официальные Go vuln DB ссылки (`https://pkg.go.dev/vuln/GO-...`).
  Современные агенты (Go 1.26.12) не подпадают под исключение.

`.trivyignore-db.yaml` (pinned TimescaleDB) содержит 51 запись (51 уникальный
CVE, 68 package findings) до 2027-03-31; все записи path-scoped по точному
target/бинарнику и package PURL, с указанием fixed upstream версии, причины
отсутствия безопасного исправления в рамках ограничений и ссылки на Go/Alpine
advisory. Политика запрещает «широкие» исключения для fixable HIGH/CRITICAL:
они допустимы только с `paths`, точным PURL и будущим `expired_at`; истёкшие
исключения, пустые PURLs, неизвестные ключи, пустой `Metadata`/`Results`,
отсутствие обязательных OS/Go результатов или несоответствие image/digest/
platform завершают проверку ошибкой (fail-closed). KEV любого severity
блокируется безусловно, даже если CVE есть в исключениях.

## TimescaleDB PG17: pinned digest, обе архитектуры и upgrade

Pinned digest `timescale/timescaledb:2.28.5-pg17@sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135`
просканирован raw Trivy на `linux/amd64` и `linux/arm64`: результаты идентичны —
177 находок (1 CRITICAL, 67 HIGH, 87 MEDIUM, 21 LOW, 1 UNKNOWN), все fixable,
124 уникальных CVE; KEV — 0 (каталог 1883 CVE). Из них 51 уникальный CVE
(1 CRITICAL + 50 HIGH, 68 package findings) входят в HIGH/CRITICAL:
- 1 CRITICAL `CVE-2025-68121` + 29 HIGH CVE stdlib в `usr/local/bin/gosu`
  (Go 1.24.6);
- 5 HIGH CVE stdlib в `usr/local/bin/timescaledb-tune` и 5 в
  `usr/local/bin/timescaledb-parallel-copy` (Go 1.27.3, пересекаются с gosu);
- 17 HIGH CVE в Alpine-пакетах `libxml2` (7), `sqlite-libs` (6),
  `busybox`/`busybox-binsh`/`ssl_client` (3), `krb5-libs` (2),
  `libssl3`/`libcrypto3` (2; пересекаются).

Почему безопасное исправление не сделано в этой задаче: официальный tag
`2.28.5-pg17` собран 23.11.2026 и не пересобран с обновлёнными Alpine/Go
пакетами; более новый официальный tag 2.32.3 всё равно содержит 107 fixable
находок (включая те же 30 stdlib CVE gosu) и требует миграции extension-линии;
самодельный DB image или переход на новую линию без согласования владельца
запрещены условиями задачи. Это явный компромисс, требующий решения владельца:
дождаться пересборки upstream tag или согласовать отдельную задачу на
обновление/сборку DB image. В CI добавлен job `database-image`, который
сканирует именно pinned digest на обеих архитектурах с прозрачной политикой:
`.trivyignore-db.yaml` покрывает только перечисленные 51 CVE/68 findings с
истечением 2027-03-31; любой новый C/H/KEV или просроченное исключение валит
job. Raw-отчёт и таблица всех 51 C/H CVE ниже.

Автоматическое обновление расширения ограничено поддерживаемой матрицей
PostgreSQL 17 + TimescaleDB 2.28.x (pinned `2.28.5-pg17`); другие major-версии
PostgreSQL и линии TimescaleDB (например 2.32.x или 3.0.0) отклоняются до SQL и
миграций с actionable диагностикой. Проверено реальным изолированным Compose
сценарием `tests/Acceptance/run-compose-upgrade.sh` (CI job `container`):
старый образ приложения v0.11.0 и pinned PostgreSQL 17.10 / TimescaleDB 2.28.3
на непустом persistent volume с реальными hypertables, данными, continuous
aggregates, настройками, `APP_KEY` и авторизацией → обычный redeploy новым
Compose (`docker compose up -d --wait`, эквивалент Arcane) без ручного
`ALTER EXTENSION` и без изменения тома → PostgreSQL 17.12 / TimescaleDB 2.28.5.
Скрипт проверяет автоматическое обновление extension в отдельной свежей сессии
БД до миграций, `extversion=2.28.5`, миграции 042–044, сохранность исторических
данных, continuous aggregates, настроек, шифрованных секретов и авторизации,
вставку новых метрик, `/readyz`, повторный redeploy, fresh install,
конкурентный старт, fail-closed при timeout/прерывании, отсутствии прав на
`ALTER EXTENSION` и неподдерживаемом пути обновления без запуска приложения и
потери данных. Низкоуровневая проверка `tests/Acceptance/run-db-upgrade.sh`
сохранена. Для внешней БД роль приложения должна владеть расширением или быть
superuser, иначе оператор выполняет `ALTER EXTENSION timescaledb UPDATE` от
владельца; при ошибке — backup и восстановление backup в совместимый стек, без
обещаний небезопасного in-place downgrade. Production не изменялся.

### TimescaleDB remaining fixable CRITICAL/HIGH (amd64 = arm64)

| CVE | Severity | Packages / targets | Fixed upstream | KEV | Applicability / reason not fixed |
| --- | --- | --- | --- | --- | --- |
| CVE-2025-68121 | CRITICAL | stdlib (usr/local/bin/gosu) | 1.24.13, 1.25.7, 1.26.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2025-61726 | HIGH | stdlib (usr/local/bin/gosu) | 1.24.12, 1.25.6 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2025-61729 | HIGH | stdlib (usr/local/bin/gosu) | 1.24.11, 1.25.5 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-107494 | HIGH | libcrypto3,libssl3 (Alpine OS layer) | 3.5.10-r0 | No | DB TLS disabled on private network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-111943 | HIGH | stdlib (usr/local/bin/gosu) | 1.26.10, 1.27.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-119373 | HIGH | sqlite-libs (Alpine OS layer) | 3.54.1-r0 | No | SQLite not used by PostgreSQL/MirvMon runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-119374 | HIGH | sqlite-libs (Alpine OS layer) | 3.54.1-r0 | No | SQLite not used by PostgreSQL/MirvMon runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-119379 | HIGH | sqlite-libs (Alpine OS layer) | 3.54.1-r0 | No | SQLite not used by PostgreSQL/MirvMon runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-119586 | HIGH | sqlite-libs (Alpine OS layer) | 3.54.1-r1 | No | SQLite not used by PostgreSQL/MirvMon runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-11979 | HIGH | libxml2 (Alpine OS layer) | 2.13.9-r5 | No | PostgreSQL XML library on private DB network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-124709 | HIGH | libcrypto3,libssl3 (Alpine OS layer) | 3.5.9-r2 | No | DB TLS disabled on private network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-124747 | HIGH | busybox,busybox-binsh,ssl_client (Alpine OS layer) | 1.37.0-r35 | No | busybox init/healthcheck applets only; not exposed; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-137717 | HIGH | krb5-libs (Alpine OS layer) | 1.22.4-r0 | No | GSSAPI/Kerberos not configured; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-140044 | HIGH | busybox,busybox-binsh,ssl_client (Alpine OS layer) | 1.37.0-r32 | No | busybox init/healthcheck applets only; not exposed; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-144713 | HIGH | krb5-libs (Alpine OS layer) | 1.22.4-r0 | No | GSSAPI/Kerberos not configured; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-154739 | HIGH | sqlite-libs (Alpine OS layer) | 3.54.1-r2 | No | SQLite not used by PostgreSQL/MirvMon runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-154740 | HIGH | sqlite-libs (Alpine OS layer) | 3.54.1-r2 | No | SQLite not used by PostgreSQL/MirvMon runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-25679 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.8, 1.26.1 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-27145 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.11, 1.26.4 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-32280 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.9, 1.26.2 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-32281 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.9, 1.26.2 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-32283 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.9, 1.26.2 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-33811 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.10, 1.26.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-33814 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.10, 1.26.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-33818 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.13, 1.26.6, 1.27.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-38754 | HIGH | busybox,busybox-binsh,ssl_client (Alpine OS layer) | 1.37.0-r33 | No | busybox init/healthcheck applets only; not exposed; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-39820 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.10, 1.26.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-39821 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.13, 1.26.6, 1.27.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-39822 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.12, 1.26.5, 1.27.0-rc.2 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-39836 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.10, 1.26.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-42499 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.10, 1.26.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-42504 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.11, 1.26.4 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-56853 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.13, 1.26.6, 1.27.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-56858 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.13, 1.26.6, 1.27.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-56859 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.13, 1.26.6, 1.27.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-56860 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.13, 1.26.6, 1.27.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-56862 | HIGH | stdlib (usr/local/bin/gosu) | 1.25.13, 1.26.6, 1.27.0-rc.3 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-78667 | HIGH | stdlib (usr/local/bin/gosu) | 1.26.9, 1.27.2 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-78669 | HIGH | stdlib (usr/local/bin/gosu) | 1.26.9, 1.27.2 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-86138 | HIGH | libxml2 (Alpine OS layer) | 2.13.9-r4 | No | PostgreSQL XML library on private DB network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-86139 | HIGH | libxml2 (Alpine OS layer) | 2.13.9-r4 | No | PostgreSQL XML library on private DB network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-86140 | HIGH | libxml2 (Alpine OS layer) | 2.13.9-r4 | No | PostgreSQL XML library on private DB network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-86142 | HIGH | libxml2 (Alpine OS layer) | 2.13.9-r4 | No | PostgreSQL XML library on private DB network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-86143 | HIGH | libxml2 (Alpine OS layer) | 2.13.9-r4 | No | PostgreSQL XML library on private DB network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-86144 | HIGH | libxml2 (Alpine OS layer) | 2.13.9-r3 | No | PostgreSQL XML library on private DB network; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-97031 | HIGH | stdlib (usr/local/bin/gosu) | 1.26.9, 1.27.2 | No | gosu entrypoint only; needs upstream Go rebuild; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-97044 | HIGH | stdlib (usr/local/bin/gosu, usr/local/bin/timescaledb-parallel-copy, usr/local/bin/timescaledb-tune) | 1.26.12, 1.27.5 | No | CLI helper not invoked by Compose postgres runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-97048 | HIGH | stdlib (usr/local/bin/gosu, usr/local/bin/timescaledb-parallel-copy, usr/local/bin/timescaledb-tune) | 1.26.12, 1.27.5 | No | CLI helper not invoked by Compose postgres runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-97049 | HIGH | stdlib (usr/local/bin/gosu, usr/local/bin/timescaledb-parallel-copy, usr/local/bin/timescaledb-tune) | 1.26.12, 1.27.5 | No | CLI helper not invoked by Compose postgres runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-97050 | HIGH | stdlib (usr/local/bin/timescaledb-parallel-copy, usr/local/bin/timescaledb-tune) | 1.27.5 | No | CLI helper not invoked by Compose postgres runtime; official pinned image not rebuilt; custom DB image needs owner approval |
| CVE-2026-97053 | HIGH | stdlib (usr/local/bin/gosu, usr/local/bin/timescaledb-parallel-copy, usr/local/bin/timescaledb-tune) | 1.26.12, 1.27.5 | No | CLI helper not invoked by Compose postgres runtime; official pinned image not rebuilt; custom DB image needs owner approval |

## Проверка в CI и публикационный gate

- `tools/check_image_vulns.py` — fail-closed проверка структуры Trivy JSON и
  CISA KEV JSON, полноты app/database отчёта (expected image/artifact, platform,
  ImageID/config, OS packages и обязательные Go/composer targets), валидация
  исключений (CVE, PURL, path-scope, evidence URL, срок) и политики: fixable
  HIGH/CRITICAL запрещены, кроме path-scoped compatibility исключений; все
  оставшиеся HIGH/CRITICAL должны иметь обоснованное исключение; KEV любого
  severity запрещён. Пустой `Metadata`/`Results` и усечённый или чужой отчёт
  отклоняются.
- `tools/check_image_security.sh IMAGE [PLATFORMS]` валидирует манифест, заново
  скачивает и валидирует CISA KEV, затем для каждой платформы делает raw Trivy
  scan без ignore (`--ignorefile ""`), применяет Python policy с ожидаемыми
  artifact/platform/image-id и отдельный Trivy scan `vuln,secret,misconfig` с
  `--severity HIGH,CRITICAL --exit-code 1` и выбранным manifest исключений.
- Job `container` (linux/amd64) и `container-arm64` (linux/arm64) собирают
  образ с `pull: true`, проверяют политику и сканируют итоговый локальный образ
  с проверкой image-id; `container` также выполняет backup/DR acceptance и
  изолированный DB upgrade 2.28.3→2.28.5. Job `database-image` сканирует pinned
  TimescaleDB digest на обеих архитектурах с `.trivyignore-db.yaml` и сохраняет
  raw Trivy JSON обоих архитектур как artifact `timescale-db-trivy-reports`
  (retention 30 дней).
- `publish-oci` (только tag, matrix amd64/arm64) собирает candidate OCI archive
  (`type=oci`, `provenance=mode=max`, `sbom=true`) **без публичного push**,
  проверяет OCI layout (`tools/oci_image.py inspect`: manifest/config/attestation
  digests и платформа), сканирует exact OCI layout с проверкой config digest,
  и только затем загружает OCI archive/metadata как Actions artifact. В GHCR
  ничего не отправляется.
- `publish-image` (после `publish-oci` и `database-image`) скачивает оба
  platform artifact, повторно проверяет совпадение metadata, собирает
  multi-arch OCI layout (`tools/oci_image.py combine`) из обоих проверенных
  platform layouts, затем `tools/publish_image.py` для каждой платформы строит
  точный single-platform sub-layout из blob-ов combined layout
  (`tools/oci_image.py extract_platform_layout`, с проверкой совпадения
  manifest/config/attestation metadata) и сканирует его: Trivy 0.77 игнорирует
  `--platform` для каталога multi-platform OCI layout и иначе берёт первый
  manifest. После этого publisher отправляет **этот же** combined OCI layout в
  GHCR только по digest через `crane` (без пересборки), сверяет remote digest и
  descriptors (`tools/oci_image.py verify-remote`), повторяет remote Trivy scan
  обеих платформ по digest (для registry input `--platform` работает корректно)
  и только после этого создаёт artifact с verified digest. При CVE или ошибке
  скана публичный push/verified digest не появляются.
- `publish-release` (jobs lifecycle сериализованы `concurrency:
  mirvmon-release-lifecycle`) работает только с confirmed public stable
  releases из GitHub Releases API и проверенным digest из release body marker:
  сначала публикует GitHub Release с marker/notes; если release API failed,
  теги/stable/latest не меняются. Только после подтверждённого release и
  verified digest обновляются immutable version/sha tags, stable branch
  (только вперёд, `--force-with-lease`, без rollback), patch/minor/major
  floating aliases по подтверждённым published releases и последним `latest`.
  Более высокий git tag с failed CI без release игнорируется; prerelease
  получает только exact prerelease/sha теги и не трогает latest/stable/floating;
  поздний backport обновляет свою линию, но не latest/stable/major; повтор после
  частичного сбоя идемпотентно завершает оставшиеся promotions.
- Push рабочей ветки не запускает `publish-*` (они `if: github.ref_type ==
  'tag'`) и не запускает `release.yml` (он реагирует только на `release/v*`).
  PR и ветка не публикуют релиз.

## Проверки и совместимость

- Python tests (`python3 -m unittest discover -s tests/Security -p 'test_*.py' -v`):
  44 PASS — policy completeness/exception/KEV, OCI layout
  inspect/combine/extract-platform/remote verify, publish gate fail-closed
  (scan/push/verify failure on first and second platform), 13 executable
  release lifecycle scenarios (success, eventually consistent release list,
  higher failed tag, backport, prerelease,
  four-component hotfix, release API failure, partial tag failure resume,
  stable push failure resume, existing release digest mismatch, uncertain
  immutable lookup, uncertain verified digest lookup, confirmed 404 promotion)
  и 3 direct production `Registry.digest` tests. Lookup считает тег
  отсутствующим только при подтверждённом registry `MANIFEST_UNKNOWN`/HTTP 404;
  auth/401/403/429/5xx/timeout/invalid response завершают lifecycle ошибкой до
  создания release marker и любых mutation (immutable version/sha tags
  сохраняются); `crane` lookup ограничен timeout 60s. Independent review
  fixture `/tmp/mm372-review.r41WKu` injected `Metadata={}, Results=[]` is
  rejected; реальный crane на существующем публичном GHCR подтверждает
  распознавание отсутствующего тега.
- Trivy raw + policy + accepted scan: app amd64/arm64 (1307/1300 находок;
  fixable 89, 33 path-scoped legacy; 0 unreviewed, 0 KEV); database pinned digest
  amd64/arm64 (177; 68 path-scoped C/H exceptions, 0 unreviewed, 0 KEV; accepted
  scan 0 HIGH/CRITICAL). Локальный OCI layout scan и remote scan в publish gate
  проверяют совпадение config digest и platform.
- PHP: `composer validate --strict`, `composer audit`, `composer analyse`,
  `composer test` (PHPUnit, включая contract-тесты image security/OCI gate),
  full integration с чистой TimescaleDB 2.28.5.
- Agent: `GOMAXPROCS=2 go test -p=2 ./...`, `GOMAXPROCS=2 go test -p=2 -race ./...`,
  Windows amd64 cross-build; modern Go 1.26.12 и legacy Go 1.20.14.
- Docker/Compose: `shellcheck docker/*.sh tests/Acceptance/*.sh tools/*.sh`;
  Compose config с env-file; clean изолированный двухконтейнерный старт нового
  app image и TimescaleDB 2.28.5 с проверками `/livez`, `/readyz`; миграции и
  healthcheck; `tests/Acceptance/run-db-upgrade.sh` PASS (PG 17.10/TS 2.28.3 с
  существующим volume → PG 17.12/TS 2.28.5, extension update, app migrate,
  данные/hypertables/continuous aggregates/реальная метрика сохранены);
  `tests/Acceptance/run-compose-upgrade.sh` PASS (реальный Compose v0.11.0 →
  кандидат, автоматический extension update, повторный redeploy, fresh
  install, конкурентный старт, timeout/прерывание, отказ без прав/ update path).
- `tests/Acceptance/run-backup-dr.sh` PASS; OCI combined layout локально проверен
  с `crane push` в локальный registry, `verify-remote` и remote Trivy scan
  обеих платформ; production не изменялся.
- Проверка по поддерживаемым архитектурам: linux/amd64 и linux/arm64 собираются
  в matrix, сканируются и объединяются в multi-arch OCI manifest; CI exact SHA
  подтверждает обе архитектуры. Локально amd64 собран `--pull --no-cache`;
  arm64 выполняется hosted CI.

## Остаточные ограничения и пересмотр

1. 41 Debian trixie CVE без исправленной версии остаются до появления fix в
   trixie; исключения истекают 2027-06-30, после чего CI потребует повторного
   аудита. При публикации исправления в trixie Trivy raw scan немедленно
   заблокирует сборку.
2. Legacy Windows 7/8 agent с Go 1.20.14 сохраняет 33 HIGH/CRITICAL stdlib CVE
   (path-scoped до 2027-06-30) и LOW `golang.org/x/sys` CVE-2026-39824; это
   осознанная цена поддержки старых ОС без смены архитектуры. Современный
   Windows/Linux agent собирается Go 1.26.12 и чист. При отказе от Windows 7/8
   исключения и legacy-стадию нужно удалить отдельной задачей.
3. Официальный TimescaleDB 2.28.5 image имеет 177 fixable upstream находок
   (51 уникальный CVE / 68 C/H package findings) и не собирается из исходников
   MirvMon. `.trivyignore-db.yaml` ограничивает их path-scoped записями до
   2027-03-31 и CI job `database-image` блокирует новые C/H/KEV; для устранения
   нужна пересборка upstream tag или отдельное согласование владельца на
   custom DB image/новую extension линию. Production Compose, DB volume и
   production не изменялись.
4. Исключения не являются заменой изоляции контейнера: сохраняются
   `read_only`, `cap_drop: ALL`, `no-new-privileges`, `USER app` (UID 10001),
   `SESSION_SECURE=1`, CSP/CSRF/secret handling без изменений.
