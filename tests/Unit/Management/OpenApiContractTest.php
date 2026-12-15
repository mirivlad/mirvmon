<?php

declare(strict_types=1);

namespace Tests\Unit\Management;

use App\Management\InventoryOperations;
use App\Management\ManagementTokenStore;
use PHPUnit\Framework\TestCase;

final class OpenApiContractTest extends TestCase
{
    public function testDocumentMatchesOperationRegistry(): void
    {
        $root=dirname(__DIR__,3);
        $document=json_decode((string)file_get_contents($root.'/docs/management-openapi.json'),true,512,JSON_THROW_ON_ERROR);
        self::assertSame('3.1.0',$document['openapi']);
        $operations=[];
        foreach ($document['paths'] as $methods) {
            foreach ($methods as $operation) {
                self::assertContains($operation['x-required-scope'],ManagementTokenStore::SCOPES);
                $operations[]=$operation['x-mcp-tool'];
            }
        }
        self::assertCount(59,$operations);
        self::assertEqualsCanonicalizing(array_merge(['list_servers','get_server'],array_keys(InventoryOperations::definitions())),array_values(array_unique($operations)));
        $generated=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/bin/management-openapi'));
        self::assertSame(file_get_contents($root.'/docs/management-openapi.json'),$generated);
    }
}
