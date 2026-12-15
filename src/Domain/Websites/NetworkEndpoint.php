<?php

declare(strict_types=1);

namespace App\Domain\Websites;

use InvalidArgumentException;

final readonly class NetworkEndpoint
{
    private const PROTOCOLS = [
        'tcp'=>'tcp','tls'=>'tls','smtp+starttls'=>'smtp_starttls',
        'imap+starttls'=>'imap_starttls','pop3+starttls'=>'pop3_starttls','xmpp+starttls'=>'xmpp_starttls',
    ];

    private function __construct(public string $scheme,public string $protocol,public string $host,public int $port)
    {
    }

    public static function fromUrl(string $url): ?self
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string)($parts['scheme']??''));
        if (!isset(self::PROTOCOLS[$scheme])) {
            return null;
        }
        $host = strtolower(trim((string)($parts['host']??''),'[]'));
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path']??'',['','/'],true)
            || !isset($parts['port']) || $parts['port']<1 || $parts['port']>65535
            || (filter_var($host,FILTER_VALIDATE_IP)===false && preg_match('/^[a-z0-9_][a-z0-9_.-]{0,252}$/Di',$host)!==1)) {
            throw new InvalidArgumentException('Network endpoint requires a host and explicit port, without a path, query or credentials.');
        }
        return new self($scheme,self::PROTOCOLS[$scheme],$host,$parts['port']);
    }

    public function url(): string
    {
        return $this->scheme.'://'.(str_contains($this->host,':')?'['.$this->host.']':$this->host).':'.$this->port;
    }
}
