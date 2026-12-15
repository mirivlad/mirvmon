<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\ReliabilityReportRepository;
use App\Repositories\ServerRepository;
use App\Services\ServerPlatformService;
use App\Services\ServerStatusService;
use DateTimeImmutable;
use PDO;

final class InfrastructureReadService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,mixed> */
    public function overview(ManagementPrincipal $principal): array
    {
        $servers = new ServerReadService($this->pdo,new ServerRepository($this->pdo),new ServerStatusService(new ServerPlatformService()));
        $sites = new WebsiteReadService($this->pdo);
        $serverCounts = ['online'=>0,'warning'=>0,'critical'=>0,'offline'=>0,'disabled'=>0];
        $siteCounts = [];
        $after = 0;
        do {
            $rows = $servers->list($principal,$after,100);
            foreach ($rows as $row) {
                $status = $row['is_active'] ? $row['status'] : 'disabled';
                $serverCounts[$status]++;
                $after = (int)$row['id'];
            }
        } while (count($rows) === 100);
        $after = 0;
        do {
            $page = $sites->read($principal,'list_websites',['after'=>$after,'limit'=>100]);
            foreach ($page['items'] as $row) {
                $status = $row['is_active'] ? (string)$row['status'] : 'paused';
                $siteCounts[$status] = ($siteCounts[$status] ?? 0)+1;
                $after = (int)$row['id'];
            }
        } while (count($page['items']) === 100);

        $stmt = $this->pdo->prepare('SELECT severity,count(*) AS total FROM alerts WHERE resolved=FALSE
            AND (server_id IS NULL OR CAST(:all_servers AS boolean) OR server_id IN
                (SELECT CAST(value AS bigint) FROM jsonb_array_elements_text(CAST(:servers AS jsonb))))
            AND (website_id IS NULL OR CAST(:all_websites AS boolean) OR website_id IN
                (SELECT CAST(value AS bigint) FROM jsonb_array_elements_text(CAST(:websites AS jsonb))))
            GROUP BY severity');
        $stmt->execute(['all_servers'=>$principal->serverIds===null?'true':'false','all_websites'=>$principal->websiteIds===null?'true':'false',
            'servers'=>json_encode($principal->serverIds ?? [],JSON_THROW_ON_ERROR),'websites'=>json_encode($principal->websiteIds ?? [],JSON_THROW_ON_ERROR)]);
        $alerts = ['warning'=>0,'critical'=>0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $alerts[(string)$row['severity']] = (int)$row['total'];
        }
        return ['servers'=>['total'=>array_sum($serverCounts),'by_status'=>$serverCounts],
            'websites'=>['total'=>array_sum($siteCounts),'by_status'=>(object)$siteCounts],
            'active_alerts'=>$alerts,'generated_at'=>(new DateTimeImmutable())->format(DATE_ATOM)];
    }

    /** @return array<string,mixed> */
    public function reliability(ManagementPrincipal $principal,string $period,string $source,int $offset,int $limit): array
    {
        $to = new DateTimeImmutable();
        $from = $to->modify('-'.$period.' days');
        $report = (new ReliabilityReportRepository($this->pdo))->report($from,$to);
        $items = array_values(array_filter($report[$source === 'website'?'websites':'servers'],
            static fn(array $row):bool => $source === 'website' ? $principal->allowsWebsite((int)$row['id']) : $principal->allowsServer((int)$row['id'])));
        return ['from'=>$from->format(DATE_ATOM),'to'=>$to->format(DATE_ATOM),'source_type'=>$source,
            'items'=>array_slice($items,$offset,$limit),'next_offset'=>$offset+$limit<count($items)?$offset+$limit:null];
    }
}
