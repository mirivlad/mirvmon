<?php

declare(strict_types=1);

namespace Tests\Integration\Controllers;

use App\Controllers\AgentController;
use App\Database\ConnectionFactory;
use App\Database\Migrator;
use App\Services\AgentArtifactCatalog;
use App\Services\AgentCredentialIssuer;
use App\Services\AgentInstallerService;
use App\Services\WindowsInstallerPackageService;
use App\Services\AgentUpdateService;
use App\Services\AgentVersionService;
use App\Services\WebsiteProbeAssignmentService;
use App\Repositories\AgentUpdateRepository;
use App\Services\PublicUrlResolver;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AgentControllerTest extends TestCase
{
    private static ?PDO $pdo = null;
    private AgentController $controller;
    private AgentCredentialIssuer $issuer;
    private int $serverId;
    private string $artifactDirectory;

    public static function setUpBeforeClass(): void
    {
        if (getenv('TEST_DB_HOST') === false) {
            self::markTestSkipped('Set TEST_DB_* to run the TimescaleDB integration suite.');
        }

        self::$pdo = ConnectionFactory::connect([
            'DB_HOST' => (string) getenv('TEST_DB_HOST'),
            'DB_PORT' => (string) (getenv('TEST_DB_PORT') ?: '5432'),
            'DB_NAME' => (string) getenv('TEST_DB_NAME'),
            'DB_USERNAME' => (string) getenv('TEST_DB_USERNAME'),
            'DB_PASSWORD' => (string) getenv('TEST_DB_PASSWORD'),
            'DB_SSLMODE' => (string) (getenv('TEST_DB_SSLMODE') ?: 'disable'),
        ]);
        (new Migrator(self::$pdo, dirname(__DIR__, 3) . '/migrations'))->migrate();
    }

    protected function setUp(): void
    {
        self::$pdo?->beginTransaction();
        $this->serverId = (int) self::$pdo?->query(
            "INSERT INTO servers (name) VALUES ('agent-controller-server') RETURNING id"
        )->fetchColumn();
        $this->issuer = new AgentCredentialIssuer(self::$pdo, str_repeat('k', 32));
        $this->artifactDirectory = $this->createArtifactDirectory();
        $artifacts = AgentArtifactCatalog::load($this->artifactDirectory);
        $updates = new AgentUpdateService(
            self::$pdo,
            new AgentUpdateRepository(self::$pdo),
            new AgentVersionService(),
            $artifacts
        );
        $compiler = $this->artifactDirectory . '/fake-makensis';
        file_put_contents($compiler, <<<'SH'
#!/bin/sh
set -eu
for argument in "$@"; do
    case "$argument" in
        -DOUTPUT_FILE=*) output=${argument#-DOUTPUT_FILE=} ;;
    esac
done
printf 'MZcontroller-installer' > "$output"
SH
        );
        chmod($compiler, 0700);
        $this->controller = new AgentController(
            self::$pdo,
            new PublicUrlResolver(''),
            $this->issuer,
            new AgentInstallerService(),
            new WindowsInstallerPackageService(
                dirname(__DIR__, 3) . '/resources/agent/windows',
                $compiler,
                $this->artifactDirectory . '/work'
            ),
            static fn (): AgentArtifactCatalog => $artifacts,
            static fn (): AgentUpdateService => $updates,
            new WebsiteProbeAssignmentService(self::$pdo)
        );
    }

    protected function tearDown(): void
    {
        if (self::$pdo?->inTransaction()) {
            self::$pdo->rollBack();
        }
    }

    public function testInstallerUsesRequestOriginAndConsumesCredential(): void
    {
        $installerToken = $this->issuer->issueInstaller($this->serverId);
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'https://download.example/agent/install.sh?token=' . $installerToken
        );

        $response = $this->controller->generateInstallScript(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(
            'https://download.example/api/v1/metrics',
            (string) $response->getBody()
        );
        self::assertStringNotContainsString('?token=', (string) $response->getBody());

        $reused = $this->controller->generateInstallScript(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );
        self::assertSame(403, $reused->getStatusCode());
    }

    public function testWindowsActivationConsumesInstallerCredentialAndReturnsProtectedConfig(): void
    {
        $installerToken = $this->issuer->issueInstaller($this->serverId);
        $request = (new ServerRequestFactory())
            ->createServerRequest(
                'POST',
                'https://download.example/api/v1/agent/install'
            )
            ->withHeader('Authorization', 'Bearer ' . $installerToken);

        $response = $this->controller->activateInstaller(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $config = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://download.example/api/v1/metrics', $config['api_url']);
        self::assertSame(
            'https://download.example/api/v1/agent/config',
            $config['config_url']
        );
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $config['token']);
        self::assertSame('%PROGRAMDATA%\\MirvMon\\Agent\\queue.json', $config['queue_path']);
        self::assertStringNotContainsString($installerToken, (string) $response->getBody());

        $reused = $this->controller->activateInstaller(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );
        self::assertSame(401, $reused->getStatusCode());
        self::assertSame(
            ['error' => ['code' => 'invalid_token']],
            json_decode((string) $reused->getBody(), true)
        );
    }

    public function testWindowsActivationRejectsMissingCredential(): void
    {
        $response = $this->controller->activateInstaller(
            (new ServerRequestFactory())->createServerRequest(
                'POST',
                'https://download.example/api/v1/agent/install'
            ),
            (new ResponseFactory())->createResponse(),
            []
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testNativeArtifactIsPublicAndStrictlyAllowlisted(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'https://download.example/agent/binaries/linux-amd64'
        );
        $artifact = $this->controller->downloadBinary(
            $request,
            (new ResponseFactory())->createResponse(),
            ['artifact' => 'linux-amd64']
        );

        self::assertSame(200, $artifact->getStatusCode());
        self::assertSame('application/octet-stream', $artifact->getHeaderLine('Content-Type'));
        self::assertSame(
            'attachment; filename="mirvmon-agent-linux-amd64"',
            $artifact->getHeaderLine('Content-Disposition')
        );
        self::assertSame('linux-agent', (string) $artifact->getBody());

        $forbidden = $this->controller->downloadBinary(
            $request,
            (new ResponseFactory())->createResponse(),
            ['artifact' => '../../.env']
        );
        self::assertSame(404, $forbidden->getStatusCode());
    }

    public function testWindowsExeDownloadConsumesUrlTicketAndCreatesSeparateActivationCredential(): void
    {
        $downloadTicket = $this->issuer->issueWindowsDownload($this->serverId);
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'https://download.example/agent/install.exe?token=' . $downloadTicket
        );

        $response = $this->controller->generateWindowsInstaller(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            'application/vnd.microsoft.portable-executable',
            $response->getHeaderLine('Content-Type')
        );
        self::assertSame(
            'attachment; filename="MirvMon-Agent-Setup.exe"',
            $response->getHeaderLine('Content-Disposition')
        );
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertStringStartsWith('MZ', (string) $response->getBody());
        self::assertSame(
            '1',
            (string) self::$pdo?->query(
                'SELECT count(*) FROM windows_installer_download_tokens WHERE consumed_at IS NOT NULL'
            )->fetchColumn()
        );
        self::assertSame(
            '1',
            (string) self::$pdo?->query(
                'SELECT count(*) FROM installer_tokens WHERE consumed_at IS NULL'
            )->fetchColumn()
        );

        $secondDownload = $this->controller->generateWindowsInstaller(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );
        self::assertSame(403, $secondDownload->getStatusCode());
    }

    public function testFailedWindowsPackageBuildConsumesTicketAndRevokesActivationCredential(): void
    {
        $downloadTicket = $this->issuer->issueWindowsDownload($this->serverId);
        $compiler = $this->artifactDirectory . '/fake-makensis';
        file_put_contents($compiler, "#!/bin/sh\nexit 7\n");
        chmod($compiler, 0700);

        $response = $this->controller->generateWindowsInstaller(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                'https://download.example/agent/install.exe?token=' . $downloadTicket
            ),
            (new ResponseFactory())->createResponse(),
            []
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            '0',
            (string) self::$pdo?->query(
                'SELECT count(*) FROM windows_installer_download_tokens WHERE consumed_at IS NULL'
            )->fetchColumn()
        );
        self::assertSame(
            '0',
            (string) self::$pdo?->query(
                'SELECT count(*) FROM installer_tokens WHERE consumed_at IS NULL'
            )->fetchColumn()
        );
    }

    public function testAgentCanPullOnlyItsOwnConfigurationWithBearerToken(): void
    {
        $credential = $this->issuer->exchange(
            $this->issuer->issueInstaller($this->serverId)
        );
        self::$pdo?->prepare(
            'UPDATE agent_configs
             SET interval_seconds = 30,
                 monitor_services = CAST(:services AS jsonb),
                 enabled = TRUE
             WHERE server_id = :server_id'
        )->execute([
            'server_id' => $this->serverId,
            'services' => '["postgresql.service"]',
        ]);
        $request = (new ServerRequestFactory())
            ->createServerRequest(
                'GET',
                'https://download.example/api/v1/agent/config'
            )
            ->withHeader('Authorization', 'Bearer ' . $credential->token);

        $response = $this->controller->getAgentConfig(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [
                'enabled' => true,
                'interval_seconds' => 30,
                'monitor_services' => ['postgresql.service'],
            ],
            json_decode((string) $response->getBody(), true)
        );
        self::assertStringNotContainsString($credential->token, (string) $response->getBody());
    }

    public function testAgentConfigurationAdvertisesServiceActivationOnlyToCapableAgents(): void
    {
        $credential = $this->issuer->exchange(
            $this->issuer->issueInstaller($this->serverId)
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'https://download.example/api/v1/agent/config')
            ->withHeader('Authorization', 'Bearer ' . $credential->token);
        $legacy = json_decode(
            (string) $this->controller->getAgentConfig(
                $request,
                (new ResponseFactory())->createResponse(),
                []
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertArrayNotHasKey('service_activation_v1', $legacy);

        self::$pdo?->prepare(
            "UPDATE servers
             SET agent_capabilities = '[\"self_update_v1\",\"service_activation_v1\"]'::jsonb
             WHERE id = :server_id"
        )->execute(['server_id' => $this->serverId]);
        $capable = json_decode(
            (string) $this->controller->getAgentConfig(
                $request,
                (new ResponseFactory())->createResponse(),
                []
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertTrue($capable['service_activation_v1']);
    }

    public function testAgentConfigurationIncludesOnlyItsActiveUpdateCommand(): void
    {
        $credential = $this->issuer->exchange(
            $this->issuer->issueInstaller($this->serverId)
        );
        self::$pdo?->prepare(
            "UPDATE servers
             SET agent_version = 'v0.4.2',
                 agent_artifact = 'linux-amd64',
                 agent_capabilities = '[\"self_update_v1\"]'::jsonb
             WHERE id = :server_id"
        )->execute(['server_id' => $this->serverId]);
        $updates = new AgentUpdateService(
            self::$pdo,
            new AgentUpdateRepository(self::$pdo),
            new AgentVersionService(),
            AgentArtifactCatalog::load($this->artifactDirectory)
        );
        $command = $updates->request($this->serverId, null);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'https://download.example/api/v1/agent/config')
            ->withHeader('Authorization', 'Bearer ' . $credential->token);
        $response = $this->controller->getAgentConfig(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($command['id'], $body['update_command']['id'] ?? null);
        self::assertSame('linux-amd64', $body['update_command']['artifact'] ?? null);
        self::assertArrayNotHasKey('token', $body['update_command'] ?? []);
        self::assertArrayNotHasKey('url', $body['update_command'] ?? []);
    }

    public function testRemoteProbeConfigContainsOnlyJobsAssignedToAuthenticatedEnabledAgent(): void
    {
        $credential = $this->issuer->exchange(
            $this->issuer->issueInstaller($this->serverId)
        );
        self::$pdo?->prepare(
            'UPDATE agent_configs SET website_probe_enabled = TRUE WHERE server_id = :server_id'
        )->execute(['server_id' => $this->serverId]);
        self::$pdo?->prepare(
            "UPDATE servers
             SET agent_capabilities = '[\"self_update_v1\",\"website_probe_v1\"]'::jsonb
             WHERE id = :server_id"
        )->execute(['server_id' => $this->serverId]);

        $websiteId = (int) self::$pdo?->query(
            "INSERT INTO websites (name) VALUES ('assigned-site') RETURNING id"
        )->fetchColumn();
        $endpointId = (int) self::$pdo?->query(
            "INSERT INTO website_endpoints
                (website_id, name, url, is_primary, method, interval_seconds, timeout_seconds)
             VALUES ({$websiteId}, 'Home', 'https://assigned.example/', TRUE, 'GET', 30, 5)
             RETURNING id"
        )->fetchColumn();
        self::$pdo?->exec(
            "INSERT INTO website_probe_agents (website_id, server_id)
             VALUES ({$websiteId}, {$this->serverId})"
        );

        $otherServer = (int) self::$pdo?->query(
            "INSERT INTO servers (name) VALUES ('other-probe') RETURNING id"
        )->fetchColumn();
        self::$pdo?->exec(
            "INSERT INTO agent_configs (server_id, website_probe_enabled)
             VALUES ({$otherServer}, TRUE)"
        );
        $otherWebsite = (int) self::$pdo?->query(
            "INSERT INTO websites (name) VALUES ('other-site') RETURNING id"
        )->fetchColumn();
        self::$pdo?->query(
            "INSERT INTO website_endpoints
                (website_id, name, url, is_primary, method, interval_seconds, timeout_seconds)
             VALUES ({$otherWebsite}, 'Other', 'https://other.example/', TRUE, 'GET', 60, 5)"
        );
        self::$pdo?->exec(
            "INSERT INTO website_probe_agents (website_id, server_id)
             VALUES ({$otherWebsite}, {$otherServer})"
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'https://download.example/api/v1/agent/config')
            ->withHeader('Authorization', 'Bearer ' . $credential->token);
        $response = $this->controller->getAgentConfig(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertCount(1, $body['probe_jobs']);
        self::assertSame($websiteId, $body['probe_jobs'][0]['website_id']);
        self::assertSame($endpointId, $body['probe_jobs'][0]['endpoint_id']);
        self::assertSame('https://assigned.example/', $body['probe_jobs'][0]['url']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $body['probe_revision']);

        self::$pdo?->prepare(
            'UPDATE agent_configs SET website_probe_enabled = FALSE WHERE server_id = :server_id'
        )->execute(['server_id' => $this->serverId]);
        $disabled = $this->controller->getAgentConfig(
            $request,
            (new ResponseFactory())->createResponse(),
            []
        );
        $disabledBody = json_decode((string) $disabled->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $disabledBody['probe_jobs']);
    }

    public function testAgentConfigurationAdvertisesStorageHealthOnlyToCapableAgents(): void
    {
        $credential = $this->issuer->exchange(
            $this->issuer->issueInstaller($this->serverId)
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'https://download.example/api/v1/agent/config')
            ->withHeader('Authorization', 'Bearer ' . $credential->token);
        $legacy = json_decode(
            (string) $this->controller->getAgentConfig(
                $request,
                (new ResponseFactory())->createResponse(),
                []
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertArrayNotHasKey('storage_health_v1', $legacy);
        self::assertArrayNotHasKey('storage_poll_interval_seconds', $legacy);

        self::$pdo?->prepare(
            "UPDATE servers
             SET agent_capabilities = '[\"storage_health_v1\"]'::jsonb
             WHERE id = :server_id"
        )->execute(['server_id' => $this->serverId]);
        self::$pdo?->prepare(
            'UPDATE agent_configs
             SET storage_poll_interval_seconds = 600
             WHERE server_id = :server_id'
        )->execute(['server_id' => $this->serverId]);
        $capable = json_decode(
            (string) $this->controller->getAgentConfig(
                $request,
                (new ResponseFactory())->createResponse(),
                []
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertTrue($capable['storage_health_v1']);
        self::assertSame(600, $capable['storage_poll_interval_seconds']);
    }

    public function testAdministrativeAgentConfigStoresBoundedStorageInterval(): void
    {
        $get = json_decode(
            (string) $this->controller->getConfig(
                (new ServerRequestFactory())->createServerRequest('GET', '/agent/' . $this->serverId . '/config'),
                (new ResponseFactory())->createResponse(),
                ['id' => (string) $this->serverId]
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame(300, $get['storage_poll_interval_seconds']);

        $body = [
            'interval_seconds' => 60,
            'monitor_services' => [],
            'enabled' => true,
            'website_probe_enabled' => false,
            'storage_poll_interval_seconds' => 600,
        ];
        $saved = $this->controller->updateConfig(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/agent/' . $this->serverId . '/config')
                ->withParsedBody($body),
            (new ResponseFactory())->createResponse(),
            ['id' => (string) $this->serverId]
        );
        self::assertSame(200, $saved->getStatusCode());
        self::assertSame('600', (string) self::$pdo?->query(
            'SELECT storage_poll_interval_seconds FROM agent_configs WHERE server_id = ' . $this->serverId
        )->fetchColumn());

        $invalid = $this->controller->updateConfig(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/agent/' . $this->serverId . '/config')
                ->withParsedBody(array_replace($body, ['storage_poll_interval_seconds' => 30])),
            (new ResponseFactory())->createResponse(),
            ['id' => (string) $this->serverId]
        );
        self::assertSame(422, $invalid->getStatusCode());
    }

    private function createArtifactDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/mirvmon-controller-artifacts-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);
        $artifacts = [
            'linux-amd64' => ['filename' => 'mirvmon-agent-linux-amd64', 'content' => 'linux-agent'],
            'windows-amd64' => ['filename' => 'mirvmon-agent-windows-amd64.exe', 'content' => 'windows-agent'],
            'windows-legacy-amd64' => [
                'filename' => 'mirvmon-agent-windows-legacy-amd64.exe',
                'content' => 'legacy-windows-agent',
            ],
        ];
        $manifest = ['version' => 'v0.4.3', 'artifacts' => []];
        foreach ($artifacts as $key => $artifact) {
            file_put_contents($directory . '/' . $artifact['filename'], $artifact['content']);
            $manifest['artifacts'][$key] = [
                'filename' => $artifact['filename'],
                'sha256' => hash('sha256', $artifact['content']),
                'size' => strlen($artifact['content']),
                'content_type' => 'application/octet-stream',
            ];
        }
        file_put_contents($directory . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));

        return $directory;
    }
}
