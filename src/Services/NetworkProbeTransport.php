<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;

final class NetworkProbeTransport
{
    public const PROTOCOLS = ['tcp','tls','smtp_starttls','imap_starttls','pop3_starttls','xmpp_starttls'];

    private const MAX_REPLY_BYTES = 32768;

    /** @param resource $context
     * @return resource */
    public function connect(string $host,int $port,string $protocol,int $timeout, $context)
    {
        $host = str_starts_with($host,'[') && str_ends_with($host,']') ? substr($host,1,-1) : $host;
        if ($port < 1 || $port > 65535 || $timeout < 1 || $timeout > 60 || !in_array($protocol,self::PROTOCOLS,true)
            || (filter_var($host,FILTER_VALIDATE_IP)===false && preg_match('/^[a-z0-9_][a-z0-9_.-]{0,252}$/Di',$host)!==1)) {
            throw new NetworkProbeException('invalid_target');
        }
        $deadline = $this->now()+$timeout;
        $address = str_contains($host,':') ? '['.$host.']' : $host;
        $socket = @stream_socket_client('tcp://'.$address.':'.$port,$errno,$error,$timeout,STREAM_CLIENT_CONNECT,$context);
        if (!is_resource($socket)) {
            throw new NetworkProbeException('connection_failed');
        }
        try {
            $this->remaining($deadline);
            stream_set_blocking($socket,false);
            if ($protocol==='tcp') {
                return $socket;
            }
            if ($protocol!=='tls') {
                $this->negotiate($socket,$protocol,$host,$deadline);
            }
            do {
                $this->remaining($deadline);
                $upgraded = @stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if ($upgraded===true) {
                    return $socket;
                }
                if ($upgraded===false) {
                    throw new NetworkProbeException('handshake_failed');
                }
                // PHP's nonblocking TLS API does not expose WANT_READ/WANT_WRITE.
                // Yield briefly rather than spinning on an always-writable socket.
                usleep(1000);
            } while (true);
        } catch (Throwable $e) {
            fclose($socket);
            throw $e;
        }
    }

    /** @param resource $socket */
    private function negotiate($socket,string $protocol,string $host,float $deadline): void
    {
        $remainingBytes = self::MAX_REPLY_BYTES;
        if ($protocol==='smtp_starttls') {
            $this->smtpReply($socket,220,$deadline,$remainingBytes);
            $this->write($socket,"EHLO mirvmon.invalid\r\n",$deadline);
            $features = $this->smtpReply($socket,250,$deadline,$remainingBytes);
            if (!preg_match('/^250[- ]STARTTLS(?:[ \t\r\n]|$)/mi',$features)) {
                throw new NetworkProbeException('starttls_not_offered');
            }
            $this->write($socket,"STARTTLS\r\n",$deadline);
            $this->smtpReply($socket,220,$deadline,$remainingBytes);
        } elseif ($protocol==='imap_starttls') {
            if (!preg_match('/^\* OK(?:[ \t\r\n]|$)/i',$this->line($socket,$deadline,$remainingBytes))) {
                throw new NetworkProbeException('protocol_error');
            }
            $this->write($socket,"m001 STARTTLS\r\n",$deadline);
            do {
                $line = $this->line($socket,$deadline,$remainingBytes);
                if (preg_match('/^\* BYE(?:[ \t\r\n]|$)/i',$line)) {
                    throw new NetworkProbeException('starttls_rejected');
                }
            } while (str_starts_with($line,'* '));
            if (!preg_match('/^m001 OK(?:[ \t\r\n]|$)/i',$line)) {
                throw new NetworkProbeException('starttls_rejected');
            }
        } elseif ($protocol==='pop3_starttls') {
            if (!preg_match('/^\+OK(?:[ \t\r\n]|$)/i',$this->line($socket,$deadline,$remainingBytes))) {
                throw new NetworkProbeException('protocol_error');
            }
            $this->write($socket,"STLS\r\n",$deadline);
            if (!preg_match('/^\+OK(?:[ \t\r\n]|$)/i',$this->line($socket,$deadline,$remainingBytes))) {
                throw new NetworkProbeException('starttls_rejected');
            }
        } elseif ($protocol==='xmpp_starttls') {
            $this->xmpp($socket,$host,$deadline,$remainingBytes);
        }
    }

    /** @param resource $socket */
    private function smtpReply($socket,int $expected,float $deadline,int &$budget): string
    {
        $reply = '';
        do {
            $line = $this->line($socket,$deadline,$budget);
            if (!preg_match('/^(\d{3})([- ])/',$line,$matches) || (int)$matches[1]!==$expected) {
                throw new NetworkProbeException('protocol_error');
            }
            $reply .= $line;
        } while ($matches[2]==='-');
        return $reply;
    }

    /** @param resource $socket */
    private function xmpp($socket,string $host,float $deadline,int &$budget): void
    {
        $this->write($socket,"<stream:stream to='".htmlspecialchars($host,ENT_QUOTES|ENT_XML1,'UTF-8')
            ."' xmlns='jabber:client' xmlns:stream='http://etherx.jabber.org/streams' version='1.0'>",$deadline);
        $parser = xml_parser_create_ns('UTF-8','|');
        xml_parser_set_option($parser,XML_OPTION_CASE_FOLDING,false);
        $state = new XmppStartTlsState();
        xml_set_external_entity_ref_handler($parser,static fn():bool=>false);
        xml_set_element_handler($parser,
            static fn ($p,string $name) => $state->open($name),
            static fn ($p,string $name) => $state->close($name)
        );
        // Consume bounded XML fragments without expanding DTDs or external entities.
        $tail = '';
        $read = function () use ($socket,$parser,$deadline,&$budget,&$tail): void {
            $fragment = $this->read($socket,$deadline,$budget);
            if (stripos($tail.$fragment,'<!DOCTYPE')!==false || !xml_parse($parser,$fragment,false)) {
                throw new NetworkProbeException('protocol_error');
            }
            $tail=substr($tail.$fragment,-8);
        };
        while (!$state->featuresComplete()) {
            $read();
        }
        if (!$state->offered()) {
            throw new NetworkProbeException('starttls_not_offered');
        }
        $state->requestSent();
        $this->write($socket,"<starttls xmlns='urn:ietf:params:xml:ns:xmpp-tls'/>",$deadline);
        while (!$state->finished()) {
            $read();
        }
        if (!$state->ready()) {
            throw new NetworkProbeException('starttls_rejected');
        }
    }

    /** @param resource $socket */
    private function line($socket,float $deadline,int &$budget): string
    {
        $line='';
        while (strlen($line)<4096) {
            $this->wait($socket,$deadline,false);
            $part=fgets($socket,4097-strlen($line));
            if ($part===false || $part==='') {
                if (feof($socket)) {
                    throw new NetworkProbeException('protocol_error');
                }
                continue;
            }
            $budget-=strlen($part);
            if ($budget<0) {
                throw new NetworkProbeException('reply_too_large');
            }
            $line.=$part;
            if (str_ends_with($line,"\n")) {
                return $line;
            }
        }
        throw new NetworkProbeException('reply_too_large');
    }

    /** @param resource $socket */
    private function read($socket,float $deadline,int &$budget): string
    {
        do {
            $this->wait($socket,$deadline,false);
            $chunk=fread($socket,min(4096,max(1,$budget+1)));
            if ($chunk===false || ($chunk==='' && feof($socket))) {
                throw new NetworkProbeException('protocol_error');
            }
        } while ($chunk==='');
        $budget-=strlen($chunk);
        if ($budget<0) {
            throw new NetworkProbeException('reply_too_large');
        }
        return $chunk;
    }

    /** @param resource $socket */
    private function write($socket,string $data,float $deadline): void
    {
        while ($data!=='') {
            $this->wait($socket,$deadline,true);
            $written=fwrite($socket,$data);
            if ($written===false || ($written===0 && feof($socket))) {
                throw new NetworkProbeException('protocol_error');
            }
            $data=substr($data,$written);
        }
    }

    /** @param resource $socket */
    private function wait($socket,float $deadline,bool $writing): void
    {
        $remaining=$this->remaining($deadline);
        $read=$writing?[]:[$socket];
        $write=$writing?[$socket]:[];
        $except=[];
        $seconds=(int)$remaining;
        $micros=(int)(($remaining-$seconds)*1000000);
        $ready=stream_select($read,$write,$except,$seconds,$micros);
        if ($ready===false) {
            throw new NetworkProbeException('protocol_error');
        }
        if ($ready===0) {
            throw new NetworkProbeException('timeout');
        }
    }

    private function remaining(float $deadline): float
    {
        $remaining=$deadline-$this->now();
        if ($remaining<=0) {
            throw new NetworkProbeException('timeout');
        }
        return $remaining;
    }

    private function now(): float
    {
        return hrtime(true)/1000000000;
    }
}
