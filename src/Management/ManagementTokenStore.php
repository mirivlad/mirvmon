<?php

declare(strict_types=1);

namespace App\Management;

use App\Security\SecretCipher;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

final class ManagementTokenStore
{
    public const PREFIX = 'mvm_';
    public const SCOPES = ['servers:read', 'servers:write', 'servers:delete', 'groups:read', 'groups:write', 'groups:delete', 'diagnostics:read', 'agents:read', 'agents:configure', 'agents:update', 'thresholds:write', 'websites:read', 'certificates:read', 'websites:write', 'websites:delete', 'checks:execute', 'probes:read', 'probes:write', 'incidents:read', 'incidents:manage', 'observations:read', 'observations:manage', 'maintenance:read', 'maintenance:manage', 'notifications:send', 'monitoring:read'];

    public function __construct(private readonly PDO $pdo, private readonly SecretCipher $cipher)
    {
    }

    /**
     * @param list<string> $scopes
     * @param list<int>|null $serverIds
     * @param list<int>|null $websiteIds
     * @return array{id:int,token:string}
     */
    public function issue(int $ownerId, string $name, array $scopes, ?array $serverIds, ?DateTimeImmutable $expiresAt, ?array $websiteIds = null): array
    {
        $name = trim($name);
        if (($serverIds !== null || $websiteIds !== null) && array_intersect($scopes, ['groups:read', 'groups:write', 'groups:delete']) !== []) {
            throw new InvalidArgumentException('Group permissions require all-server and all-website access.');
        }
        if ($name === '' || strlen($name) > 100 || $scopes === [] || array_diff($scopes, self::SCOPES) !== []
            || ($expiresAt !== null && ($expiresAt <= new DateTimeImmutable() || $expiresAt > new DateTimeImmutable('+365 days')))
            || ($serverIds !== null && ($serverIds === [] || count($serverIds) > 1000))
            || ($websiteIds !== null && ($websiteIds === [] || count($websiteIds) > 1000))) {
            throw new InvalidArgumentException('Invalid token configuration.');
        }
        foreach (array_merge($serverIds ?? [], $websiteIds ?? []) as $id) {
            if ($id < 1) {
                throw new InvalidArgumentException('Invalid resource ID.');
            }
        }

        $token = self::PREFIX . bin2hex(random_bytes(32));
        $statement = $this->pdo->prepare(
            'INSERT INTO management_tokens (owner_user_id, name, token_hash, token_encrypted, scopes, server_ids, website_ids, expires_at)
             SELECT id, :name, :hash, :encrypted, :scopes, :servers, :websites, :expires
             FROM users WHERE id = :owner AND is_active = TRUE AND role = \'admin\' RETURNING id'
        );
        $statement->execute([
            'owner' => $ownerId,
            'name' => $name,
            'hash' => hash('sha256', $token),
            'encrypted' => $this->cipher->encrypt($token),
            'scopes' => json_encode(array_values(array_unique($scopes)), JSON_THROW_ON_ERROR),
            'servers' => $serverIds === null ? null : json_encode(array_values(array_unique($serverIds)), JSON_THROW_ON_ERROR),
            'websites' => $websiteIds === null ? null : json_encode(array_values(array_unique($websiteIds)), JSON_THROW_ON_ERROR),
            'expires' => $expiresAt?->format(DATE_ATOM),
        ]);
        $id = $statement->fetchColumn();
        if ($id === false) {
            throw new InvalidArgumentException('Active administrator required.');
        }

        return ['id' => (int) $id, 'token' => $token];
    }

    public function authenticate(string $header, ?string $oauthResource = null): ?ManagementPrincipal
    {
        if (preg_match(($oauthResource !== null) ? '/^Bearer (mv[mo]_[a-f0-9]{64})$/iD' : '/^Bearer (mvm_[a-f0-9]{64})$/iD', $header, $match) !== 1) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT t.id, t.owner_user_id, t.scopes, t.server_ids, t.website_ids
             FROM management_tokens t JOIN users u ON u.id = t.owner_user_id
             WHERE t.token_hash = :hash AND t.revoked_at IS NULL
               AND (t.oauth_client_id IS NULL OR t.oauth_resource = :resource)
               AND (t.expires_at IS NULL OR t.expires_at > CURRENT_TIMESTAMP) AND u.is_active = TRUE AND u.role = \'admin\''
        );
        $statement->execute(['hash' => hash('sha256', $match[1]), 'resource'=>$oauthResource]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $scopes = json_decode((string) $row['scopes'], true, 512, JSON_THROW_ON_ERROR);
        $ids = $row['server_ids'] === null ? null : json_decode((string) $row['server_ids'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($scopes) || !array_is_list($scopes) || ($ids !== null && (!is_array($ids) || !array_is_list($ids)))) {
            return null;
        }
        $validScopes = [];
        foreach ($scopes as $scope) {
            if (!is_string($scope) || !in_array($scope, self::SCOPES, true)) {
                return null;
            }
            $validScopes[] = $scope;
        }
        $validIds = null;
        if ($ids !== null) {
            $validIds = [];
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    return null;
                }
                $validIds[] = $id;
            }
        }

        $websiteIds = $row['website_ids'] === null ? null : json_decode((string) $row['website_ids'], true, 512, JSON_THROW_ON_ERROR);
        if ($websiteIds !== null && (!is_array($websiteIds) || !array_is_list($websiteIds)
            || array_filter($websiteIds, static fn (mixed $id): bool => !is_int($id) || $id < 1) !== [])) {
            return null;
        }
        return new ManagementPrincipal((int) $row['id'], (int) $row['owner_user_id'], $validScopes, $validIds, $websiteIds);
    }

    /** @return list<array<string, mixed>> */
    public function listForOwner(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name, scopes, server_ids, website_ids, created_at, expires_at, revoked_at, token_encrypted IS NOT NULL AS can_reveal, oauth_client_id IS NOT NULL AS is_oauth, oauth_refresh_expires_at
             FROM management_tokens WHERE owner_user_id = :owner ORDER BY id DESC'
        );
        $statement->execute(['owner' => $ownerId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Only the owning administrator can retrieve a usable, recoverable credential. */
    public function reveal(int $id, int $ownerId): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT t.token_encrypted, t.token_hash FROM management_tokens t JOIN users u ON u.id=t.owner_user_id
             WHERE t.id=:id AND t.owner_user_id=:owner AND t.revoked_at IS NULL
               AND (t.expires_at IS NULL OR t.expires_at > CURRENT_TIMESTAMP)
               AND t.token_encrypted IS NOT NULL AND u.is_active=TRUE AND u.role=\'admin\''
        );
        $statement->execute(['id'=>$id,'owner'=>$ownerId]);
        $row=$statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $token=$this->cipher->decrypt((string)$row['token_encrypted']);
        if (!hash_equals((string)$row['token_hash'],hash('sha256',$token))) {
            throw new \RuntimeException('Management credential integrity check failed.');
        }
        return $token;
    }

    /** Shared fixed-window limit for REST and MCP. */
    public function consumeRequest(ManagementPrincipal $principal): bool
    {
        $statement = $this->pdo->prepare(
            "UPDATE management_tokens
             SET rate_count = CASE WHEN rate_window = date_trunc('minute', statement_timestamp())
                                  THEN rate_count + 1 ELSE 1 END,
                 rate_window = date_trunc('minute', statement_timestamp())
             WHERE id = :id AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > statement_timestamp())
               AND (rate_window IS DISTINCT FROM date_trunc('minute', statement_timestamp()) OR rate_count < 120)"
        );
        $statement->execute(['id' => $principal->tokenId]);
        return $statement->rowCount() === 1;
    }

    public function revoke(int $id, int $ownerId): bool
    {
        $statement = $this->pdo->prepare('UPDATE management_tokens SET revoked_at = CURRENT_TIMESTAMP, token_encrypted = NULL, oauth_refresh_hash = NULL WHERE id = :id AND owner_user_id = :owner AND revoked_at IS NULL');
        $statement->execute(['id' => $id, 'owner' => $ownerId]);
        return $statement->rowCount() === 1;
    }
}
