<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support;

use FourStreet\Clock\Pause;

/**
 * Una pausa che non aspetta: registra soltanto quanto si sarebbe aspettato, in microsecondi, una volta dopo l'altra.
 */
final class RecordingPause implements Pause
{
    /** @var list<int> */
    public array $waits = [];

    public function wait(int $microseconds): void
    {
        $this->waits[] = $microseconds;
    }
}
