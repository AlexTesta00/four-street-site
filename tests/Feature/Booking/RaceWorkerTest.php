<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

use FourStreet\Tests\Support\Concurrency\WorkerProcess;
use FourStreet\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * I processi delle gare stessi (tests/Support/Concurrency). Il loro ingresso è un socket, e PHP aspetta una riga da un
 * socket al più default_socket_timeout secondi (60 di serie, qui uno): un processo fermo più a lungo fra due gare
 * aspetta ancora il prossimo lavoro, invece di uscire in silenzio e far fallire la gara dopo con "non riceve più".
 */
#[Group('processes')]
#[CoversNothing]
final class RaceWorkerTest extends TestCase
{
    public function testAWorkerIdleLongerThanTheSocketTimeoutStillTakesTheNextJob(): void
    {
        $logs = new TemporaryDirectory('4street-gare');
        $process = WorkerProcess::start(0, dirname(__DIR__, 2) . '/Support/Concurrency/worker.php', $logs->path . '/errori.txt', ['default_socket_timeout' => '1']);
        try {
            // Un lavoro scritto male: il processo risponde con il suo errore, e da lì aspetta il prossimo.
            $process->send('{}');
            self::assertStringStartsWith('{"ok":false,"phase":"prepare"', $process->receive());

            // Due secondi e mezzo senza lavori: più del doppio del tempo massimo di una lettura.
            self::assertNull($process->poll(2.5));

            $process->send('{}');
            self::assertStringStartsWith('{"ok":false,"phase":"prepare"', $process->receive());
        } finally {
            $process->stop();
            $logs->remove();
        }
    }
}
