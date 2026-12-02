<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Simulation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le sequenze casuali di richieste (BookingSimulation), una per seme. La suite normale ne prova poche
 * (RandomSequencesTest), la suite "stress" tante (RandomSequencesStressTest).
 *
 * Per rifare una sequenza che è fallita: FOURSTREET_SEED=<seme> (solo quella), e FOURSTREET_STEPS=<passi> per cambiare
 * quanti passi fa ogni sequenza (lo stesso seme fa sempre gli stessi primi passi).
 */
abstract class RandomSequences extends TestCase
{
    public const string SEED_VARIABLE = 'FOURSTREET_SEED';
    public const string STEPS_VARIABLE = 'FOURSTREET_STEPS';

    /**
     * I semi da provare, quando FOURSTREET_SEED non ne chiede uno solo.
     *
     * @return list<int>
     */
    abstract protected static function seedList(): array;

    /** Quanti passi fa ogni sequenza, quando FOURSTREET_STEPS non lo dice. */
    abstract protected static function defaultSteps(): int;

    /**
     * @return iterable<string, array{int}>
     */
    public static function seeds(): iterable
    {
        $only = self::number(self::SEED_VARIABLE);
        foreach ($only === null ? static::seedList() : [$only] as $seed) {
            yield 'seme ' . $seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testARandomSequenceOfRequestsKeepsEveryRule(int $seed): void
    {
        (new BookingSimulation($seed, self::number(self::STEPS_VARIABLE) ?? static::defaultSteps()))->run();
    }

    /** Un numero intero da una variabile d'ambiente, oppure null se non c'è. */
    protected static function number(string $variable): ?int
    {
        $value = getenv($variable);

        return is_string($value) && preg_match('/\A\d{1,18}\z/', $value) === 1 ? (int) $value : null;
    }
}
