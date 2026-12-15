<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\WebsiteRepository;
use App\Repositories\WebsiteCheckQueueRepository;
use App\Services\WebsiteEndpointValidator;
use DateTimeImmutable;
use PDO;

final class WebsiteOperations
{
    public function __construct(private readonly PDO $pdo,private readonly WebsiteRepository $websites,
        private readonly WebsiteEndpointValidator $validator,private readonly WebsiteCheckQueueRepository $queue)
    {
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function mutate(ManagementPrincipal $principal,string $operation,array $input): array
    {
        $id = (int)($input['id'] ?? 0);
        unset($input['id'],$input['confirmed']);
        if ($operation === 'create_website') {
            if ($principal->websiteIds !== null) {
                throw new OperationException(403,'Creating websites requires unrestricted website access.');
            }
            $site = array_intersect_key($input,array_flip(['name','description','group_id','registration_domain','domain_check_enabled','tls_warning_days','tls_critical_days','domain_warning_days','domain_critical_days','default_interval_seconds']));
            $ep = array_diff_key($input,$site);
            $this->validateGroup($principal,$site,null);
            $id = $this->websites->create($site,[$this->validator->validate(['name'=>'Primary','status_check_enabled'=>true,'is_primary'=>true,...$ep])]);
            return ['id'=>$id];
        }
        $lock = $this->pdo->prepare('SELECT id FROM websites WHERE id=:id FOR UPDATE');
        $lock->execute(['id'=>$id]);
        if ($lock->fetchColumn() === false) {
            throw new OperationException(404,'Resource not found.');
        }
        $site = $this->websites->detail($id);
        if ($site === null) {
            throw new OperationException(404,'Resource not found.');
        }
        switch ($operation) {
            case 'update_website_probe_config':
                $this->checkProbeAccess($principal,$site);
                $agents = $input['agent_ids'] ?? $site['probe_agent_ids'];
                foreach ($agents as $agentId) {
                    if (!$principal->allowsServer($agentId)) {
                        throw new OperationException(403,'Probe is outside token access.');
                    }
                }
                $this->websites->updateProbeConfig($id,['agent_ids'=>$agents,'quorum'=>$input['quorum'] ?? $site['probe_quorum']]);
                return (new WebsiteReadService($this->pdo))->read($principal,'get_website_probe_config',['id'=>$id]);
            case 'update_website':
                if ($input === []) {
                    throw new OperationException(400,'No changes supplied.');
                }
                $this->validateGroup($principal,$input,$site['group_id']);
                $this->websites->updateSettings($id,$input);
                return ['id'=>$id,'updated'=>true];
            case 'delete_website':
                $this->checkProbeAccess($principal,$site);
                $this->websites->delete($id);
                return ['id'=>$id,'deleted'=>true];
            case 'pause_website':
                $this->checkProbeAccess($principal,$site);
                $this->websites->pause($id,new DateTimeImmutable());
                return ['id'=>$id,'is_active'=>false];
            case 'resume_website':
                $this->checkProbeAccess($principal,$site);
                $this->websites->resume($id,new DateTimeImmutable());
                return ['id'=>$id,'is_active'=>true];
            case 'run_website_check':
                $this->checkProbeAccess($principal,$site);
                return ['id'=>$id,'queued'=>$this->queue->enqueueManual($id,new DateTimeImmutable())];
            case 'create_endpoint':
                $this->checkProbeAccess($principal,$site);
                $endpointId = $this->websites->addEndpoint($id,$this->validator->validate(['status_check_enabled'=>true,...$input]));
                return ['id'=>$id,'endpoint_id'=>$endpointId];
            case 'update_endpoint':
            case 'delete_endpoint':
                $this->checkProbeAccess($principal,$site);
                $endpointId = (int)$input['endpoint_id'];
                unset($input['endpoint_id']);
                $current = null;
                foreach ($site['endpoints'] as $candidate) {
                    if ($candidate['id'] === $endpointId) {
                        $current = $candidate;
                        break;
                    }
                }
                if ($current === null) {
                    throw new OperationException(404,'Endpoint not found.');
                }
                if ($operation === 'delete_endpoint') {
                    $this->websites->removeEndpoint($id,$endpointId);
                    return ['id'=>$id,'endpoint_id'=>$endpointId,'deleted'=>true];
                }
                if ($input === []) {
                    throw new OperationException(400,'No changes supplied.');
                }
                $clear = $input['clear_credentials'] ?? false;
                unset($input['clear_credentials']);
                $current['content_checks'] = array_map(static fn(array $check):array=>['kind'=>$check['kind'],'selector'=>$check['selector'],'needle'=>$check['expected_text']],$current['content_checks']);
                if ($clear && array_intersect_key($input,array_flip(['auth_type','auth_username','auth_secret','headers','credential_redirect_hosts'])) !== []) {
                    throw new OperationException(400,'Use either clear_credentials or explicit authentication/header settings.');
                }
                if ($clear) {
                    $current['auth_type']='none';
                    $current['clear_headers']=true;
                    $current['credential_redirect_hosts']=[];
                }
                // Omitted secrets stay encrypted in storage. Never load or return their plaintext.
                $this->websites->changeEndpoint($id,$this->validator->validate(array_replace($current,$input)));
                return ['id'=>$id,'endpoint_id'=>$endpointId,'updated'=>true];
            default:
                throw new OperationException(404,'Operation not found.');
        }
    }

    /** @param array<string,mixed> $input */
    private function validateGroup(ManagementPrincipal $principal,array $input,mixed $old): void
    {
        if (!array_key_exists('group_id',$input) || $input['group_id'] === $old) {
            return;
        }
        if ($principal->websiteIds !== null || $principal->serverIds !== null) {
            throw new OperationException(403,'Moving groups requires unrestricted access.');
        }
        if ($input['group_id'] !== null) {
            $stmt=$this->pdo->prepare('SELECT id FROM monitoring_groups WHERE id=:id');
            $stmt->execute(['id'=>$input['group_id']]);
            if ($stmt->fetchColumn() === false) {
                throw new OperationException(404,'Group not found.');
            }
        }
    }

    /** @param array<string,mixed> $site */
    private function checkProbeAccess(ManagementPrincipal $principal,array $site): void
    {
        foreach ($site['probe_agent_ids'] as $id) {
            if (!$principal->allowsServer((int)$id)) {
                throw new OperationException(403,'Website is assigned to a probe outside token access.');
            }
        }
    }
}
