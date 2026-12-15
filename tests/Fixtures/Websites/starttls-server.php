<?php

declare(strict_types=1);

if ($argc !== 4) {
    exit(2);
}
$mode = $argv[3];
$context = stream_context_create(['ssl'=>[
    'local_cert'=>$argv[2],
    'verify_peer'=>false,
]]);
$server = stream_socket_server('tcp://127.0.0.1:'.(int)$argv[1],$errno,$error,STREAM_SERVER_BIND|STREAM_SERVER_LISTEN,$context);
if (!is_resource($server)) {
    exit(1);
}
$deadline = microtime(true)+25;
while (microtime(true)<$deadline) {
    $client = @stream_socket_accept($server,1);
    if (!is_resource($client)) {
        continue;
    }
    stream_set_timeout($client,2);
    $upgrade = false;
    switch ($mode) {
        case 'smtp_starttls':
        case 'smtp_no_starttls':
            @fwrite($client,"220 fixture ESMTP\r\n");
            if (str_starts_with((string)@fgets($client),'EHLO ')) {
                @fwrite($client,$mode==='smtp_no_starttls' ? "250 fixture\r\n" : "250-fixture\r\n250 STARTTLS\r\n");
                if ($mode==='smtp_starttls' && trim((string)@fgets($client))==='STARTTLS') {
                    @fwrite($client,"220 Go ahead\r\n");
                    $upgrade=true;
                }
            }
            break;
        case 'imap_starttls':
            @fwrite($client,"* OK Fixture\r\n");
            if (trim((string)@fgets($client))==='m001 STARTTLS') {
                @fwrite($client,"m001 OK Begin TLS\r\n");
                $upgrade=true;
            }
            break;
        case 'pop3_starttls':
            @fwrite($client,"+OK Fixture\r\n");
            if (trim((string)@fgets($client))==='STLS') {
                @fwrite($client,"+OK Begin TLS\r\n");
                $upgrade=true;
            }
            break;
        case 'xmpp_starttls':
            $opening = (string)@fread($client,4096);
            if (str_contains($opening,'<stream:stream')) {
                @fwrite($client,"<stream:stream xmlns='jabber:client' xmlns:stream='http://etherx.jabber.org/streams' version='1.0'>");
                @fwrite($client,"<stream:features><t:starttls xmlns:t='urn:ietf:params:xml:ns:xmpp-tls'><t:required/></t:starttls></stream:features>");
                if (str_contains((string)@fread($client,4096),'<starttls')) {
                    @fwrite($client,"<proceed xmlns='urn:ietf:params:xml:ns:xmpp-tls'/>");
                    $upgrade=true;
                }
            }
            break;
        case 'silent':
            usleep(1500000);
            break;
        case 'tcp':
            break;
    }
    if ($upgrade) {
        @stream_socket_enable_crypto($client,true,STREAM_CRYPTO_METHOD_TLS_SERVER);
    }
    fclose($client);
}
fclose($server);
