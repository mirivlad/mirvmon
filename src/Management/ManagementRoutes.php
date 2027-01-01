<?php

declare(strict_types=1);

namespace App\Management;

final class ManagementRoutes
{
    /** @return list<array{string,string,string}> */
    public static function inventory(): array
    {
        return [
            ['GET', '/servers/{id:[0-9]+}/metric-types', 'list_metric_types'],
            ['GET', '/servers/{id:[0-9]+}/metrics', 'get_metrics'],
            ['GET', '/servers/{id:[0-9]+}/latest-metrics', 'get_latest_metrics'],
            ['GET', '/servers/{id:[0-9]+}/services', 'get_services'],
            ['GET', '/servers/{id:[0-9]+}/processes', 'get_processes'],
            ['GET', '/servers/{id:[0-9]+}/storage-health', 'get_storage_health'],
            ['GET', '/servers/{id:[0-9]+}/storage-health/history', 'get_storage_health_history'],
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
        ];
    }
}
