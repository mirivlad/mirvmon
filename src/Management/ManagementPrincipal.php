<?php

declare(strict_types=1);

namespace App\Management;

final readonly class ManagementPrincipal
{
    /** @param list<string> $scopes
     *  @param list<int>|null $serverIds */
    public function __construct(
        public int $tokenId,
        public int $userId,
        public array $scopes,
        public ?array $serverIds,
    ) {
    }

    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function allowsServer(int $serverId): bool
    {
        return $this->serverIds === null || in_array($serverId, $this->serverIds, true);
    }
}
