<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Services\WebsiteUrlSanitizer;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class NotificationMessageFormatter
{
    private readonly ?string $publicBaseUrl;
    private readonly DateTimeZone $timezone;

    /**
     * @param string $publicBaseUrl PUBLIC_BASE_URL. Empty when the deployment
     *                              did not configure one; messages then carry
     *                              no link, because a background worker has no
     *                              request to derive the origin from.
     */
    public function __construct(string $publicBaseUrl = '', string $timezone = 'UTC')
    {
        $publicBaseUrl = rtrim(trim($publicBaseUrl), '/');
        $this->publicBaseUrl = $publicBaseUrl === '' ? null : $publicBaseUrl;
        $this->timezone = new DateTimeZone($timezone);
    }

    /**
     * @param array<string, mixed> $job
     * @return array{subject: string, body: string}
     */
    public function format(array $job): array
    {
        $message = $this->message($job);
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        if (($payload['post_maintenance'] ?? false) === true) {
            $context = ['После обслуживания: проблема всё ещё активна.'];
            if (isset($payload['maintenance_original_event_time'])) {
                $context[] = 'Исходное событие: '
                    . $this->timestamp($payload['maintenance_original_event_time']);
            }
            $message['subject'] = '⏱ После обслуживания: ' . $message['subject'];
            $message['body'] = implode("\n", $context) . "\n" . $message['body'];
        }
        $links = array_values(array_unique(array_filter([
            $this->serverLink($payload),
            $this->observationLink($payload),
            $this->websiteLink($payload),
        ], static fn (?string $link): bool => $link !== null)));
        if ($links !== []) {
            $message['body'] .= "\n" . implode("\n", $links);
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $job
     * @return array{subject: string, body: string}
     */
    private function message(array $job): array
    {
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $eventType = (string) ($job['event_type'] ?? '');
        $server = $this->text($payload['server_name'] ?? 'unknown');
        $time = $this->timestamp(
            $payload['event_time'] ?? $payload['sample_time'] ?? gmdate(DATE_ATOM)
        );

        if ($eventType === 'connectivity_recovered') {
            $duration = filter_var(
                $payload['duration_seconds'] ?? 0,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0]]
            );
            $duration = $duration === false ? 0 : $duration;

            return [
                'subject' => '✅ Интернет MirvMon восстановлен',
                'body' => implode("\n", [
                    'MirvMon снова имеет подтверждённый доступ в Интернет.',
                    'Связь отсутствовала: '
                        . $this->timestamp($payload['outage_started_at'] ?? 'unknown')
                        . ' — '
                        . $this->timestamp($payload['outage_ended_at'] ?? 'unknown'),
                    'Продолжительность: ' . $this->duration($duration),
                    'В этот период новые offline-состояния серверов и централизованные сетевые проверки не считались достоверными.',
                ]),
            ];
        }

        if ($eventType === 'management_message') {
            return [
                'subject' => 'MirvMon: ' . (string) ($payload['title'] ?? ''),
                'body' => (string) ($payload['message'] ?? '') . "\n\n" . 'API/MCP: ' . $this->text($payload['sender'] ?? '') . "\n" . $time,
            ];
        }

        if ($eventType === 'test') {
            return [
                'subject' => '✅ Тестовое уведомление MirvMon',
                'body' => implode("\n", [
                    'Канал уведомлений настроен и фоновый worker работает.',
                    'Время события: ' . $time,
                ]),
            ];
        }

        if (str_starts_with($eventType, 'storage_')) {
            return $this->storageMessage($eventType, $payload, $time);
        }

        if (str_starts_with($eventType, 'website_')) {
            return $this->websiteMessage($eventType, $payload, $time);
        }

        if (str_starts_with($eventType, 'observation_')) {
            return $this->observationMessage($eventType, $payload, $time);
        }

        if ($eventType === 'alert_resolved') {
            $subject = $this->text($payload['subject'] ?? 'unknown');
            $lines = [
                'Сервер: ' . $server,
                'Объект: ' . $subject,
                'Серьёзность: ' . $this->text($payload['severity'] ?? 'warning'),
                'Время события: ' . $time,
            ];
            if (isset($payload['resolved_by'])) {
                $lines[] = 'Снял: ' . $this->text($payload['resolved_by']);
            }

            return [
                'subject' => sprintf(
                    '✅ Алерт снят вручную: %s / %s',
                    $server,
                    $subject
                ),
                'body' => implode("\n", $lines),
            ];
        }

        if (str_starts_with($eventType, 'metric_')) {
            $metric = $this->text(
                $payload['metric'] ?? $payload['metric_name'] ?? 'unknown'
            );
            $value = $this->text($payload['value'] ?? 'unknown');
            $severity = $this->text($payload['severity'] ?? 'warning');
            $recovered = $eventType === 'metric_recovered';
            $subject = $recovered
                ? sprintf('✅ Метрика восстановлена: %s / %s', $server, $metric)
                : sprintf(
                    '%s %s: %s / %s',
                    $severity === 'critical' ? '🚨' : '⚠️',
                    $severity === 'critical' ? 'Критическая тревога' : 'Предупреждение',
                    $server,
                    $metric
                );

            return [
                'subject' => $subject,
                'body' => implode("\n", [
                    'Сервер: ' . $server,
                    'Метрика: ' . $metric,
                    'Значение: ' . $value,
                    'Серьёзность: ' . $severity,
                    'Событие: ' . $this->text($payload['event'] ?? $eventType),
                    'Время события: ' . $time,
                ]),
            ];
        }

        if (str_starts_with($eventType, 'service_')) {
            $service = $this->text($payload['service'] ?? 'unknown');
            $recovered = $eventType === 'service_recovered';

            return [
                'subject' => $recovered
                    ? sprintf('✅ Сервис восстановлен: %s / %s', $server, $service)
                    : sprintf('🛑 Сервис остановлен: %s / %s', $server, $service),
                'body' => implode("\n", [
                    'Сервер: ' . $server,
                    'Сервис: ' . $service,
                    'Статус: ' . $this->text($payload['status'] ?? 'unknown'),
                    'Время события: ' . $time,
                ]),
            ];
        }

        if (str_starts_with($eventType, 'offline_')) {
            $recovered = $eventType === 'offline_recovered';
            $lines = [
                'Сервер: ' . $server,
                'Статус: ' . ($recovered ? 'online' : 'offline'),
                'Время события: ' . $time,
            ];
            if (!$recovered && isset($payload['last_contact_at'])) {
                $lines[] = 'Последний контакт: '
                    . $this->timestamp($payload['last_contact_at']);
            }
            if (!$recovered && isset($payload['last_metrics_at'])) {
                $lines[] = 'Последняя метрика: '
                    . $this->timestamp($payload['last_metrics_at']);
            }

            return [
                'subject' => $recovered
                    ? '✅ Сервер восстановлен: ' . $server
                    : '🛑 Сервер недоступен: ' . $server,
                'body' => implode("\n", $lines),
            ];
        }

        return [
            'subject' => 'Уведомление MirvMon: ' . ($eventType ?: 'event'),
            'body' => implode("\n", [
                'Сервер: ' . $server,
                'Тип события: ' . ($eventType ?: 'unknown'),
                'Время события: ' . $time,
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{subject: string, body: string}
     */
    private function observationMessage(string $eventType, array $payload, string $time): array
    {
        $server = $this->text($payload['server_name'] ?? 'unknown');
        $metric = $this->text($payload['metric'] ?? 'unknown');
        $kind = $eventType === 'observation_prediction' ? 'prediction' : 'anomaly';
        $current = $this->text($payload['current_value'] ?? 'unknown');
        $baseline = $this->text($payload['baseline_value'] ?? 'unknown');
        $lines = [
            'Сервер: ' . $server,
            'Метрика: ' . $metric,
            'Текущее значение: ' . $current,
        ];
        $details = is_array($payload['details'] ?? null) ? $payload['details'] : [];
        if ($kind === 'anomaly') {
            if (isset($details['expected_low'], $details['expected_high'])) {
                $lines[] = sprintf(
                    'Ожидаемый диапазон в это время: %s–%s',
                    $this->text($details['expected_low']),
                    $this->text($details['expected_high'])
                );
                $lines[] = 'Медиана этого контекста: ' . $baseline;
                if (isset($details['baseline_context'])) {
                    $lines[] = 'Контекст нормы: '
                        . $this->baselineContext((string) $details['baseline_context']);
                }
                if (isset($details['baseline_weeks'])) {
                    $lines[] = 'История контекста: '
                        . $this->text($details['baseline_weeks']) . ' нед.';
                }
            } else {
                $lines[] = 'Обычный уровень: ' . $baseline;
            }
        }
        if ($kind === 'prediction' && isset($details['slope_percent_per_day'])) {
            $lines[] = 'Рост: ' . $this->text($details['slope_percent_per_day']) . ' п.п./сутки';
        }
        if ($kind === 'prediction' && isset($details['predicted_warning_at'])) {
            $lines[] = 'Прогноз порога: ' . $this->timestamp($details['predicted_warning_at']);
        }
        if ($kind === 'prediction' && isset($details['aliases']) && is_array($details['aliases']) && $details['aliases'] !== []) {
            $aliases = array_map(fn (mixed $alias): string => $this->text($alias), $details['aliases']);
            $lines[] = 'Эквивалентные метрики файловой системы: ' . implode(', ', $aliases);
        }
        if (isset($payload['confidence'])) {
            $label = $kind === 'prediction'
                ? 'Качество прогноза'
                : (isset($details['baseline_context']) ? 'Оценка отклонения' : 'Уверенность');
            $lines[] = $label . ': ' . round((float) $payload['confidence'] * 100) . '%';
        }
        $lines[] = 'Время наблюдения: ' . $time;

        return [
            'subject' => $kind === 'prediction'
                ? sprintf('📈 Прогноз MirvMon: %s / %s', $server, $metric)
                : sprintf('🔎 Необычное поведение: %s / %s', $server, $metric),
            'body' => implode("\n", $lines),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function observationLink(array $payload): ?string
    {
        $id = filter_var(
            $payload['observation_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($this->publicBaseUrl === null || $id === false) {
            return null;
        }
        return 'Открыть наблюдение: ' . $this->publicBaseUrl . '/observations#observation-' . $id;
    }

    /** @param array<string, mixed> $payload */
    private function serverLink(array $payload): ?string
    {
        $serverId = filter_var(
            $payload['server_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($this->publicBaseUrl === null || $serverId === false) {
            return null;
        }

        return 'Открыть сервер: ' . $this->publicBaseUrl . '/servers/' . $serverId;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{subject: string, body: string}
     */
    private function storageMessage(string $eventType, array $payload, string $time): array
    {
        $server = $this->text($payload['server_name'] ?? 'unknown');
        $target = ($payload['target'] ?? '') === 'array' ? 'RAID-массив' : 'Накопитель';
        $name = $this->text($payload['name'] ?? $payload['subject'] ?? 'unknown');
        $health = $this->text($payload['health'] ?? 'unknown');
        $severity = $this->text($payload['severity'] ?? 'warning');
        $recovered = $eventType === 'storage_recovered';
        $state = match ($health) {
            'healthy' => 'исправно',
            'degraded' => 'деградация',
            'failed' => 'отказ',
            'unknown' => 'неизвестно',
            'unsupported' => 'не поддерживается',
            'no_access' => 'нет доступа',
            'not_present' => 'не обнаружено',
            'partial' => 'частичные данные',
            default => $health,
        };
        $lines = [
            'Сервер: ' . $server,
            'Объект: ' . $target . ' ' . $name,
            'Состояние: ' . $state . ' (' . $health . ')',
        ];
        $reason = $this->text($payload['reason'] ?? '');
        if ($reason !== '') {
            $lines[] = 'Причина: ' . $reason;
        }
        $details = is_array($payload['details'] ?? null) ? $payload['details'] : [];
        if (($payload['target'] ?? '') === 'array') {
            foreach ([
                'level' => 'Уровень RAID',
                'devices_active' => 'Активных дисков',
                'devices_total' => 'Всего дисков',
                'devices_failed' => 'Отказавших дисков',
                'devices_spare' => 'Запасных дисков',
                'sync_action' => 'Синхронизация',
                'sync_progress' => 'Прогресс синхронизации',
            ] as $field => $label) {
                if (isset($details[$field]) && !is_array($details[$field])) {
                    $value = $this->text($details[$field]);
                    $lines[] = $label . ': ' . $value . ($field === 'sync_progress' ? '%' : '');
                }
            }
        } else {
            foreach ([
                'kind' => 'Тип',
                'model' => 'Модель',
                'temperature_c' => 'Температура, °C',
                'smart_status_passed' => 'SMART status',
                'reallocated_sectors' => 'Переназначено секторов',
                'pending_sectors' => 'Нестабильных секторов',
                'uncorrectable_sectors' => 'Неисправимых ошибок',
                'nvme_percentage_used' => 'Износ, %',
                'nvme_media_errors' => 'Ошибок носителя',
                'nvme_critical_warning' => 'Критическое предупреждение',
            ] as $field => $label) {
                if (isset($details[$field]) && !is_array($details[$field])) {
                    $lines[] = $label . ': ' . $this->text($details[$field]);
                }
            }
        }
        $lines[] = 'Серьёзность: ' . $severity;
        $lines[] = 'Время события: ' . $time;

        return [
            'subject' => $recovered
                ? sprintf('✅ Хранилище восстановлено: %s / %s %s', $server, $target, $name)
                : sprintf(
                    '%s %s: %s / %s %s',
                    $severity === 'critical' ? '🚨' : '⚠️',
                    $severity === 'critical' ? 'Критическая проблема хранилища' : 'Предупреждение хранилища',
                    $server,
                    $target,
                    $name
                ),
            'body' => implode("\n", $lines),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{subject: string, body: string}
     */
    private function websiteMessage(string $eventType, array $payload, string $time): array
    {
        $website = $this->text($payload['website_name'] ?? 'unknown');
        $endpoint = $this->text($payload['endpoint_name'] ?? '');
        $severity = $this->text($payload['severity'] ?? 'warning');
        $recovered = str_ends_with($eventType, '_recovered')
            || ($payload['event'] ?? null) === 'recovered';
        $kind = match ((string) ($payload['kind'] ?? $payload['type'] ?? 'website')) {
            'website_http' => 'доступность сайта',
            'website_assertion' => 'проверка содержимого',
            'website_performance' => 'скорость ответа',
            'website_tls' => 'сертификат TLS',
            'website_domain' => 'срок регистрации домена',
            default => 'проверка сайта',
        };
        $object = $endpoint === '' ? $website : $website . ' / ' . $endpoint;
        $lines = [
            'Сайт: ' . $website,
            'Проверка: ' . $kind,
        ];
        if ($endpoint !== '') {
            $lines[] = 'Точка проверки: ' . $endpoint;
        }
        $safeUrl = (new WebsiteUrlSanitizer())->forDisplay($this->text($payload['safe_url'] ?? ''));
        if ($safeUrl !== '') {
            $lines[] = 'URL: ' . $safeUrl;
        }
        if (isset($payload['expected'])) {
            $lines[] = 'Ожидание: ' . $this->text($payload['expected']);
        }
        if (isset($payload['actual'])) {
            $lines[] = 'Факт: ' . $this->text($payload['actual']);
        }
        $lines[] = 'Серьёзность: ' . $severity;
        $lines[] = 'Время события: ' . (isset($payload['effective_at'])
            ? $this->timestamp($payload['effective_at'])
            : $time);

        return [
            'subject' => $recovered
                ? '✅ Сайт восстановлен: ' . $object
                : ($severity === 'critical' ? '🚨' : '⚠️') . ' Проблема сайта: ' . $object,
            'body' => implode("\n", $lines),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function websiteLink(array $payload): ?string
    {
        $websiteId = filter_var(
            $payload['website_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($this->publicBaseUrl === null || $websiteId === false) {
            return null;
        }
        $url = $this->publicBaseUrl . '/sites/' . $websiteId . '?tab=events';
        $alertId = filter_var(
            $payload['alert_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($alertId !== false) {
            $url .= '#incident-' . $alertId;
        }

        return 'Открыть сайт: ' . $url;
    }

    private function baselineContext(string $context): string
    {
        return match ($context) {
            'weekly_hour' => 'тот же день недели и время',
            'day_type_hour' => 'выходной/рабочий день и время',
            'hour_of_day' => 'это время суток',
            default => 'исторический профиль',
        };
    }

    private function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $seconds %= 86400;
        $hours = intdiv($seconds, 3600);
        $seconds %= 3600;
        $minutes = intdiv($seconds, 60);
        $seconds %= 60;

        $parts = [];
        if ($days > 0) {
            $parts[] = $days . ' д';
        }
        if ($hours > 0) {
            $parts[] = $hours . ' ч';
        }
        if ($minutes > 0) {
            $parts[] = $minutes . ' мин';
        }
        if ($seconds > 0 || $parts === []) {
            $parts[] = $seconds . ' сек';
        }

        return implode(' ', $parts);
    }

    private function timestamp(mixed $value): string
    {
        $text = $this->text($value);
        if ($text === 'unknown') {
            return $text;
        }

        try {
            return (new DateTimeImmutable($text))
                ->setTimezone($this->timezone)
                ->format('d.m.Y H:i:s T');
        } catch (Throwable) {
            return $text;
        }
    }

    private function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return 'unknown';
    }
}
