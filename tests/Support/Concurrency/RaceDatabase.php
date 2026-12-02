<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use DateTimeImmutable;
use FourStreet\Account\EmailAddress;
use FourStreet\Account\FullName;
use FourStreet\Account\NewUser;
use FourStreet\Account\PdoUserRepository;
use FourStreet\Account\Role;
use FourStreet\Account\User;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\BookingStatus;
use FourStreet\Booking\CreatedBy;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\PdoBookingRepository;
use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Booking\SlotTime;
use FourStreet\Config\SiteConfig;
use FourStreet\Database\Database;
use FourStreet\Database\DatabaseConfig;
use FourStreet\Database\Driver;
use FourStreet\Database\Migration\Migrator;
use FourStreet\Tests\Support\BookingInvariants;
use FourStreet\Tests\Support\FrozenClock;
use FourStreet\Tests\Support\SiteFixture;
use FourStreet\Tests\Support\TemporaryDirectory;
use FourStreet\Tests\Support\TestDatabase;
use LogicException;
use RuntimeException;

/**
 * Il database che i processi delle gare colpiscono insieme: il MariaDB (o MySQL) delle variabili
 * FOURSTREET_TEST_DATABASE_*, come in produzione, se ci sono; altrimenti un file SQLite nuovo (in memoria ogni processo
 * avrebbe il suo). Le stesse migrazioni dell'applicazione. Fra una gara e l'altra si svuota (reset()) tenendo gli utenti.
 */
final class RaceDatabase
{
    /** Le tabelle di una gara, svuotate fra una gara e l'altra (gli utenti restano). */
    private const array RACE_TABLES = ['schedule_day_slots', 'schedule_days', 'schedule_weekly_slots', 'booking_settings', 'bookings', 'rate_limits'];

    private ?Database $database;

    private int $users = 0;

    /**
     * @param array{dsn: string, username: string|null, password: string|null} $connection
     * @param array<string, mixed> $booking la sezione "booking" di config/site.php cambiata, per i processi
     */
    private function __construct(
        Database $database,
        private readonly array $connection,
        private readonly ?TemporaryDirectory $directory,
        private readonly array $booking,
        public readonly SiteConfig $site,
    ) {
        $this->database = $database;
    }

    /**
     * @param array<string, mixed> $booking la sezione "booking" di config/site.php da cambiare, uguale per tutti i processi
     */
    public static function create(array $booking = []): self
    {
        $site = SiteFixture::config(['booking' => SiteFixture::booking($booking)]);
        $external = TestDatabase::external();
        if ($external !== null) {
            return new self(TestDatabase::create(), $external, null, $booking, $site);
        }

        $directory = new TemporaryDirectory('4street-gara');
        $file = $directory->path . '/gara.sqlite';
        $database = new Database(DatabaseConfig::sqlite($file));
        (new Migrator($database, TestDatabase::migrations(), FrozenClock::at('2026-11-25 08:00:00')))->migrate();

        return new self($database, ['dsn' => 'sqlite:' . $file, 'username' => null, 'password' => null], $directory, $booking, $site);
    }

    public function database(): Database
    {
        return $this->database ?? throw new LogicException('Il database della gara è già chiuso.');
    }

    public function driver(): Driver
    {
        return $this->database()->driver();
    }

    /**
     * Un lavoro per un processo delle gare su questo database, all'istante dato (ora di San Marino).
     *
     * @param array<string, mixed> $values l'operazione e i suoi argomenti
     */
    public function job(string $now, array $values): Payload
    {
        return Payload::of([
            ...$this->connection,
            'now' => (new DateTimeImmutable($now, $this->site->timezone))->format(DATE_ATOM),
            'config' => $this->booking,
            ...$values,
        ]);
    }

    /** Svuota prenotazioni, orario, regole e contatori dei tentativi: una gara nuova, con gli stessi utenti. */
    public function reset(): void
    {
        foreach (self::RACE_TABLES as $table) {
            $this->database()->execute('DELETE FROM ' . $table);
        }
    }

    /** Un cliente con l'email confermata. */
    public function customer(?string $email = null, string $name = 'Cliente Prova'): User
    {
        $users = new PdoUserRepository($this->database());
        $email ??= sprintf('cliente-%d@example.test', ++$this->users);
        $now = new DateTimeImmutable('2026-11-25 07:00:00', $this->site->timezone);
        $user = $users->create(new NewUser(
            FullName::tryFrom($name) ?? throw new LogicException('Nome non valido.'),
            EmailAddress::tryFrom($email) ?? throw new LogicException('Email non valida.'),
            'hash',
            $now,
            str_repeat('0', 64),
        ));
        $users->markEmailVerified($user, $now);

        return $users->findById($user->id) ?? throw new LogicException('Cliente appena scritto non trovato.');
    }

    /** Il titolare. */
    public function admin(string $email = 'titolare@example.test'): User
    {
        $admin = $this->customer($email, 'Titolare Prova');
        $users = new PdoUserRepository($this->database());
        $users->updateRole($admin->id, Role::Admin, new DateTimeImmutable('2026-11-25 07:00:00', $this->site->timezone));

        return $users->findById($admin->id) ?? throw new LogicException('Titolare appena scritto non trovato.');
    }

    /** Una prenotazione scritta direttamente, come se il cliente l'avesse fatta prima della gara. */
    public function book(User $customer, string $date, string $time, string $now): int
    {
        $slot = $this->calendar()->slot(LocalDate::tryFrom($date) ?? throw new LogicException($date), SlotTime::tryFrom($time) ?? throw new LogicException($time))
            ?? throw new LogicException(sprintf('Nessuna fascia il %s alle %s.', $date, $time));
        $result = (new PdoBookingRepository($this->database()))->place($customer->id, $slot, $this->site->booking->capacity, null, new DateTimeImmutable($now, $this->site->timezone), CreatedBy::Customer);
        if ($result->status !== BookingStatus::Booked) {
            throw new RuntimeException(sprintf('Prenotazione di preparazione non riuscita: %s.', $result->status->name));
        }

        return $result->booking()->id;
    }

    /** Il calendario come lo vede il sito adesso: l'orario e le regole del database, letti da capo. */
    public function calendar(): BookingCalendar
    {
        return BookingCalendar::from(new PdoSchedule($this->database(), $this->site->booking), $this->site);
    }

    /**
     * Le regole violate adesso (BookingInvariants).
     *
     * @return list<string>
     */
    public function violations(string $now): array
    {
        return (new BookingInvariants($this->database(), $this->site))->violations(new DateTimeImmutable($now, $this->site->timezone));
    }

    /** Un numero dal database: "SELECT COUNT(*) AS total …". */
    public function count(string $sql): int
    {
        return $this->database()->fetchOne($sql)?->int('total') ?? 0;
    }

    /** Chiude la connessione e cancella il file SQLite (su MariaDB il database resta, svuotato dal prossimo test). */
    public function close(): void
    {
        $this->database = null;
        gc_collect_cycles();
        $this->directory?->remove();
    }
}
