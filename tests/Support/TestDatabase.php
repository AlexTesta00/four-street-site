<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support;

use FourStreet\Clock\Clock;
use FourStreet\Database\Database;
use FourStreet\Database\DatabaseConfig;
use FourStreet\Database\Driver;
use FourStreet\Database\Migration\Migrator;

/**
 * Il database dei test, migrato e vuoto. Di solito SQLite in memoria, nuovo per ogni test.
 * Con FOURSTREET_TEST_DATABASE_DSN (più utente e password) è un database vero, per esempio il MariaDB
 * della CI: le stesse migrazioni, e le tabelle svuotate prima di ogni test.
 *
 *   FOURSTREET_TEST_DATABASE_DSN="mysql:host=127.0.0.1;port=3306;dbname=fourstreet_test" \
 *   FOURSTREET_TEST_DATABASE_USERNAME=fourstreet FOURSTREET_TEST_DATABASE_PASSWORD=… vendor/bin/phpunit --group database
 */
final class TestDatabase
{
    public const string DSN_VARIABLE = 'FOURSTREET_TEST_DATABASE_DSN';
    public const string USERNAME_VARIABLE = 'FOURSTREET_TEST_DATABASE_USERNAME';
    public const string PASSWORD_VARIABLE = 'FOURSTREET_TEST_DATABASE_PASSWORD';

    /** Le tabelle da svuotare, prima quelle che dipendono dalle altre. */
    private const array TABLES = ['schedule_day_slots', 'schedule_days', 'schedule_weekly_slots', 'booking_settings', 'bookings', 'rate_limits', 'account_tokens', 'sessions', 'users'];

    public static function create(?Clock $clock = null): Database
    {
        $dsn = self::variable(self::DSN_VARIABLE);
        $database = new Database($dsn === null
            ? DatabaseConfig::sqlite(':memory:')
            : new DatabaseConfig($dsn, self::variable(self::USERNAME_VARIABLE), self::variable(self::PASSWORD_VARIABLE)));

        (new Migrator($database, self::migrations(), $clock ?? FrozenClock::at('2026-11-25 08:00:00')))->migrate();
        if ($database->driver() === Driver::MySql) {
            self::empty($database);
        }

        return $database;
    }

    /** I test girano su un database vero indicato dalle variabili d'ambiente, non su SQLite in memoria. */
    public static function isExternal(): bool
    {
        return self::variable(self::DSN_VARIABLE) !== null;
    }

    /**
     * Le coordinate del database vero delle variabili d'ambiente (per i processi separati delle gare), oppure null.
     *
     * @return array{dsn: string, username: string|null, password: string|null}|null
     */
    public static function external(): ?array
    {
        $dsn = self::variable(self::DSN_VARIABLE);

        return $dsn === null ? null : ['dsn' => $dsn, 'username' => self::variable(self::USERNAME_VARIABLE), 'password' => self::variable(self::PASSWORD_VARIABLE)];
    }

    /** Svuota le tabelle, prima quelle che dipendono dalle altre: per un database che resta fra un test e l'altro. */
    public static function empty(Database $database): void
    {
        foreach (self::TABLES as $table) {
            $database->execute('DELETE FROM ' . $table);
        }
    }

    public static function migrations(): string
    {
        return SiteFixture::rootDirectory() . '/database/migrations';
    }

    private static function variable(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
