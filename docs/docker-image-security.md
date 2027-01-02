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
- TimescaleDB 2.28.5 всё ещё содержит 177 fixable находок официального upstream
  образа: 97 Alpine-пакетов (`libxml2`, `sqlite-libs`, `busybox`, `krb5`,
  `openssl` и др.) и Go stdlib внутри `gosu`, `timescaledb-tune`,
  `timescaledb-parallel-copy`. Сравнение с 2.32.3 (107 находок, те же 30 CVEs
  `gosu` и 5+5 `tune/parallel-copy`) показывает, что смена линии 2.28→2.32 сама
  по себе не устраняет fixable остаток и требует миграции extension; выбран
  patch 2.28.5 с PostgreSQL 17.12. Образ не пересобирался самовольно, чтобы не
  менять архитектуру/publication supply chain; остаточный upstream-риск
  отслеживается до пересборки официального тега или отдельной задачи.
- Secret findings: 0; Dockerfile misconfig findings: 0 (в итоговом образе
  `USER app`, есть HEALTHCHECK). `composer audit`/`composer validate`, Go tests,
  npm audit и остальные проверки — зелёные (см. CI точного SHA).

## Обоснованные исключения

`.trivyignore.yaml` содержит 74 записи:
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
- Политика запрещает «широкие» исключения для fixable HIGH/CRITICAL: они
  допустимы только с `paths`, точным PURL и будущим `expired_at`; истёкшие
  исключения, пустые PURLs, неизвестные ключи и неподдерживаемая структура
  отчёта/KEV завершают проверку ошибкой (fail-closed). KEV любого severity
  блокируется безусловно, даже если CVE есть в исключениях.

## Проверка в CI и публикационный gate

- `tools/check_image_vulns.py` — fail-closed проверка структуры Trivy JSON и CISA
  KEV JSON, валидация исключений (CVE, PURL, path-scope, evidence URL, срок) и
  политики: fixable HIGH/CRITICAL запрещены, кроме path-scoped compatibility
  исключений; все оставшиеся HIGH/CRITICAL должны иметь обоснованное
  исключение; KEV любого severity запрещён. `tests/Security/test_image_policy.py`
  покрывает 14 unit-сценариев, включая повреждённые отчёты/KEV, истёкшие и
  неограниченные исключения, path-scope и блокировку promotion при ошибке.
- `tools/check_image_security.sh IMAGE [PLATFORMS]` валидирует манифест, заново
  скачивает и валидирует CISA KEV, затем для каждой платформы делает raw Trivy
  scan без ignore (`--ignorefile ""`), применяет Python policy и отдельный
  Trivy scan `vuln,secret,misconfig` с `--severity HIGH,CRITICAL --exit-code 1`
  и `.trivyignore.yaml`.
- Job `container` (linux/amd64) и `container-arm64` (linux/arm64) собирают
  образ с `pull: true`, проверяют политику и сканируют итоговый локальный образ;
  на PR/ветках публикации нет.
- `publish-platform` (только tag) собирает с `pull: true` и публикует образ
  только **по digest** (`push-by-digest=true,name-canonical=true`), затем
  сканирует именно этот опубликованный digest (`TRIVY_IMAGE_SRC=remote`) до
  экспорта digest-артефакта. Без успешного скана артефакт не создаётся,
  `publish-manifest` не запускается.
- `publish-manifest` не содержит `docker/build-push-action`: он только собирает
  multi-arch manifest из уже проверенных digest-артефактов и создаёт теги.
  `latest` выставляется только для stable semver-тега, который является
  наивысшим stable-тегом в git, после проверки; публикации сериализованы
  `concurrency: mirvmon-ghcr-publish`. Старый/backport тег не откатывает
  `latest` назад.
- `publish-release` по-прежнему зависит от `publish-manifest`; push рабочей
  ветки не запускает `publish-*` (они `if: github.ref_type == 'tag'`) и не
  запускает `release.yml` (он реагирует только на `release/v*`). PR и ветка не
  публикуют релиз.

## Проверки и совместимость

- Trivy raw + policy + accepted scan для итогового локального образа
  `mirvmon:audit-after` (config `sha256:7a292e6e…`, amd64) — PASS; accepted scan
  0 HIGH/CRITICAL после исключений, secrets 0, misconfig 0.
- Python policy tests: `python3 -m unittest discover -s tests/Security -p 'test_*.py' -v` — 14 PASS.
- PHP: `composer validate --strict`, `composer audit`, `composer analyse`,
  `composer test` (PHPUnit, включая новые contract-тесты image security).
- Agent: `GOMAXPROCS=2 go test -p=2 ./...`, `GOMAXPROCS=2 go test -p=2 -race ./...`,
  Windows amd64 cross-build; modern Go 1.26.12 и legacy Go 1.20.14.
- Docker/Compose: `shellcheck docker/*.sh tests/Acceptance/*.sh`; Compose config
  с env-file; clean изолированный двухконтейнерный старт нового app image и
  TimescaleDB 2.28.5 с проверками `/livez`, `/readyz`; миграции и healthcheck.
- TimescaleDB 2.28.5: PostgreSQL 17.12, `timescaledb` extension стартует,
  миграции MirvMon применяются; путь обновления 2.28.3→2.28.5 patch-совместимый,
  данные и volume не менялись. Production не изменялся.
- Проверка по поддерживаемым архитектурам: linux/amd64 и linux/arm64 собираются
  и сканируются в CI на tag-time digest; для обеих платформ приложен
  multi-arch manifest. Локально на amd64 собран `--pull --no-cache` образ;
  arm64 проверяется hosted CI.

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
   (Alpine + встроенные Go-утилиты); он не собирается из исходников MirvMon.
   Нужна пересборка/обновление upstream образа либо отдельное согласованное
   решение; production Compose и текущая БД не изменялись.
4. Исключения не являются заменой изоляции контейнера: сохраняются
   `read_only`, `cap_drop: ALL`, `no-new-privileges`, `USER app` (UID 10001),
   `SESSION_SECURE=1`, CSP/CSRF/secret handling без изменений.
