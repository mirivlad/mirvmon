<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Services\NetworkProbeException;
use App\Services\NetworkProbeTransport;
use App\Services\TlsCertificateInspector;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\WebsiteTlsFixture;

final class NetworkProbeTransportTest extends TestCase
{
    private WebsiteTlsFixture $fixtures;

    protected function setUp(): void
    {
        $this->fixtures = new WebsiteTlsFixture();
    }

    protected function tearDown(): void
    {
        $this->fixtures->stop();
    }

    /** @return iterable<string,array{string}> */
    public static function protocols(): iterable
    {
        foreach (['smtp_starttls','imap_starttls','pop3_starttls','xmpp_starttls'] as $protocol) {
            yield $protocol => [$protocol];
        }
    }

    #[DataProvider('protocols')]
    public function testStartTlsNegotiationAndCertificateInspection(string $protocol): void
    {
        $port = $this->fixtures->start($this->certificate(),$protocol);
        $result = (new TlsCertificateInspector())->inspect(1,10,'localhost',$port,true,new DateTimeImmutable('2026-08-28T00:00:00Z'),$protocol,5);
        self::assertTrue($result->valid,$protocol.': '.($result->errorKind??'unknown'));
        self::assertNotNull($result->notAfter);
        self::assertSame(64,strlen((string)$result->fingerprintSha256));
    }

    public function testPlainTcpDoesNotRequireApplicationProtocol(): void
    {
        $port = $this->fixtures->start($this->certificate(),'tcp');
        $socket = (new NetworkProbeTransport())->connect('127.0.0.1',$port,'tcp',2,stream_context_create());
        self::assertIsResource($socket);
        fclose($socket);
    }

    public function testMissingSmtpStartTlsIsReported(): void
    {
        $port = $this->fixtures->start($this->certificate(),'smtp_no_starttls');
        $result = (new TlsCertificateInspector())->inspect(1,10,'localhost',$port,true,new DateTimeImmutable(),'smtp_starttls',3);
        self::assertFalse($result->valid);
        self::assertSame('starttls_not_offered',$result->errorKind);
    }

    public function testSilentPeerHasBoundedNegotiationTime(): void
    {
        $port = $this->fixtures->start($this->certificate(),'silent');
        $start = microtime(true);
        $result = (new TlsCertificateInspector())->inspect(1,10,'localhost',$port,true,new DateTimeImmutable(),'smtp_starttls',1);
        self::assertFalse($result->valid);
        self::assertSame('timeout',$result->errorKind);
        self::assertLessThan(2.5,microtime(true)-$start);
    }

    public function testInvalidTargetIsRejectedWithoutConnecting(): void
    {
        $this->expectException(NetworkProbeException::class);
        $this->expectExceptionMessage('invalid_target');
        (new NetworkProbeTransport())->connect('http://localhost',443,'tcp',2,stream_context_create());
    }

    private function certificate(): string
    {
        return dirname(__DIR__,2).'/Fixtures/Websites/certs/valid-self-signed.pem';
    }
}
