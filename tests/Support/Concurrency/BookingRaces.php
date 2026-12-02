<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use DateTimeImmutable;
use FourStreet\Account\User;
use FourStreet\Booking\CancelledBy;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\PdoBookingRepository;
use FourStreet\Booking\ScheduledSlot;
use FourStreet\Booking\SlotTime;
use PHPUnit\Framework\TestCase;

/**
 * Le gare fra richieste vere sulle prenotazioni, con processi PHP separati che colpiscono insieme lo stesso database
 * (RaceDatabase: un file SQLite, oppure il MariaDB delle variabili FOURSTREET_TEST_DATABASE_*). Ogni gara si ripete
 * rounds() volte, da capo; dopo ogni giro si contano le righe e valgono tutte le regole di BookingInvariants, e ogni
 * processo ha finito senza eccezioni e senza errori nel log, con le email giuste: una per chi ha prenotato o disdetto,
 * nessuna per gli altri.
 *
 * Le stesse gare girano leggere nella suite normale (ConcurrentBookingTest, gruppo "database") e pesanti nella suite
 * "stress" (ConcurrentBookingStressTest, FOURSTREET_STRESS_SCALE).
 *
 * L'orologio: lunedì 7 dicembre 2026 alle 08:00; il giorno delle gare è mercoledì 9 dicembre.
 */
abstract class BookingRaces extends TestCase
{
    protected const string NOW = '2026-12-07 08:00:00';
    protected const string DAY = '2026-12-09';

    protected RaceDatabase $race;

    protected Workers $workers;

    /** Quante volte si ripete ogni gara. */
    abstract protected static function rounds(): int;

    protected function setUp(): void
    {
        $this->race = RaceDatabase::create();
        $this->workers = Workers::shared();
    }

    protected function tearDown(): void
    {
        $this->race->close();
    }

    public function testTwentyCustomersOnTheLastSeatAndOnAnEmptySlot(): void
    {
        $holders = $this->customers(4);
        $customers = $this->customers(Workers::SIZE);

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            foreach ($holders as $holder) {
                $this->race->book($holder, self::DAY, '18:30', self::NOW);
            }
            $last = $this->bookAll($customers, '18:30');
            self::assertSame(['Booked' => 1, 'Full' => Workers::SIZE - 1], $this->statuses($last), $this->round($round, 'l\'ultimo posto'));
            self::assertSame(5, $this->active(self::DAY, '18:30'));
            $this->assertConfirmations($last);

            $this->race->reset();
            $empty = $this->bookAll($customers, '07:00');
            self::assertSame(['Booked' => 5, 'Full' => Workers::SIZE - 5], $this->statuses($empty), $this->round($round, 'la fascia vuota'));
            self::assertSame('1,2,3,4,5', $this->seats(self::DAY, '07:00'));
            $this->assertConfirmations($empty);
            $this->assertInvariants($round);
        }
    }

    public function testTheSameCustomerSendingTheSameBookingManyTimesBooksOnce(): void
    {
        $customer = $this->race->customer();

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            $jobs = [];
            for ($index = 0; $index < 6; ++$index) {
                $jobs[$index] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => '18:30', 'ip' => '198.51.100.7']);
            }

            $results = $this->workers->race($jobs);

            self::assertSame(['AlreadyBooked' => 5, 'Booked' => 1], $this->statuses($results), $this->round($round));
            foreach ($results as $result) {
                self::assertTrue($result->string('status') === 'Booked' || $result->flag('repeat'), 'Lo stesso modulo: la stessa prenotazione.');
            }
            self::assertSame(1, $this->active(self::DAY, '18:30'));
            $this->assertConfirmations($results);
            $this->assertInvariants($round);
        }
    }

    public function testOneCustomerCannotGoBeyondTheMaximumNorTheDayRuleWithSimultaneousBookings(): void
    {
        $customer = $this->race->customer();
        $days = ['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'];

        for ($round = 1; $round <= static::rounds(); ++$round) {
            // Cinque prenotazioni future su sei: ne passa una sola, qualunque giorno vinca.
            $this->race->reset();
            foreach (['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12'] as $day) {
                $this->race->book($customer, $day, '07:00', self::NOW);
            }
            $jobs = [];
            foreach ($days as $index => $day) {
                $jobs[$index] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => $day, 'time' => '18:30', 'ip' => '198.51.100.8']);
            }
            $maximum = $this->workers->race($jobs);
            self::assertSame(['Booked' => 1, 'TooManyUpcoming' => 5], $this->statuses($maximum), $this->round($round, 'il massimo'));
            self::assertSame(6, $this->race->count(sprintf('SELECT COUNT(*) AS total FROM bookings WHERE user_id = %d AND active = 1', $customer->id)));

            // Sei fasce dello stesso giorno: una sola.
            $this->race->reset();
            $jobs = [];
            foreach (['07:00', '09:30', '12:30', '17:30', '18:30', '20:00'] as $index => $time) {
                $jobs[$index] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => $time, 'ip' => '198.51.100.8']);
            }
            $sameDay = $this->workers->race($jobs);
            self::assertSame(['AlreadyBooked' => 5, 'Booked' => 1], $this->statuses($sameDay), $this->round($round, 'una al giorno'));
            self::assertSame(1, $this->race->count(sprintf("SELECT COUNT(*) AS total FROM bookings WHERE user_id = %d AND slot_date = '%s' AND active = 1", $customer->id, self::DAY)));
            $this->assertConfirmations($sameDay);
            $this->assertInvariants($round);
        }
    }

    public function testABookingAgainstACancellationOfTheSameSeat(): void
    {
        $holders = $this->customers(4);
        $leaving = $this->race->customer();
        $customers = $this->customers(8);

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            foreach ($holders as $holder) {
                $this->race->book($holder, self::DAY, '18:30', self::NOW);
            }
            $id = $this->race->book($leaving, self::DAY, '18:30', self::NOW);
            $jobs = [0 => $this->job(['op' => 'cancel', 'user' => $leaving->id, 'booking' => $id, 'ip' => '198.51.100.40'])];
            foreach ($customers as $index => $customer) {
                $jobs[$index + 1] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => '18:30', 'ip' => '198.51.100.' . ($index + 1)]);
            }

            $results = $this->workers->race($jobs);

            $cancelled = $results[0] ?? self::fail('Nessun esito della disdetta.');
            self::assertSame('Cancelled', $this->statusOf($cancelled));
            $booked = $this->statuses(array_slice($results, 1, null, true))['Booked'] ?? 0;
            self::assertLessThanOrEqual(1, $booked, $this->round($round, 'si è liberato un posto solo'));
            self::assertSame(4 + $booked, $this->active(self::DAY, '18:30'));
            self::assertCount(1, $this->emails($results, $leaving->email->value, 'Prenotazione disdetta:'));
            $this->assertConfirmations($results);
            $this->assertInvariants($round);
        }
    }

    public function testTheCustomerAndTheGymCancellingTheSameBookingTogether(): void
    {
        $admin = $this->race->admin();
        $customer = $this->race->customer();

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            $id = $this->race->book($customer, self::DAY, '18:30', self::NOW);

            $results = $this->workers->race([
                0 => $this->job(['op' => 'cancel', 'user' => $customer->id, 'booking' => $id, 'ip' => '198.51.100.50']),
                1 => $this->job(['op' => 'staff-cancel', 'staff' => $admin->id, 'booking' => $id]),
                2 => $this->job(['op' => 'staff-cancel', 'staff' => $admin->id, 'booking' => $id]),
            ]);

            $statuses = array_map(fn(Payload $result): string => $this->statusOf($result), $results);
            self::assertCount(1, array_keys($statuses, 'Cancelled', true), $this->round($round, implode(', ', $statuses)));
            $gymEmail = $this->race->database()->fetchOne('SELECT cancelled_by, gym_email FROM bookings WHERE id = :id', ['id' => $id]);
            $byGym = $gymEmail?->string('cancelled_by') === CancelledBy::Admin->value;
            // Una disdetta, un'email: quella del cliente oppure quella della palestra, mai tutte e due, mai due volte.
            self::assertCount($byGym ? 0 : 1, $this->emails($results, $customer->email->value, 'Prenotazione disdetta:'));
            self::assertCount($byGym ? 1 : 0, $this->emails($results, $customer->email->value, 'Prenotazione disdetta dalla palestra:'));
            self::assertSame($byGym ? 'sent' : null, $gymEmail?->nullableString('gym_email'));
            self::assertSame($byGym ? 'NotFound' : 'Cancelled', $statuses[0] ?? null, 'Il cliente non disdice di nuovo ciò che ha disdetto la palestra.');
            $this->assertInvariants($round);
        }
    }

    public function testTheGymAddingSomeoneWhileCustomersBook(): void
    {
        $admin = $this->race->admin();
        $customers = $this->customers(9);

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            $jobs = [
                0 => $this->job(['op' => 'guest', 'staff' => $admin->id, 'name' => 'Ospite Della Palestra', 'date' => self::DAY, 'time' => '18:30']),
                1 => $this->job(['op' => 'guest', 'staff' => $admin->id, 'name' => 'Ospite Della Palestra', 'date' => self::DAY, 'time' => '18:30']),
            ];
            foreach ($customers as $index => $customer) {
                $jobs[$index + 2] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => '18:30', 'ip' => '198.51.100.' . ($index + 1)]);
            }

            $results = $this->workers->race($jobs);

            $statuses = $this->statuses($results);
            self::assertSame(5, $statuses['Booked'] ?? 0, $this->round($round, (string) json_encode($statuses)));
            self::assertSame(5, $this->active(self::DAY, '18:30'));
            self::assertLessThanOrEqual(1, $this->race->count(sprintf("SELECT COUNT(*) AS total FROM bookings WHERE slot_date = '%s' AND guest_name IS NOT NULL AND active = 1", self::DAY)), 'Lo stesso nome due volte: una persona.');
            $this->assertConfirmations($results);
            $this->assertInvariants($round);
        }
    }

    public function testTwoSendsOfTheRemainingEmailsNeverSendOneTwice(): void
    {
        $admin = $this->race->admin();
        $customers = [];
        foreach (['07:00', '09:30', '12:30', '17:30', '18:30', '20:00'] as $time) {
            $customers[$time] = $this->race->customer();
        }

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            $repository = new PdoBookingRepository($this->race->database());
            $ids = [];
            foreach ($customers as $time => $customer) {
                $id = $this->race->book($customer, self::DAY, $time, self::NOW);
                // Disdette dalla palestra senza che l'email partisse: in attesa.
                self::assertTrue($repository->cancel($id, new DateTimeImmutable(self::NOW, $this->race->site->timezone), CancelledBy::Admin));
                $ids[] = $id;
            }

            $results = $this->workers->race([
                0 => $this->job(['op' => 'resend', 'staff' => $admin->id]),
                1 => $this->job(['op' => 'resend', 'staff' => $admin->id]),
                2 => $this->job(['op' => 'resend', 'staff' => $admin->id]),
            ]);

            foreach ($results as $result) {
                $this->statusOf($result);
            }
            foreach ($customers as $customer) {
                self::assertCount(1, $this->emails($results, $customer->email->value), $this->round($round, 'una email per disdetta'));
            }
            self::assertSame(count($ids), $this->race->count("SELECT COUNT(*) AS total FROM bookings WHERE gym_email = 'sent'"));
            $this->assertInvariants($round);
        }
    }

    public function testTwoScheduleChangesTogetherBothCount(): void
    {
        $admin = $this->race->admin();

        for ($round = 1; $round <= static::rounds(); ++$round) {
            // La prima modifica di sempre (l'orario passa dal file al database) e insieme un'altra.
            $this->race->reset();
            $results = $this->workers->race([
                0 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'remove-time', 'date' => self::DAY, 'time' => '07:00'], 'confirm' => '']),
                1 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'remove-time', 'date' => self::DAY, 'time' => '09:30'], 'confirm' => '']),
                2 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'add-weekday-time', 'weekday' => 1, 'time' => '21:00'], 'confirm' => '']),
                3 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'add-weekday-time', 'weekday' => 1, 'time' => '22:00'], 'confirm' => '']),
                4 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'close', 'from' => '2026-12-10'], 'confirm' => '']),
                5 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'close', 'from' => '2026-12-10'], 'confirm' => '']),
            ]);

            $statuses = array_map(fn(Payload $result): string => $this->statusOf($result), $results);
            self::assertSame(['Applied', 'Applied', 'Applied', 'Applied'], array_slice($statuses, 0, 4), $this->round($round, (string) json_encode($statuses)));
            self::assertEqualsCanonicalizing(['Applied', 'Unchanged'], array_slice($statuses, 4), 'Lo stesso giorno chiuso due volte: una.');
            $calendar = $this->race->calendar();
            self::assertSame(['12:30', '17:30', '18:30', '20:00'], $this->times($calendar->slotsOn(self::date(self::DAY))), 'Nessuna delle due modifiche persa.');
            self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00', '21:00', '22:00'], $this->times($calendar->slotsOn(self::date('2026-12-14'))));
            self::assertSame([], $calendar->slotsOn(self::date('2026-12-10')));
            $this->assertInvariants($round);
        }
    }

    public function testTwoRulesChangesTogetherKeepOneWholeSetOfRules(): void
    {
        $admin = $this->race->admin();
        $first = ['online' => 'on', 'days_ahead' => 7, 'booking_closes' => 30, 'cancel_closes' => 60, 'max_upcoming' => 2];
        $second = ['online' => 'off', 'days_ahead' => 21, 'booking_closes' => 0, 'cancel_closes' => 120, 'max_upcoming' => 9];

        for ($round = 1; $round <= static::rounds(); ++$round) {
            // Le regole mai salvate prima (le righe non ci sono ancora), due telefoni con due scelte diverse, e insieme
            // una modifica dell'orario.
            $this->race->reset();
            $results = $this->workers->race([
                0 => $this->job(['op' => 'rules', 'staff' => $admin->id, 'rules' => $first]),
                1 => $this->job(['op' => 'rules', 'staff' => $admin->id, 'rules' => $second]),
                2 => $this->job(['op' => 'rules', 'staff' => $admin->id, 'rules' => $first]),
                3 => $this->job(['op' => 'rules', 'staff' => $admin->id, 'rules' => $second]),
                4 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'remove-time', 'date' => self::DAY, 'time' => '07:00'], 'confirm' => '']),
            ]);

            $statuses = array_map(fn(Payload $result): string => $this->statusOf($result), $results);
            self::assertSame(['Saved', 'Saved', 'Saved', 'Saved', 'Applied'], $statuses, $this->round($round, (string) json_encode($statuses)));
            $calendar = $this->race->calendar();
            $rules = $calendar->rules();
            $saved = [$rules->online, $rules->daysAhead, $rules->bookingClosesMinutesBefore, $rules->cancelClosesMinutesBefore, $rules->maxUpcoming];
            self::assertContains($saved, [[true, 7, 30, 60, 2], [false, 21, 0, 120, 9]], $this->round($round, 'le regole di uno dei due invii, tutte insieme: ' . json_encode($saved)));
            self::assertSame(['09:30', '12:30', '17:30', '18:30', '20:00'], $this->times($calendar->slotsOn(self::date(self::DAY))), 'La modifica dell\'orario non si perde.');
            $this->assertInvariants($round);
        }
    }

    public function testCustomersBookingWhileTheRulesChange(): void
    {
        $admin = $this->race->admin();
        $customers = $this->customers(9);

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            // A giri alterni: il giorno delle gare esce dai giorni prenotabili, oppure si chiude un giorno prima.
            $rules = $round % 2 === 0
                ? ['online' => 'on', 'days_ahead' => 1, 'booking_closes' => 0, 'cancel_closes' => 0, 'max_upcoming' => 6]
                : ['online' => 'on', 'days_ahead' => 14, 'booking_closes' => 1440 * 3, 'cancel_closes' => 0, 'max_upcoming' => 6];
            $jobs = [0 => $this->job(['op' => 'rules', 'staff' => $admin->id, 'rules' => $rules])];
            foreach ($customers as $index => $customer) {
                $jobs[$index + 1] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => '18:30', 'ip' => '198.51.100.' . ($index + 1)]);
            }

            $results = $this->workers->race($jobs);

            $statuses = $this->statuses($results);
            self::assertSame(1, $statuses['Saved'] ?? 0, $this->round($round, (string) json_encode($statuses)));
            // Chi ha prenotato prima delle regole nuove resta prenotato; dopo, la fascia non si prenota più.
            self::assertSame([], array_diff(array_keys($statuses), ['Saved', 'Booked', 'Full', 'NotFound', 'Closed']), $this->round($round, (string) json_encode($statuses)));
            self::assertLessThanOrEqual(5, $statuses['Booked'] ?? 0);
            self::assertSame($statuses['Booked'] ?? 0, $this->active(self::DAY, '18:30'));
            $this->assertConfirmations($results);
            $this->assertInvariants($round);
        }
    }

    public function testCustomersBookingWhileTheGymRemovesTheSlotOrClosesTheDay(): void
    {
        $admin = $this->race->admin();
        $first = $this->race->customer();
        $customers = [];
        foreach (['07:00', '09:30', '12:30', '17:30', '18:30', '20:00'] as $time) {
            $customers[] = [$this->race->customer(), $time];
            $customers[] = [$this->race->customer(), $time];
        }

        for ($round = 1; $round <= static::rounds(); ++$round) {
            $this->race->reset();
            $this->race->book($first, self::DAY, '18:30', self::NOW);
            $change = $round % 2 === 0
                ? ['kind' => 'close', 'from' => self::DAY, 'note' => 'nota interna']
                : ['kind' => 'remove-time', 'date' => self::DAY, 'time' => '18:30'];
            $jobs = [0 => $this->job(['op' => 'change', 'staff' => $admin->id, 'change' => $change, 'confirm' => 'seen'])];
            foreach ($customers as $index => [$customer, $time]) {
                $jobs[$index + 1] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => $time, 'ip' => '198.51.100.' . ($index + 1)]);
            }

            $results = $this->workers->race($jobs);

            $changed = $results[0] ?? self::fail('Nessun esito della modifica.');
            self::assertContains($this->statusOf($changed), ['Applied', 'NeedsConfirmation'], $this->round($round));
            foreach ($results as $result) {
                $this->statusOf($result);
                foreach ($result->payloads('emails') as $email) {
                    self::assertStringNotContainsString('nota interna', $email->string('text'), 'La nota del titolare non va mai al cliente.');
                }
            }
            $this->assertInvariants($round);
        }
    }

    /**
     * Un lavoro per un processo delle gare, all'istante delle gare.
     *
     * @param array<string, mixed> $values
     */
    protected function job(array $values): Payload
    {
        return $this->race->job(self::NOW, $values);
    }

    /**
     * Ogni cliente prenota la stessa fascia del giorno delle gare, ognuno dal suo indirizzo, tutti insieme.
     *
     * @param list<User> $customers
     *
     * @return array<int, Payload>
     */
    protected function bookAll(array $customers, string $time): array
    {
        $jobs = [];
        foreach ($customers as $index => $customer) {
            $jobs[$index] = $this->job(['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => $time, 'ip' => '198.51.100.' . ($index + 1)]);
        }

        return $this->workers->race($jobs);
    }

    /**
     * @return list<User>
     */
    protected function customers(int $count): array
    {
        $customers = [];
        for ($index = 0; $index < $count; ++$index) {
            $customers[] = $this->race->customer();
        }

        return $customers;
    }

    /**
     * Quanti esiti per stato, in ordine di nome, dopo aver controllato che nessun processo abbia lanciato errori.
     *
     * @param array<int, Payload> $results
     *
     * @return array<string, int>
     */
    protected function statuses(array $results): array
    {
        $counts = [];
        foreach ($results as $result) {
            $status = $this->statusOf($result);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    /** Lo stato dell'esito, dopo aver controllato che il processo non abbia lanciato e che il suo log sia vuoto. */
    protected function statusOf(Payload $result): string
    {
        $values = $result->values();
        self::assertTrue(($values['ok'] ?? false) === true, 'Il processo ha lanciato: ' . json_encode($values));
        self::assertSame([], $values['reported'] ?? [], 'Errori nel log del processo: ' . json_encode($values));

        return $result->string('status');
    }

    /**
     * Ogni prenotazione riuscita ha mandato una conferma, al suo cliente; nessun altro esito ha mandato conferme.
     *
     * @param array<int, Payload> $results
     */
    protected function assertConfirmations(array $results): void
    {
        foreach ($results as $result) {
            $confirmations = array_filter(
                $result->payloads('emails'),
                static fn(Payload $email): bool => str_starts_with($email->string('subject'), 'Prenotazione confermata:'),
            );
            self::assertCount($this->statusOf($result) === 'Booked' && !$this->isGuest($result) ? 1 : 0, $confirmations, 'Una conferma per prenotazione: ' . json_encode($result->values()));
        }
    }

    /**
     * Le email mandate a quell'indirizzo, in tutti gli esiti (con l'oggetto che comincia così, se c'è).
     *
     * @param array<int, Payload> $results
     *
     * @return list<string> gli oggetti
     */
    protected function emails(array $results, string $to, ?string $subject = null): array
    {
        $subjects = [];
        foreach ($results as $result) {
            foreach ($result->payloads('emails') as $email) {
                $text = $email->string('subject');
                if ($email->string('to') === $to && ($subject === null || str_starts_with($text, $subject))) {
                    $subjects[] = $text;
                }
            }
        }

        return $subjects;
    }

    /** Dopo ogni giro: tutte le regole del database valgono. */
    protected function assertInvariants(int $round): void
    {
        self::assertSame([], $this->race->violations(self::NOW), $this->round($round));
    }

    protected function active(string $date, string $time): int
    {
        return $this->race->count(sprintf("SELECT COUNT(*) AS total FROM bookings WHERE slot_date = '%s' AND slot_time = '%s' AND active = 1", $date, $time));
    }

    /** I posti presi di una fascia, "1,2,3". */
    protected function seats(string $date, string $time): string
    {
        $seats = [];
        foreach ($this->race->database()->fetchAll(
            'SELECT seat FROM bookings WHERE slot_date = :slot_date AND slot_time = :slot_time AND active = 1 ORDER BY seat',
            ['slot_date' => $date, 'slot_time' => $time],
        ) as $row) {
            $seats[] = $row->int('seat');
        }

        return implode(',', $seats);
    }

    protected function round(int $round, string $what = ''): string
    {
        return sprintf('Giro %d di %d%s.', $round, static::rounds(), $what === '' ? '' : ': ' . $what);
    }

    /**
     * @param list<ScheduledSlot> $slots
     *
     * @return list<string>
     */
    protected function times(array $slots): array
    {
        return array_map(static fn(ScheduledSlot $slot): string => $slot->time->value, $slots);
    }

    protected static function date(string $value): LocalDate
    {
        return LocalDate::tryFrom($value) ?? self::fail(sprintf('Giorno non valido: %s.', $value));
    }

    protected static function time(string $value): SlotTime
    {
        return SlotTime::tryFrom($value) ?? self::fail(sprintf('Orario non valido: %s.', $value));
    }

    private function isGuest(Payload $result): bool
    {
        $id = $result->values()['booking'] ?? null;

        return is_int($id) && $this->race->database()->fetchOne('SELECT user_id FROM bookings WHERE id = :id', ['id' => $id])?->nullableInt('user_id') === null;
    }
}
