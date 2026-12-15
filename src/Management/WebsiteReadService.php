<?php

declare(strict_types=1);

namespace App\Management;

use PDO;

final class WebsiteReadService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function read(ManagementPrincipal $principal, string $operation, array $input): array
    {
        $id = (int)($input['id'] ?? 0);
        $after = (int)($input['after'] ?? 0);
        $limit = (int)($input['limit'] ?? 50);
        if ($operation === 'list_probe_agents') {
            $params = ['after'=>$after];
            $filter = '';
            if ($principal->serverIds !== null) {
                $filter = ' AND s.id IN (SELECT CAST(value AS bigint) FROM jsonb_array_elements_text(CAST(:allowed AS jsonb)))';
                $params['allowed'] = json_encode($principal->serverIds,JSON_THROW_ON_ERROR);
            }
            $stmt = $this->pdo->prepare("SELECT s.id,s.name FROM servers s JOIN agent_configs c ON c.server_id=s.id
                WHERE s.id>:after AND s.is_active=TRUE AND c.enabled=TRUE AND c.website_probe_enabled=TRUE
                AND jsonb_exists(s.agent_capabilities,'website_probe_v1')".$filter.' ORDER BY s.id LIMIT '.$limit);
            $stmt->execute($params);
            return $this->page($stmt->fetchAll(PDO::FETCH_ASSOC),$limit);
        }
        if ($operation === 'get_website_probe_config') {
            $stmt = $this->pdo->prepare('SELECT central_probe_enabled,probe_quorum FROM websites WHERE id=:id');
            $stmt->execute(['id'=>$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new OperationException(404,'Resource not found.');
            }
            $stmt = $this->pdo->prepare('SELECT server_id FROM website_probe_agents WHERE website_id=:id ORDER BY server_id');
            $stmt->execute(['id'=>$id]);
            $all = array_map('intval',$stmt->fetchAll(PDO::FETCH_COLUMN));
            $allowed = array_values(array_filter($all,$principal->allowsServer(...)));
            return ['id'=>$id,...$row,'agent_ids'=>$allowed,'partial'=>count($allowed)!==count($all)];
        }
        if ($operation === 'get_website') {
            $stmt = $this->pdo->prepare($this->siteSelect().' WHERE w.id=:id');
            $stmt->execute(['id'=>$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new OperationException(404,'Resource not found.');
            }
            return $row;
        }
        if ($operation === 'list_website_endpoints') {
            $stmt = $this->pdo->prepare('SELECT id FROM websites WHERE id=:id');
            $stmt->execute(['id'=>$id]);
            if ($stmt->fetchColumn() === false) {
                throw new OperationException(404,'Resource not found.');
            }
            $stmt = $this->pdo->prepare('SELECT e.id,e.name,e.url,split_part(e.url,\':\',1) AS protocol,e.is_primary,e.method,e.interval_seconds,e.timeout_seconds,e.tls_expiry_enabled,e.auth_type,
                e.auth_encrypted IS NOT NULL AS has_auth,e.headers_encrypted IS NOT NULL AS has_headers,
                (SELECT count(*) FROM website_content_checks c WHERE c.endpoint_id=e.id) AS content_check_count,
                s.transport_state,s.assertion_state,s.performance_state,s.last_sample_at,s.last_status_code,s.last_total_ms,s.last_error_kind
                FROM website_endpoints e LEFT JOIN website_endpoint_state s ON s.endpoint_id=e.id
                WHERE e.website_id=:id AND e.id>:after ORDER BY e.id LIMIT '.$limit);
            $stmt->execute(['id'=>$id,'after'=>$after]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($items as &$row) {
                // Stored URLs may contain API keys in the query or path. Return only the origin.
                $url = parse_url((string)$row['url']);
                $row['origin'] = is_array($url) && isset($url['scheme'],$url['host'])
                    ? $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '') : null;
                unset($row['url']);
            }
            unset($row);
            return $this->page($items,$limit);
        }
        $params = ['after'=>$after];
        $siteColumn = $operation === 'list_certificates' ? 't.website_id' : 'w.id';
        $filter = '';
        if ($principal->websiteIds !== null) {
            $filter .= ' AND '.$siteColumn.' IN (SELECT CAST(value AS bigint) FROM jsonb_array_elements_text(CAST(:allowed AS jsonb)))';
            $params['allowed'] = json_encode($principal->websiteIds,JSON_THROW_ON_ERROR);
        }
        if ($id > 0) {
            $filter .= ' AND '.$siteColumn.'=:id';
            $params['id']=$id;
        }
        $sql = match ($operation) {
            'list_websites' => $this->siteSelect().' WHERE w.id>:after'.$filter.' ORDER BY w.id',
            'list_certificates' => "SELECT t.id,t.website_id,t.endpoint_id,t.hostname,t.port,t.source,t.allow_self_signed,split_part(e.url,':',1) AS protocol,
                COALESCE(s.status,'no_data') AS status,s.subject,s.issuer,s.fingerprint_sha256,s.not_before,s.not_after,s.checked_at,s.error_kind,
                floor(extract(epoch FROM (s.not_after-CURRENT_TIMESTAMP))/86400)::integer AS days_remaining
                FROM website_tls_targets t JOIN website_endpoints e ON e.id=t.endpoint_id LEFT JOIN website_tls_state s ON s.tls_target_id=t.id
                WHERE t.id>:after".$filter.' ORDER BY t.id',
            default => throw new OperationException(404,'Operation not found.'),
        };
        $stmt = $this->pdo->prepare($sql.' LIMIT '.$limit);
        $stmt->execute($params);
        return $this->page($stmt->fetchAll(PDO::FETCH_ASSOC),$limit);
    }

    private function siteSelect(): string
    {
        return "SELECT w.id,w.name,w.group_id,w.is_active,w.paused_at,w.registration_domain,w.domain_check_enabled,
            w.tls_warning_days,w.tls_critical_days,w.domain_warning_days,w.domain_critical_days,
            COALESCE(s.status,'no_data') AS status,COALESCE(s.active_problem_count,0) AS active_problem_count,
            d.status AS domain_status,d.expires_at AS domain_expires_at,d.checked_at AS domain_checked_at
            FROM websites w LEFT JOIN website_state s ON s.website_id=w.id
            LEFT JOIN website_domain_state d ON d.website_id=w.id";
    }

    /** @param list<array<string,mixed>> $items
     * @return array<string,mixed> */
    private function page(array $items,int $limit): array
    {
        return ['items'=>$items,'next_after'=>count($items)===$limit ? (int)$items[array_key_last($items)]['id'] : null];
    }
}
