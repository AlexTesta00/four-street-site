<?php

declare(strict_types=1);

namespace FourStreet\Tests\Unit\Database;

use FourStreet\Database\ConflictRetry;
use FourStreet\Database\LostRace;
use FourStreet\Tests\Support\RecordingPause;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Le transazioni che perdono una gara si rifanno da capo, dopo un'attesa che raddoppia, fino a dieci volte; gli altri
 * errori escono subito. Nessuna attesa vera: la pausa si registra soltanto, e il caso è fisso.
 */
#[CoversClass(ConflictRetry::class)]
final class ConflictRetryTest extends TestCase
{
    private RecordingPause $pause;

    protected function setUp(): void
    {
        $this->pause = new RecordingPause();
    }

    public function testATransactionThatWinsRunsOnceWithoutWaiting(): void
    {
        $outcome = new stdClass();
        $calls = 0;

        $result = (new ConflictRetry($this->pause))->run(static function () use ($outcome, &$calls): stdClass {
            ++$calls;

            return $outcome;
        });

        self::assertSame($outcome, $result, 'Il suo esito, così com\'è.');
        self::assertSame(1, $calls);
        self::assertSame([], $this->pause->waits);
    }

    public function testDeadlocksChangedRowsAndLostRacesAreDoneAgainAfterAWaitThatDoubles(): void
    {
        $failures = [self::deadlock(), self::changedSinceRead(), self::lostRace(), self::deadlock()];
        $outcome = new stdClass();
        $calls = 0;

        $result = $this->retry(self::lowest())->run(static function () use (&$failures, $outcome, &$calls): stdClass {
            ++$calls;
            $failure = array_shift($failures);
            if ($failure !== null) {
                throw $failure;
            }

            return $outcome;
        });

        self::assertSame($outcome, $result);
        self::assertSame(5, $calls, 'Quattro gare perse, poi quella buona.');
        // Con il caso al minimo, metà di ogni tetto: 4, 8, 16, 32 ms.
        self::assertSame([2_000, 4_000, 8_000, 16_000], $this->pause->waits);
    }

    public function testEachWaitIsBetweenHalfAndAllOfItsCeilingWhichStopsAt128Milliseconds(): void
    {
        $failures = array_map(static fn(): PDOException => self::deadlock(), range(1, ConflictRetry::ATTEMPTS - 1));

        $this->retry(new Randomizer(new Xoshiro256StarStar(20261209)))->run(static function () use (&$failures): bool {
            $failure = array_shift($failures);
            if ($failure !== null) {
                throw $failure;
            }

            return true;
        });

        $ceilings = [4_000, 8_000, 16_000, 32_000, 64_000, 128_000, 128_000, 128_000, 128_000];
        self::assertCount(count($ceilings), $this->pause->waits);
        foreach ($this->pause->waits as $index => $wait) {
            self::assertGreaterThanOrEqual(intdiv($ceilings[$index], 2), $wait, sprintf('Attesa %d.', $index + 1));
            self::assertLessThanOrEqual($ceilings[$index], $wait, sprintf('Attesa %d.', $index + 1));
        }
        self::assertNotSame(array_map(static fn(int $ceiling): int => intdiv($ceiling, 2), $ceilings), $this->pause->waits, 'Una parte di ogni attesa è a caso: le transazioni si sfasano.');
    }

    public function testAfterTenLostRacesTheLastErrorComesOutAsItIs(): void
    {
        $deadlock = self::deadlock();
        $calls = 0;
        $caught = null;

        try {
            $this->retry(self::lowest())->run(static function () use ($deadlock, &$calls): never {
                ++$calls;

                throw $deadlock;
            });
        } catch (PDOException $error) {
            $caught = $error;
        }

        self::assertSame($deadlock, $caught, 'Dieci stalli di fila: la transazione non riesce, e lo dice lo stallo stesso.');
        self::assertSame(10, $calls);
        self::assertSame([2_000, 4_000, 8_000, 16_000, 32_000, 64_000, 64_000, 64_000, 64_000], $this->pause->waits);
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function otherErrors(): iterable
    {
        $duplicate = new PDOException('Duplicato.');
        $duplicate->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $diskFull = new PDOException('Disco pieno.');
        $diskFull->errorInfo = ['HY000', 1021, 'Disk full'];

        yield 'un vincolo violato' => [$duplicate];
        yield 'un altro errore del database' => [$diskFull];
        yield 'un errore del database senza codici' => [new PDOException('Connessione persa.')];
        yield 'un errore che non è del database' => [new RuntimeException('Altro.')];
    }

    #[DataProvider('otherErrors')]
    public function testOtherErrorsComeOutAtTheFirstAttempt(Throwable $failure): void
    {
        $calls = 0;
        $caught = null;

        try {
            (new ConflictRetry($this->pause))->run(static function () use ($failure, &$calls): never {
                ++$calls;

                throw $failure;
            });
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertSame($failure, $caught);
        self::assertSame(1, $calls);
        self::assertSame([], $this->pause->waits);
    }

    private function retry(Randomizer $random): ConflictRetry
    {
        return new ConflictRetry($this->pause, $random);
    }

    /** Il caso sempre al minimo: ogni attesa è metà del suo tetto. */
    private static function lowest(): Randomizer
    {
        return new Randomizer(new class implements Engine {
            public function generate(): string
            {
                return "\0\0\0\0\0\0\0\0";
            }
        });
    }

    private static function deadlock(): PDOException
    {
        $error = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        $error->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        return $error;
    }

    private static function changedSinceRead(): PDOException
    {
        $error = new PDOException('SQLSTATE[HY000]: General error: 1020 Record has changed since last read');
        $error->errorInfo = ['HY000', 1020, 'Record has changed since last read in table \'bookings\''];

        return $error;
    }

    private static function lostRace(): LostRace
    {
        return new class ('Gara persa.') extends RuntimeException implements LostRace {};
    }
}
