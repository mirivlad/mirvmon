<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\NotificationOutboxRepository;
use DateTimeImmutable;
use PDO;
use Throwable;

final class ManualIncidentResolution
{
    public function __construct(private readonly PDO $pdo, private readonly NotificationOutboxRepository $outbox)
    {
    }

    public function resolve(int $id, ?int $userId, ?string $username): bool
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) {
            $this->pdo->beginTransaction();
        }
        try {
            $statement = $this->pdo->prepare(
                'UPDATE alerts SET resolved=TRUE,resolved_at=CURRENT_TIMESTAMP,
                    resolved_by_user_id=:user_id,resolved_by_username=:username
                 WHERE id=:id AND resolved=FALSE'
            );
            $username = $username === null ? null : mb_substr($username,0,80);
            $statement->execute(['id'=>$id,'user_id'=>$userId,'username'=>$username]);
            $changed = $statement->rowCount() === 1;
            if ($changed) {
                $this->announceServerResolution($id,$username);
            }
            if ($owns) {
                $this->pdo->commit();
            }
            return $changed;
        } catch (Throwable $e) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function announceServerResolution(int $id,?string $username): void
    {
        // Preserve the existing UI semantics: server alert resolution notifies
        // through its configured channels. Website state is not rewritten.
        $stmt = $this->pdo->prepare('SELECT a.server_id,a.severity,a.value,a.resolved_at,s.name AS server_name,
            COALESCE(m.name,a.subject,a.kind) AS subject FROM alerts a
            JOIN servers s ON s.id=a.server_id LEFT JOIN metric_names m ON m.id=a.metric_id WHERE a.id=:id');
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        $this->outbox->enqueueConfigured((int)$row['server_id'],$id,'alert_resolved',[
            'type'=>'alert','event'=>'resolved_manually','server_id'=>(int)$row['server_id'],
            'server_name'=>(string)$row['server_name'],'subject'=>(string)$row['subject'],
            'value'=>$row['value'],'severity'=>(string)$row['severity'],
            'event_time'=>(new DateTimeImmutable((string)$row['resolved_at']))->format(DATE_ATOM),
            'resolved_by'=>$username,
        ],'alert:'.$id.':resolved_manually');
    }
}
