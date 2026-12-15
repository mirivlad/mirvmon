<?php

declare(strict_types=1);

namespace App\Services;

use App\I18n\Translator;
use InvalidArgumentException;
use PDO;

final class InventoryService
{
    public function __construct(private readonly PDO $pdo, private readonly Translator $translator = new Translator())
    {
    }

    /** @param array<string,mixed> $input */
    public function createServer(array $input): int
    {
        $profile = $this->serverProfile($input);
        $timeout = $this->pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'default_offline_timeout'")?->fetchColumn();
        $default = is_string($timeout) ? json_decode($timeout, true) : null;
        $statement = $this->pdo->prepare(
            'INSERT INTO servers (name, address, group_id, description, offline_timeout_seconds)
             VALUES (:name, :address, :group_id, :description, :timeout) RETURNING id'
        );
        $statement->execute([...$profile, 'timeout' => is_int($default) ? max(0, min(86400, $default)) : 300]);
        $id = (int) $statement->fetchColumn();
        $this->pdo->prepare('INSERT INTO agent_configs (server_id) VALUES (:id)')->execute(['id' => $id]);
        return $id;
    }

    /** @param array<string,mixed> $input */
    public function updateServerProfile(int $id, array $input): bool
    {
        $profile = $this->serverProfile($input);
        $statement = $this->pdo->prepare(
            'UPDATE servers SET name = :name, address = :address, group_id = :group_id,
                description = :description, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $statement->execute([...$profile, 'id' => $id]);
        return $statement->rowCount() === 1;
    }

    /** @param array<string,mixed> $input
     * @return array{name:string,address:?string,group_id:?int,description:?string} */
    public function serverProfile(array $input): array
    {
        $name = $input['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || strlen(trim($name)) > 100) {
            throw new InvalidArgumentException('Invalid server name.');
        }
        $group = $input['group_id'] ?? null;
        $id = $group === null || $group === '' ? null : filter_var($group, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Invalid group ID.');
        }
        if ($id !== null) {
            $stmt = $this->pdo->prepare('SELECT id FROM monitoring_groups WHERE id = :id');
            $stmt->execute(['id' => $id]);
            if ($stmt->fetchColumn() === false) {
                throw new InvalidArgumentException('Group not found.');
            }
        }
        return ['name' => trim($name), 'address' => $this->optionalString($input['address'] ?? null, 255),
            'group_id' => $id, 'description' => $this->optionalString($input['description'] ?? null, 5000)];
    }

    private function optionalString(mixed $value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen(trim($value)) > $max) {
            throw new InvalidArgumentException('Invalid profile field.');
        }
        return trim($value) === '' ? null : trim($value);
    }

    public function deleteServer(int $id): bool
    {
        $this->detachWebsiteProbeAssignments($id);
        $statement = $this->pdo->prepare('DELETE FROM servers WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->rowCount() === 1;
    }

    public function detachWebsiteProbeAssignments(int $serverId): void
    {
        $statement = $this->pdo->prepare('SELECT website_id FROM website_probe_agents WHERE server_id = :id');
        $statement->execute(['id' => $serverId]);
        $ids = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        $this->pdo->prepare('DELETE FROM website_probe_agents WHERE server_id = :id')->execute(['id' => $serverId]);
        $update = $this->pdo->prepare(
            'UPDATE websites SET central_probe_enabled = TRUE, probe_quorum = LEAST(probe_quorum,
                1 + (SELECT count(*) FROM website_probe_agents WHERE website_id = websites.id)) WHERE id = :id'
        );
        foreach ($ids as $id) {
            $update->execute(['id' => $id]);
        }
    }

    /** @return array{name:string,description:?string,icon:string,color:string} */
    public function groupProfile(mixed $body): array
    {
        $body = is_array($body) ? $body : [];
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if (preg_match('/^.{1,100}$/us', $name) !== 1 || preg_match('/\S/u', $name) !== 1) {
            throw new InvalidArgumentException($this->translator->trans('group.validation.name'));
        }
        $description = $body['description'] ?? '';
        if (!is_string($description) || preg_match('/^.{0,5000}$/us', trim($description)) !== 1) {
            throw new InvalidArgumentException($this->translator->trans('group.validation.description'));
        }
        $icon = $body['icon'] ?? 'fa-server';
        if (!is_string($icon) || preg_match('/^fa-[a-z0-9-]{1,47}$/', trim($icon)) !== 1) {
            throw new InvalidArgumentException($this->translator->trans('group.validation.icon'));
        }
        $color = $body['color'] ?? '#3157d5';
        $color = is_string($color) && trim($color) === '' ? '#3157d5' : $color;
        if (!is_string($color) || preg_match('/^#[0-9a-f]{6}$/i', trim($color)) !== 1) {
            throw new InvalidArgumentException($this->translator->trans('group.validation.color'));
        }
        return ['name' => $name, 'description' => trim($description) === '' ? null : trim($description),
            'icon' => trim($icon), 'color' => strtolower(trim($color))];
    }

    public function createGroup(mixed $input): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO monitoring_groups (name, description, icon, color) VALUES (:name, :description, :icon, :color) RETURNING id');
        $stmt->execute($this->groupProfile($input));
        return (int) $stmt->fetchColumn();
    }

    public function updateGroup(int $id, mixed $input): bool
    {
        $stmt = $this->pdo->prepare('UPDATE monitoring_groups SET name = :name, description = :description, icon = :icon, color = :color WHERE id = :id');
        $stmt->execute(['id' => $id, ...$this->groupProfile($input)]);
        return $stmt->rowCount() === 1;
    }

    public function deleteGroup(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM monitoring_groups WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() === 1;
    }
}
