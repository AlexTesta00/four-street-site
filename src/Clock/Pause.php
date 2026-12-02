<?php

declare(strict_types=1);

namespace FourStreet\Clock;

/**
 * Una pausa breve dentro una richiesta, per esempio prima di rifare una transazione che ha perso una gara
 * (Database\ConflictRetry). In produzione si aspetta davvero; nei test la si registra soltanto.
 */
interface Pause
{
    /** Aspetta tanti microsecondi (zero o meno: nessuna attesa). */
    public function wait(int $microseconds): void;
}
