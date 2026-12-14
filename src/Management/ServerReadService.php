<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\ServerRepository;
use App\Services\ServerStatusService;
use PDO;

final class ServerReadService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ServerRepository $servers,
        private readonly ServerStatusService $status,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(ManagementPrincipal $principal, int $after, int $limit): array
    {
        $sql = <<<'SQL'
            SELECT s.id, s.name, s.address, s.group_id, g.name AS group_name,
                   s.is_active, s.last_metrics_at, s.os_version, s.offline_timeout_seconds,
                   t.last_used_at AS last_contact_at,
                   COALESCE(a.warning_alerts, 0) AS warning_alerts,
                   COALESCE(a.critical_alerts, 0) AS critical_alerts
            FROM servers s
            LEFT JOIN monitoring_groups g ON g.id = s.group_id
            LEFT JOIN agent_tokens t ON t.server_id = s.id
            LEFT JOIN LATERAL (
                SELECT count(*) FILTER (WHERE severity = 'warning') AS warning_alerts,
                       count(*) FILTER (WHERE severity = 'critical') AS critical_alerts
                FROM alerts WHERE server_id = s.id AND resolved = FALSE
            ) a ON TRUE
            WHERE s.id > :after
            SQL;
        $parameters = ['after' => $after];
        if ($principal->serverIds !== null) {
            if ($principal->serverIds === []) {
                return [];
            }
            $sql .= ' AND s.id IN (SELECT CAST(value AS bigint) FROM jsonb_array_elements_text(CAST(:allowed AS jsonb)))';
            $parameters['allowed'] = json_encode($principal->serverIds, JSON_THROW_ON_ERROR);
        }
        $sql .= ' ORDER BY s.id LIMIT ' . max(1, min(100, $limit));
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $server) {
            $result[] = $this->project($server);
        }
        return $result;
    }

    /** @return array<string, mixed>|null */
    public function get(ManagementPrincipal $principal, int $id): ?array
    {
        if (!$principal->allowsServer($id)) {
            return null;
        }
        $server = $this->servers->find($id);
        if ($server === null) {
            return null;
        }
        return $this->project($server);
    }

    /** @param array<string, mixed> $server
     *  @return array<string, mixed> */
    private function project(array $server): array
    {
        // Explicit projection: no credentials, arbitrary config or process arguments.
        return [
            'id' => (int) $server['id'],
            'name' => $server['name'],
            'address' => $server['address'],
            'group_id' => $server['group_id'] === null ? null : (int) $server['group_id'],
            'group_name' => $server['group_name'],
            'is_active' => $server['is_active'],
            'status' => $this->status->status($server),
            'last_contact_at' => $server['last_contact_at'],
            'last_metrics_at' => $server['last_metrics_at'],
            'os_version' => $server['os_version'] ?? null,
            'warning_alerts' => (int) $server['warning_alerts'],
            'critical_alerts' => (int) $server['critical_alerts'],
        ];
    }
}
