<?php

declare(strict_types=1);

namespace App\Controllers;

use App\I18n\Translator;
use App\I18n\TwigTranslation;
use App\Repositories\IncidentRepository;
use App\Repositories\NotificationOutboxRepository;
use DateTimeImmutable;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Throwable;

final class AlertController
{
    private readonly IncidentRepository $incidents;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Twig $twig,
        private readonly NotificationOutboxRepository $outbox,
        private readonly Translator $translator = new Translator(),
        ?IncidentRepository $incidents = null
    ) {
        $this->incidents = $incidents ?? new IncidentRepository($this->pdo);
        TwigTranslation::register($this->twig->getEnvironment(), $this->translator);
    }

    /** @param array<string, string> $args */
    public function index(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();
        $view = ($query['view'] ?? null) === 'history' ? 'history' : 'active';
        $filters = $this->filters($query);
        $events = $view === 'history'
            ? $this->incidents->history($filters)
            : $this->incidents->active($filters);

        return $this->twig->render($response, 'alerts/index.twig', [
            'title' => $this->translator->trans('incidents.title'),
            'view' => $view,
            'events' => $events,
            'filters' => [
                'server_id' => $filters['server_id'] ?? '',
                'source_type' => $filters['source_type'] ?? '',
                'group_id' => $filters['group_id'] ?? '',
                'website_id' => $filters['website_id'] ?? '',
                'endpoint_id' => $filters['endpoint_id'] ?? '',
                'kind' => $filters['kind'] ?? '',
                'severity' => $filters['severity'] ?? '',
                'from' => $this->displayDate($query['from'] ?? null),
                'to' => $this->displayDate($query['to'] ?? null),
            ],
            'server_options' => $this->incidents->serverOptions(),
            'group_options' => $this->incidents->groupOptions(),
            'website_options' => $this->incidents->websiteOptions(),
            'endpoint_options' => $this->incidents->endpointOptions(),
        ]);
    }

    /** @param array<string, string> $args */
    public function markAsResolved(Request $request, Response $response, array $args): Response
    {
        $alertId = filter_var(
            $args['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($alertId === false) {
            $this->flashKey('alert.flash.not_found', 'error');
            return $this->redirect($response);
        }

        try {
            $userId = filter_var(
                $_SESSION['user_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $username = $_SESSION['username'] ?? null;
            $resolved = (new \App\Services\ManualIncidentResolution($this->pdo, $this->outbox))->resolve(
                (int) $alertId, $userId === false ? null : $userId, is_string($username) ? $username : null
            );
            $this->flashKey(
                $resolved ? 'alert.flash.resolved' : 'alert.flash.already_resolved',
                $resolved ? 'success' : 'warning'
            );
        } catch (Throwable) {
            $this->flashKey('alert.flash.update_failed', 'error');
        }

        return $this->redirect($response);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{source_type?: string, server_id?: int, website_id?: int, endpoint_id?: int, group_id?: int, kind?: string, severity?: string, from?: string, to?: string}
     */
    private function filters(array $query): array
    {
        $filters = [];
        $sourceType = $query['source_type'] ?? null;
        if (is_string($sourceType) && in_array($sourceType, ['server', 'website'], true)) {
            $filters['source_type'] = $sourceType;
        }
        foreach (['server_id', 'website_id', 'endpoint_id', 'group_id'] as $name) {
            $value = filter_var(
                $query[$name] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($value !== false) {
                $filters[$name] = $value;
            }
        }

        $kind = $query['kind'] ?? null;
        if (is_string($kind) && in_array($kind, ['metric', 'service', 'offline', 'storage'], true)) {
            $filters['kind'] = $kind;
        }
        $severity = $query['severity'] ?? null;
        if (is_string($severity) && in_array($severity, ['warning', 'critical'], true)) {
            $filters['severity'] = $severity;
        }

        $from = $this->date($query['from'] ?? null);
        if ($from !== null) {
            $filters['from'] = $from->format('Y-m-d 00:00:00P');
        }
        $to = $this->date($query['to'] ?? null);
        if ($to !== null) {
            $filters['to'] = $to->modify('+1 day')->format('Y-m-d 00:00:00P');
        }

        return $filters;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $date;
    }

    private function displayDate(mixed $value): string
    {
        $date = $this->date($value);
        return $date?->format('Y-m-d') ?? '';
    }

    private function flashKey(string $key, string $type): void
    {
        $_SESSION['flash_message'] = $this->translator->trans($key);
        $_SESSION['flash_type'] = $type;
    }

    private function redirect(Response $response): Response
    {
        return $response->withHeader('Location', '/alerts')->withStatus(302);
    }
}
