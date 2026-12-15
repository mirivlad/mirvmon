<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Websites\NetworkEndpoint;
use App\Domain\Websites\WebsiteCheckError;
use App\Domain\Websites\WebsiteCheckResult;
use DateTimeImmutable;

final class NetworkEndpointChecker
{
    public function check(NetworkEndpoint $target,int $websiteId,int $endpointId,int $timeout,bool $allowSelfSigned,bool $manual,?int $warning=null,?int $critical=null): WebsiteCheckResult
    {
        $now = new DateTimeImmutable();
        $start = hrtime(true);
        $error = null;
        $diagnostic = null;
        if ($target->protocol==='tcp') {
            try {
                $socket=(new NetworkProbeTransport())->connect($target->host,$target->port,'tcp',$timeout,stream_context_create());
                fclose($socket);
            } catch (NetworkProbeException $e) {
                $diagnostic=$e->getMessage();
                $error=$diagnostic==='timeout'?WebsiteCheckError::Timeout:WebsiteCheckError::Connect;
            }
        } else {
            $result=(new TlsCertificateInspector())->inspect(null,$endpointId,$target->host,$target->port,$allowSelfSigned,$now,$target->protocol,$timeout);
            if (!$result->valid) {
                $diagnostic=$result->errorKind;
                $error=match($diagnostic) {
                    'timeout'=>WebsiteCheckError::Timeout,'connection_failed'=>WebsiteCheckError::Connect,
                    default=>WebsiteCheckError::Tls,
                };
            }
        }
        $ms=(hrtime(true)-$start)/1000000;
        $available=$error===null;
        $slow=$available && (($warning!==null && $ms >= $warning) || ($critical!==null && $ms >= $critical));
        $assertions=$available && ($warning!==null || $critical!==null) ? [[
            'kind'=>'response_time','passed'=>!$slow,'safe_message'=>$slow?'Response time threshold exceeded.':'Response time is within threshold.',
        ]] : [];
        $bytes=random_bytes(16);
        $bytes[6]=chr((ord($bytes[6])&15)|64);
        $bytes[8]=chr((ord($bytes[8])&63)|128);
        $uuid=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));
        return new WebsiteCheckResult($websiteId,$endpointId,$uuid,$now,$available,$available&&!$slow,null,$target->url(),$target->url(),[],
            ['dns_ms'=>null,'tcp_ms'=>$target->protocol==='tcp'?$ms:null,'tls_ms'=>null,'ttfb_ms'=>null,'total_ms'=>$ms],
            $error??($slow?WebsiteCheckError::SlowResponse:null),$assertions,$manual,safeMessage:$diagnostic);
    }
}
