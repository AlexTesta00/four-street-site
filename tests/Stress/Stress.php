<?php

declare(strict_types=1);

namespace FourStreet\Tests\Stress;

/**
 * Quanto è pesante la suite "stress" (composer test:stress): FOURSTREET_STRESS_SCALE moltiplica i semi delle sequenze
 * casuali e i giri delle gare (1 se manca: qualche minuto in CI). Le altre variabili restano quelle di sempre:
 * FOURSTREET_SEED e FOURSTREET_STEPS per rifare una sequenza, FOURSTREET_TEST_DATABASE_* per girare su MariaDB.
 */
final class Stress
{
    public const string SCALE_VARIABLE = 'FOURSTREET_STRESS_SCALE';

    /** Il moltiplicatore, almeno 1. */
    public static function scale(): int
    {
        $value = getenv(self::SCALE_VARIABLE);

        return is_string($value) && preg_match('/\A[1-9]\d{0,3}\z/', $value) === 1 ? (int) $value : 1;
    }
}
