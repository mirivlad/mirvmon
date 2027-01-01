# Документация MirvMon

Основная пользовательская и эксплуатационная документация собрана здесь.
## Начать работу

- [README проекта](../README.md) — что такое MirvMon и быстрый обзор;
- [Установка](../INSTALL.md) — production deployment, nginx, first run, update и backup;
- [Docker / Portainer](../docker/README.md) — compose и deployment details.

## Эксплуатация

- [REST API и MCP](management-api.md) — токены, разрешения, подключение, операции и сетевые проверки;
- [OpenAPI 3.1](management-openapi.json) — машинно-читаемые схемы REST-запросов;
- [Агент](agent.md) — команды, пути, конфигурация, `health.json`, proxy, self-update;
- [Мониторинг служб](services.md) — systemd activation, ожидание активации, совместимость агентов;
- [Мониторинг RAID и SMART](storage-health.md) — состояния массивов/накопителей, история, оповещения и API;
- [Troubleshooting](troubleshooting.md) — пошаговая диагностика server/agent/DNS/TLS/auth;
- [FAQ](faq.md) — короткие ответы на частые вопросы;
- [Use cases](use-cases.md) — типовые сценарии применения;
- [Audit log](audit-log.md) — журнал административных действий;
- [Надёжность и публичная статусная страница](reliability-status.md) — расчёты, полнота данных и публикация объектов;
- [Проверка качества predictive](predictive-quality.md) — production-срез, оценки исходов и методика проверки;
- [Release/hotfix tags](release-hotfix-tags.md) — выпуск тегов и hotfix flow.

## Архитектура и разработка

- [Архитектура](../ARCHITECTURE.md);
- [Техническая спецификация](../TECHNICAL_SPECIFICATION.md);
- [Roadmap](../ROADMAP.md);
- [Changelog](../CHANGELOG.md);
- [Правила для coding agents](../AGENTS.md).
