<?php

namespace App\Service\Sdi;

/** Canale verso il Sistema di Interscambio: un intermediario accreditato che riceve il file XML e ne riporta gli esiti. */
interface SdiTransportInterface
{
    /** Nome mostrato all'utente. */
    public function name(): string;

    public function isConfigured(): bool;

    /**
     * Invia il file. Lancia SdiException se l'intermediario rifiuta la richiesta.
     *
     * @return string identificativo dell'invio, da usare per chiedere lo stato
     */
    public function send(string $fileName, string $xml): string;

    /** Stato attuale dell'invio; null se non ci sono novità. */
    public function status(string $sdiId): ?SdiUpdate;
}
