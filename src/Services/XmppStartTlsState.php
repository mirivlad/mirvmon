<?php

declare(strict_types=1);

namespace App\Services;

/** State of a bounded pre-authentication XMPP stream, using expanded XML names. */
final class XmppStartTlsState
{
    private int $depth = 0;
    private bool $features = false;
    private bool $featureEnd = false;
    private bool $offered = false;
    private bool $proceed = false;
    private bool $failed = false;
    private bool $requestSent = false;

    public function open(string $name): void
    {
        $this->depth++;
        if ($this->depth === 1 && $name !== 'http://etherx.jabber.org/streams|stream') {
            $this->failed = true;
        } elseif ($this->depth === 2 && $name === 'http://etherx.jabber.org/streams|features' && !$this->featureEnd) {
            $this->features = true;
        } elseif ($this->depth === 3 && $this->features && $name === 'urn:ietf:params:xml:ns:xmpp-tls|starttls') {
            $this->offered = true;
        } elseif ($this->depth === 2 && $name === 'urn:ietf:params:xml:ns:xmpp-tls|proceed') {
            $this->proceed = $this->requestSent;
            $this->failed = !$this->requestSent;
        } elseif ($this->depth === 2 && in_array($name,['urn:ietf:params:xml:ns:xmpp-tls|failure','http://etherx.jabber.org/streams|error'],true)) {
            $this->failed = true;
        }
    }

    public function close(string $name): void
    {
        if ($this->depth === 2 && $name === 'http://etherx.jabber.org/streams|features') {
            $this->features = false;
            $this->featureEnd = true;
        }
        if ($this->depth === 1) {
            $this->failed = true;
        }
        $this->depth--;
    }

    public function featuresComplete(): bool
    {
        return $this->featureEnd || $this->failed;
    }

    public function offered(): bool
    {
        return $this->offered && !$this->failed;
    }

    public function requestSent(): void
    {
        $this->requestSent = true;
    }

    public function finished(): bool
    {
        return $this->ready() || $this->failed;
    }

    public function ready(): bool
    {
        return $this->proceed && $this->depth === 1 && !$this->failed;
    }
}
