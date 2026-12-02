<?php

declare(strict_types=1);

namespace FourStreet\Clock;

/**
 * La pausa vera: il processo si ferma per quel tempo.
 */
final readonly class SystemPause implements Pause
{
    public function wait(int $microseconds): void
    {
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    }
}
