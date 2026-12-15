<?php

declare(strict_types=1);

namespace App\Application;

use App\Backup\DrMaintenanceLock;
use App\Controllers\AdminController;
use App\Controllers\AgentController;
use App\Controllers\AgentFleetController;
use App\Controllers\AgentUpdateController;
use App\Controllers\AlertController;
use App\Controllers\Api\MetricsApiController;
use App\Controllers\Api\MetricsController;
use App\Controllers\Api\WebsiteMetricsApiController;
use App\Controllers\AuditController;
use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\GroupController;
use App\Controllers\LanguageController;
use App\Controllers\ObservationController;
use App\Controllers\PublicStatusController;
use App\Controllers\ReliabilityReportController;
use App\Controllers\ServerController;
use App\Controllers\ServerDetailController;
use App\Controllers\SetupController;
use App\Controllers\SystemController;
use App\Controllers\WebsiteController;
use App\Controllers\WebsiteDetailController;
use App\Http\ErrorResponder;
use App\I18n\Translator;
use App\Middlewares\AdminMiddleware;
use App\Middlewares\AuditTrailMiddleware;
use App\Middlewares\AuthMiddleware;
use App\Middlewares\CsrfMiddleware;
use App\Middlewares\DrMaintenanceMiddleware;
use App\Middlewares\LocaleMiddleware;
use App\Middlewares\OperatorMiddleware;
use App\Middlewares\RequestIdMiddleware;
use App\Middlewares\RequestSizeMiddleware;
use App\Middlewares\SecurityHeadersMiddleware;
use App\Middlewares\SessionMiddleware;
use App\Middlewares\SessionSecurityMiddleware;
use App\Middlewares\TrustedProxyMiddleware;
use Closure;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Factory\AppFactory as SlimAppFactory;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

final class AppFactory
{
    /** @return App<*> */
    public static function create(ContainerInterface $container): App
    {
        $app = SlimAppFactory::create();
        /** @var array<string, mixed> $settings */
        $settings = $container->get('settings');
        /** @var Twig $twig */
        $twig = $container->get(Twig::class);
        /** @var PDO $pdo */
        $pdo = $container->get(PDO::class);
        /** @var Translator $translator */
        $translator = $container->get(Translator::class);
        $translator->refreshLocale();
        $responseFactory = $app->getResponseFactory();
        $locale = new LocaleMiddleware($translator);

        $csrf = new CsrfMiddleware($responseFactory, $twig);
        $auth = new AuthMiddleware($responseFactory, $pdo);
        $admin = new AdminMiddleware($responseFactory);
        $operator = new OperatorMiddleware($responseFactory);
        /** @var AuditTrailMiddleware $auditTrail */
        $auditTrail = $container->get(AuditTrailMiddleware::class);

        $app->get('/login', self::controller($container, AuthController::class, 'form'))->add($csrf);
        $app->post('/login', self::controller($container, AuthController::class, 'login'))->add($csrf);
        $app->get('/setup', self::controller($container, SetupController::class, 'form'))->add($csrf);
        $app->post('/setup', self::controller($container, SetupController::class, 'create'))->add($csrf);

        $app->get('/agent/binaries/{artifact:[a-z0-9-]+}', self::controller($container, AgentController::class, 'downloadBinary'));
        $app->get('/agent/install.sh', self::controller($container, AgentController::class, 'generateInstallScript'));
        $app->get('/agent/install.exe', self::controller($container, AgentController::class, 'generateWindowsInstaller'));
        $app->get('/status', self::controller($container, PublicStatusController::class, 'page'));

        $protected = $app->group('', function (RouteCollectorProxyInterface $group) use ($container, $admin, $operator): void {
            $group->get('/', self::controller($container, DashboardController::class, 'index'));
            $group->post('/logout', self::controller($container, AuthController::class, 'logout'));
            $group->get('/api/dashboard/stats', self::controller($container, DashboardController::class, 'getDashboardData'));
            $group->get('/reports/reliability', self::controller($container, ReliabilityReportController::class, 'index'));
            $group->get('/api/agent-updates/status', self::controller($container, AgentUpdateController::class, 'statuses'));
            $group->get('/api/agents/fleet-status', self::controller($container, AgentFleetController::class, 'status'));
            $group->get('/api/servers/{id}/metrics', self::controller($container, MetricsApiController::class, 'getServerMetrics'));
            $group->get('/api/v1/agent/{id}/services', self::controller($container, MetricsController::class, 'getServices'));
            $group->get('/api/v1/agent/{id}/processes', self::controller($container, MetricsController::class, 'getProcesses'));

            $group->get('/groups', self::controller($container, GroupController::class, 'index'));
            $group->get('/groups/create', self::controller($container, GroupController::class, 'create'))->add($admin);
            $group->post('/groups', self::controller($container, GroupController::class, 'store'))->add($admin);
            $group->get('/groups/{id}/edit', self::controller($container, GroupController::class, 'edit'))->add($admin);
            $group->post('/groups/{id}', self::controller($container, GroupController::class, 'update'))->add($admin);
            $group->post('/groups/{id}/delete', self::controller($container, GroupController::class, 'delete'))->add($admin);
            $group->get('/groups/{id}', self::controller($container, GroupController::class, 'show'));

            $group->get('/server/{id}', static function (ServerRequestInterface $request, ResponseInterface $response, array $arguments): ResponseInterface {
                return $response->withHeader('Location', '/servers/' . $arguments['id'])->withStatus(301);
            });
            $group->get('/servers', self::controller($container, ServerController::class, 'index'));
            $group->get('/agents', self::controller($container, AgentFleetController::class, 'index'));
            $group->get('/servers/create', self::controller($container, ServerController::class, 'create'))->add($admin);
            $group->post('/servers', self::controller($container, ServerController::class, 'store'))->add($admin);
            $group->get('/servers/{id}/edit', self::controller($container, ServerController::class, 'edit'))->add($operator);
            $group->post('/servers/{id}', self::controller($container, ServerController::class, 'update'))->add($admin);
            $group->post('/servers/{id}/delete', self::controller($container, ServerController::class, 'delete'))->add($admin);
            $group->post('/servers/{id}/installers', self::controller($container, ServerController::class, 'installers'))->add($admin);
            $group->post('/servers/agents/update-outdated', self::controller($container, AgentUpdateController::class, 'requestAllOutdated'))->add($admin);
            $group->post('/servers/{id}/agent/update', self::controller($container, AgentUpdateController::class, 'requestUpdate'))->add($admin);
            $group->post('/servers/{id}/website-probe', self::controller($container, ServerController::class, 'toggleWebsiteProbe'))->add($admin);
            $group->post('/servers/{id}/regenerate-token', self::controller($container, ServerController::class, 'regenerateToken'))->add($admin);
            $group->post('/servers/{id}/maintenance', self::controller($container, ServerDetailController::class, 'startMaintenance'))->add($operator);
            $group->post('/servers/{id}/maintenance/cancel', self::controller($container, ServerDetailController::class, 'cancelMaintenance'))->add($operator);
            $group->post('/servers/{id}/thresholds', self::controller($container, ServerDetailController::class, 'saveThresholds'))->add($operator);
            $group->post('/servers/{id}/services', self::controller($container, ServerDetailController::class, 'saveServices'))->add($operator);
            $group->get('/servers/{id}', self::controller($container, ServerDetailController::class, 'show'));

            $group->get('/sites', self::controller($container, WebsiteController::class, 'index'));
            $group->get('/sites/create', self::controller($container, WebsiteController::class, 'create'))->add($admin);
            $group->post('/sites', self::controller($container, WebsiteController::class, 'store'))->add($admin);
            $group->get('/sites/{id}/edit', self::controller($container, WebsiteController::class, 'edit'))->add($admin);
            $group->post('/sites/{id}', self::controller($container, WebsiteController::class, 'update'))->add($admin);
            $group->post('/sites/{id}/delete', self::controller($container, WebsiteController::class, 'delete'))->add($admin);
            $group->post('/sites/{id}/pause', self::controller($container, WebsiteController::class, 'pause'))->add($admin);
            $group->post('/sites/{id}/resume', self::controller($container, WebsiteController::class, 'resume'))->add($admin);
            $group->post('/sites/{id}/check', self::controller($container, WebsiteController::class, 'check'))->add($admin);
            $group->get('/sites/{id}', self::controller($container, WebsiteDetailController::class, 'show'));
            $group->post('/sites/{id}/settings', self::controller($container, WebsiteDetailController::class, 'saveSettings'))->add($admin);
            $group->post('/sites/{id}/maintenance', self::controller($container, WebsiteDetailController::class, 'startMaintenance'))->add($admin);
            $group->post('/sites/{id}/maintenance/cancel', self::controller($container, WebsiteDetailController::class, 'cancelMaintenance'))->add($admin);
            $group->get('/api/sites/{id}/metrics', self::controller($container, WebsiteMetricsApiController::class, 'metrics'));
            $group->get('/api/sites/{id}/status', self::controller($container, WebsiteMetricsApiController::class, 'status'));

            $group->get('/alerts', self::controller($container, AlertController::class, 'index'));
            $group->post('/alerts/{id}/resolve', self::controller($container, AlertController::class, 'markAsResolved'))->add($operator);
            $group->get('/observations', self::controller($container, ObservationController::class, 'index'));
            $group->post('/observations/{id}/handle', self::controller($container, ObservationController::class, 'handle'))->add($operator);
            $group->post('/observations/{id}/accept-normal', self::controller($container, ObservationController::class, 'acceptNormal'))->add($operator);
            $group->post('/observations/{id}/reset-normal', self::controller($container, ObservationController::class, 'resetNormal'))->add($operator);
            $group->post('/observations/{id}/assess', self::controller($container, ObservationController::class, 'assess'))->add($operator);
            $group->get('/agent/{id}/config', self::controller($container, AgentController::class, 'getConfig'));
            $group->post('/agent/{id}/config', self::controller($container, AgentController::class, 'updateConfig'))->add($operator);
            $group->get('/agent/{id}/status', self::controller($container, AgentController::class, 'getStatus'));
        });
        $protected->add($auditTrail)->add($csrf)->add($auth);

        $managementTokens = new \App\Management\ManagementTokenStore($pdo);
        $tokenAdmin = new \App\Management\TokenAdminController($pdo, $managementTokens, $twig, $translator);
        $administration = $app->group('/admin', function (RouteCollectorProxyInterface $group) use ($container, $tokenAdmin): void {
            $group->get('/api-tokens', [$tokenAdmin, 'index']);
            $group->post('/api-tokens', [$tokenAdmin, 'issue']);
            $group->post('/api-tokens/{id:[0-9]+}/revoke', static function (
                ServerRequestInterface $request, ResponseInterface $response, array $args
            ) use ($tokenAdmin): ResponseInterface {
                return $tokenAdmin->revoke($request, $response, (string) $args['id']);
            });
            $group->get('/users', self::controller($container, AdminController::class, 'usersList'));
            $group->post('/users/save', self::controller($container, AdminController::class, 'saveUser'));
            $group->post('/users/{id}/delete', self::controller($container, AdminController::class, 'deleteUser'));
            $group->get('/notifications', self::controller($container, AdminController::class, 'notificationSettings'));
            $group->post('/notifications/save', self::controller($container, AdminController::class, 'saveNotificationSettings'));
            $group->post('/notifications/save-all', self::controller($container, AdminController::class, 'saveAllNotificationSettings'));
            $group->post('/notifications/test/{channel}', self::controller($container, AdminController::class, 'testNotificationTransport'));
            $group->post('/notifications/test', self::controller($container, AdminController::class, 'testNotification'));
            $group->post('/notifications/chimeport/save', self::controller($container, AdminController::class, 'saveChimePortSettings'));
            $group->post('/notifications/chimeport/test', self::controller($container, AdminController::class, 'testChimePortSettings'));
            $group->post('/notifications/queue/retry', self::controller($container, AdminController::class, 'retryNotificationQueue'));
            $group->get('/notifications/queue', self::controller($container, AdminController::class, 'notificationQueue'));
            $group->post('/notifications/queue/{id}/retry', self::controller($container, AdminController::class, 'retryNotificationJob'));
            $group->post('/notifications/queue/{id}/delete', self::controller($container, AdminController::class, 'deleteNotificationJob'));
            $group->post('/notifications/queue/delete', self::controller($container, AdminController::class, 'deleteNotificationQueue'));
            $group->get('/defaults', self::controller($container, AdminController::class, 'defaultSettings'));
            $group->post('/defaults/save', self::controller($container, AdminController::class, 'saveDefaultSettings'));
            $group->post('/language', self::controller($container, LanguageController::class, 'save'));
            $group->post('/defaults/host', self::controller($container, SystemController::class, 'saveHost'));
            $group->post('/defaults/connectivity', self::controller($container, SystemController::class, 'saveConnectivity'));
            // Compatibility for a settings form left open before upgrading from v0.6.3.
            $group->post('/system/host', self::controller($container, SystemController::class, 'saveHost'));
            $group->post('/system/connectivity', self::controller($container, SystemController::class, 'saveConnectivity'));
            $group->get('/system', self::controller($container, SystemController::class, 'index'));
            $group->get('/system/backup', self::controller($container, SystemController::class, 'backup'));
            $group->post('/system/backup/create', self::controller($container, SystemController::class, 'createBackup'));
            $group->get('/system/backup/{id}/download', self::controller($container, SystemController::class, 'downloadBackup'));
            $group->post('/system/restore/upload/start', self::controller($container, SystemController::class, 'beginRestoreUpload'));
            $group->post('/system/restore/upload/chunk', self::controller($container, SystemController::class, 'appendRestoreChunk'));
            $group->post('/system/restore/preflight', self::controller($container, SystemController::class, 'preflightRestore'));
            $group->post('/system/restore/execute', self::controller($container, SystemController::class, 'executeRestore'));
            $group->get('/audit', self::controller($container, AuditController::class, 'index'));
            $group->get('/public-status', self::controller($container, PublicStatusController::class, 'settings'));
            $group->post('/public-status', self::controller($container, PublicStatusController::class, 'save'));
            $group->post('/audit/retention', self::controller($container, AuditController::class, 'saveRetention'));
        });
        $administration->add($auditTrail)->add($csrf)->add($admin)->add($auth);

        // Management credentials are independent of browser sessions and agent tokens.
        $managementServers = new \App\Management\ServerReadService(
            $pdo,
            new \App\Repositories\ServerRepository($pdo),
            new \App\Services\ServerStatusService(new \App\Services\ServerPlatformService())
        );
        $inventory = new \App\Management\InventoryOperations($pdo, new \App\Services\InventoryService($pdo, $translator), new \App\Management\AgentOperations($pdo, static fn (): \App\Services\AgentUpdateService => $container->get(\App\Services\AgentUpdateService::class)),
            new \App\Management\WebsiteOperations($pdo, $container->get(\App\Repositories\WebsiteRepository::class),
                $container->get(\App\Services\WebsiteEndpointValidator::class), $container->get(\App\Repositories\WebsiteCheckQueueRepository::class)), hash_hmac('sha256','mirvmon-management-replay-v1',(string)$settings['app_key']));
        $management = new \App\Management\ManagementController($managementTokens, $managementServers, $inventory);
        $mcp = new \App\Management\McpController(
            $managementTokens,
            $managementServers,
            $inventory,
            (string) ($settings['public_base_url'] ?? ''),
            (string) ($settings['app_version'] ?? 'development')
        );
        $app->any('/mcp', [$mcp, 'handle']);
        $app->get('/api/v1/management/servers', [$management, 'listServers']);
        $app->get('/api/v1/management/servers/{id:[0-9]+}', static function (
            ServerRequestInterface $request, ResponseInterface $response, array $args
        ) use ($management): ResponseInterface {
            return $management->getServer($request, $response, (string) $args['id']);
        });

        foreach ([
            ['GET', '/servers/{id:[0-9]+}/metric-types', 'list_metric_types'],
            ['GET', '/servers/{id:[0-9]+}/metrics', 'get_metrics'],
            ['GET', '/servers/{id:[0-9]+}/latest-metrics', 'get_latest_metrics'],
            ['GET', '/servers/{id:[0-9]+}/services', 'get_services'],
            ['GET', '/servers/{id:[0-9]+}/processes', 'get_processes'],
            ['GET', '/servers/{id:[0-9]+}/agent/config', 'get_agent_config'],
            ['PATCH', '/servers/{id:[0-9]+}/agent/config', 'update_agent_config'],
            ['GET', '/servers/{id:[0-9]+}/agent/services', 'list_monitored_services'],
            ['POST', '/servers/{id:[0-9]+}/agent/services', 'add_monitored_service'],
            ['DELETE', '/servers/{id:[0-9]+}/agent/services', 'remove_monitored_service'],
            ['PUT', '/servers/{id:[0-9]+}/thresholds', 'set_metric_threshold'],
            ['DELETE', '/servers/{id:[0-9]+}/thresholds', 'delete_metric_threshold'],
            ['POST', '/servers/{id:[0-9]+}/agent/update', 'update_agent'],
            ['GET', '/servers/{id:[0-9]+}/agent/update', 'get_agent_update_status'],
            ['GET', '/servers/{id:[0-9]+}/agent/status', 'get_agent_status'],
            ['GET', '/servers/{id:[0-9]+}/thresholds', 'list_metric_thresholds'],
            ['POST', '/notifications/send', 'send_notification'],
            ['GET', '/overview', 'get_overview'],
            ['GET', '/reliability', 'get_reliability_report'],
            ['GET', '/incidents', 'list_incidents'],
            ['GET', '/incidents/{id:[0-9]+}', 'get_incident'],
            ['POST', '/incidents/{id:[0-9]+}/resolve', 'resolve_incident'],
            ['GET', '/observations', 'list_observations'],
            ['GET', '/observations/{id:[0-9]+}', 'get_observation'],
            ['POST', '/observations/{id:[0-9]+}/handle', 'handle_observation'],
            ['POST', '/observations/{id:[0-9]+}/accept-normal', 'accept_observation_as_normal'],
            ['POST', '/observations/{id:[0-9]+}/reset-normal', 'reset_observation_normal'],
            ['POST', '/observations/{id:[0-9]+}/assess', 'assess_observation'],
            ['GET', '/maintenance', 'list_maintenance_windows'],
            ['POST', '/maintenance/start', 'start_maintenance'],
            ['POST', '/maintenance/cancel', 'cancel_maintenance'],
            ['GET', '/probes', 'list_probe_agents'],
            ['GET', '/websites/{id:[0-9]+}/probes', 'get_website_probe_config'],
            ['PUT', '/websites/{id:[0-9]+}/probes', 'update_website_probe_config'],
            ['PATCH', '/servers/{id:[0-9]+}/agent/probe', 'set_agent_probe_enabled'],
            ['POST', '/websites', 'create_website'],
            ['PATCH', '/websites/{id:[0-9]+}', 'update_website'],
            ['DELETE', '/websites/{id:[0-9]+}', 'delete_website'],
            ['POST', '/websites/{id:[0-9]+}/pause', 'pause_website'],
            ['POST', '/websites/{id:[0-9]+}/resume', 'resume_website'],
            ['POST', '/websites/{id:[0-9]+}/check', 'run_website_check'],
            ['POST', '/websites/{id:[0-9]+}/endpoints', 'create_endpoint'],
            ['PATCH', '/websites/{id:[0-9]+}/endpoints', 'update_endpoint'],
            ['DELETE', '/websites/{id:[0-9]+}/endpoints', 'delete_endpoint'],
            ['GET', '/websites', 'list_websites'],
            ['GET', '/websites/{id:[0-9]+}', 'get_website'],
            ['GET', '/websites/{id:[0-9]+}/endpoints', 'list_website_endpoints'],
            ['GET', '/certificates', 'list_certificates'],
            ['GET', '/websites/{id:[0-9]+}/certificates', 'list_certificates'],
            ['GET', '/groups', 'list_groups'],
            ['GET', '/groups/{id:[0-9]+}', 'get_group'],
            ['POST', '/groups', 'create_group'],
            ['PATCH', '/groups/{id:[0-9]+}', 'update_group'],
            ['DELETE', '/groups/{id:[0-9]+}', 'delete_group'],
            ['POST', '/servers', 'create_server'],
            ['PATCH', '/servers/{id:[0-9]+}', 'update_server'],
            ['DELETE', '/servers/{id:[0-9]+}', 'delete_server'],
        ] as [$method, $path, $operation]) {
            $app->map([$method], '/api/v1/management' . $path, static function (
                ServerRequestInterface $request, ResponseInterface $response, array $args
            ) use ($management, $operation): ResponseInterface {
                return $management->inventoryOperation($request, $response, $operation, $args['id'] ?? null);
            });
        }

        $app->post('/api/v1/metrics', self::controller($container, MetricsController::class, 'collectMetrics'));
        $app->get('/api/v1/agent/config', self::controller($container, AgentController::class, 'getAgentConfig'));
        $app->post('/api/v1/agent/install', self::controller($container, AgentController::class, 'activateInstaller'));
        $app->post('/api/v1/agent/update/{command}/status', self::controller($container, AgentUpdateController::class, 'reportStatus'));
        $app->get('/livez', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $response->getBody()->write('alive');
            return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
        });
        $app->get('/readyz', static function (ServerRequestInterface $request, ResponseInterface $response) use ($container): ResponseInterface {
            $container->get(PDO::class)->query('SELECT 1');
            $response->getBody()->write('ready');
            return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
        });

        $app->addBodyParsingMiddleware();
        $app->add(TwigMiddleware::create($app, $twig));
        $app->add(new SessionMiddleware($twig));
        $app->add($locale);
        $app->add(new SessionSecurityMiddleware(
            (string) $settings['session_name'],
            (bool) $settings['session_secure'],
            statelessPaths: [
                '/livez',
                '/readyz',
                '/status',
                '/api/v1/metrics',
                '/api/v1/management/*',
                '/mcp',
                '/agent/binaries/*',
                '/agent/install.sh',
                '/agent/install.exe',
                '/api/v1/agent/config',
                '/api/v1/agent/install',
                '/api/v1/agent/update/*/status',
            ]
        ));
        $app->add(new RequestSizeMiddleware($responseFactory, (int) $settings['max_request_bytes']));
        $app->addRoutingMiddleware();
        $errorMiddleware = $app->addErrorMiddleware(false, false, false);
        $errorMiddleware->setDefaultErrorHandler(new ErrorResponder(
            $responseFactory,
            (bool) $settings['app_debug'],
            ($settings['app_env'] ?? 'production') !== 'test',
            $translator
        ));
        $drRoot = is_string($settings['dr_root'] ?? null) && trim((string) $settings['dr_root']) !== ''
            ? (string) $settings['dr_root']
            : (($settings['app_env'] ?? 'production') === 'test'
                ? sys_get_temp_dir() . '/mirvmon-dr-test-' . getmypid()
                : dirname(__DIR__, 2) . '/var/dr');
        $app->add(new DrMaintenanceMiddleware(
            $responseFactory,
            new DrMaintenanceLock($drRoot)
        ));
        $app->add(new SecurityHeadersMiddleware(new StreamFactory()));
        $app->add(new RequestIdMiddleware());
        /** @var list<string> $trustedProxies */
        $trustedProxies = $settings['trusted_proxies'];
        $app->add(new TrustedProxyMiddleware($trustedProxies));

        return $app;
    }

    /** @return Closure(ServerRequestInterface, ResponseInterface, array<string, string>): ResponseInterface */
    private static function controller(ContainerInterface $container, string $class, string $method): Closure
    {
        return static function (ServerRequestInterface $request, ResponseInterface $response, array $arguments) use ($container, $class, $method): ResponseInterface {
            return $container->get($class)->{$method}($request, $response, $arguments);
        };
    }
}
