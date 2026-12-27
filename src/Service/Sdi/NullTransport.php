<?php

namespace App\Service\Sdi;

/** Nessun intermediario configurato: il file XML si scarica e si carica a mano sul portale "Fatture e corrispettivi". */
class NullTransport implements SdiTransportInterface
{
    public function name(): string
    {
        return 'nessuno';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function transmitterTaxCode(): ?string
    {
        return null;
    }

    public function send(string $fileName, string $xml): string
    {
        throw new SdiException('L\'invio automatico a SDI non è ancora configurato.');
    }

    public function status(string $sdiId): ?SdiUpdate
    {
        return null;
    }
}
