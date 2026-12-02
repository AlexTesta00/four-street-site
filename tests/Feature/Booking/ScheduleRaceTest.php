<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\PdoBookingRepository;
use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Booking\Schedule\ScheduleEditor;
use FourStreet\Booking\SlotBooking;
use FourStreet\Booking\Staff\StaffBooking;
use FourStreet\Tests\Support\Concurrency\Payload;
use FourStreet\Tests\Support\Concurrency\RaceDatabase;
use FourStreet\Tests\Support\Concurrency\Workers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Il cliente che prenota proprio mentre il titolare chiude quel giorno (o toglie quella fascia), con processi PHP
 * separati sullo stesso database: un file SQLite, oppure il MariaDB delle variabili FOURSTREET_TEST_DATABASE_* (gruppo
 * "database", come in CI). Le due richieste si mettono in fila in un ordine preciso fermando una delle due in un punto
 * (tests/Support/Concurrency/Operations): nessuna attesa a tempo decide l'esito, e la regola vale in ogni ordine.
 *
 * La regola: nessuna prenotazione attiva che deve ancora cominciare resta in una fascia che l'orario non ha più (il
 * cliente troverebbe la palestra chiusa). O la prenotazione arriva prima, e il titolare la vede nella conferma, oppure
 * arriva dopo, e trova la fascia già sparita.
 *
 * L'orologio: lunedì 7 dicembre 2026 alle 08:00; la fascia è mercoledì 9 dicembre alle 18:30.
 */
#[Group('database')]
#[Group('processes')]
#[CoversClass(PdoBookingRepository::class)]
#[CoversClass(PdoSchedule::class)]
#[CoversClass(SlotBooking::class)]
#[CoversClass(StaffBooking::class)]
#[CoversClass(ScheduleEditor::class)]
#[CoversClass(BookingCalendar::class)]
final class ScheduleRaceTest extends TestCase
{
    private const string NOW = '2026-12-07 08:00:00';
    private const string DAY = '2026-12-09';
    private const string TIME = '18:30';

    /** Quanto si guarda se una richiesta, che deve aspettare, finisce lo stesso: sceglie l'ordine, non l'esito. */
    private const float WAIT_SECONDS = 0.5;

    private RaceDatabase $race;

    private Workers $workers;

    protected function setUp(): void
    {
        $this->race = RaceDatabase::create();
        $this->workers = Workers::shared();
    }

    protected function tearDown(): void
    {
        $this->race->close();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, 'book'|'guest'}>
     */
    public static function removals(): iterable
    {
        $close = ['kind' => 'close', 'from' => self::DAY, 'note' => 'nota interna'];
        $removeTime = ['kind' => 'remove-time', 'date' => self::DAY, 'time' => self::TIME];
        $removeWeekday = ['kind' => 'remove-weekday-time', 'weekday' => 3, 'time' => self::TIME];

        yield 'il cliente, il giorno chiuso' => [$close, 'book'];
        yield 'il cliente, la fascia tolta dal giorno' => [$removeTime, 'book'];
        yield 'il cliente, la fascia tolta dalla settimana tipo' => [$removeWeekday, 'book'];
        yield 'il titolare da un altro telefono, il giorno chiuso' => [$close, 'guest'];
    }

    /**
     * Il cliente ha letto l'orario (la fascia c'è) e sta per prenotare; in quell'istante il titolare chiude il giorno, da
     * capo a fondo. Quando la prenotazione arriva, la fascia non c'è più: nessuna prenotazione fuori dall'orario.
     *
     * @param array<string, mixed> $change
     * @param 'book'|'guest' $who
     */
    #[DataProvider('removals')]
    public function testABookingThatReadTheScheduleJustBeforeAChangeFindsTheSlotGone(array $change, string $who): void
    {
        $admin = $this->race->admin();
        $customer = $this->race->customer();
        $booking = $who === 'book'
            ? ['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => self::TIME, 'ip' => '198.51.100.1', 'pause' => 'before-place']
            : ['op' => 'guest', 'staff' => $admin->id, 'name' => 'Ospite Prova', 'date' => self::DAY, 'time' => self::TIME, 'pause' => 'before-place'];

        $this->workers->prepare([0 => $this->race->job(self::NOW, $booking)]);
        $this->workers->go([0]);
        $this->workers->awaitPause(0, 'before-place');

        $changed = $this->workers->run(1, $this->race->job(self::NOW, ['op' => 'change', 'staff' => $admin->id, 'change' => $change, 'confirm' => 'seen']));
        self::assertSame('Applied', $this->statusOf($changed), 'Nessuno prenotato: la modifica passa subito.');

        $this->workers->resume(0);
        $booked = $this->workers->result(0);

        self::assertSame([], $this->race->violations(self::NOW));
        self::assertSame('NotFound', $this->statusOf($booked), 'La fascia non c\'è più: la prenotazione non passa.');
        self::assertSame(0, $this->activeIn(self::DAY, self::TIME));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function schedules(): iterable
    {
        yield 'la prima modifica dell\'orario (ancora quello del file)' => [false];
        yield 'l\'orario già cambiato una volta' => [true];
    }

    /**
     * Il cliente è dentro la transazione della prenotazione (ha i suoi blocchi, il posto non è ancora scritto); il titolare
     * chiude il giorno. La modifica aspetta la prenotazione, poi la vede: chiede di nuovo la conferma, e non chiude nulla.
     */
    #[DataProvider('schedules')]
    public function testAChangeWaitsForABookingInProgressAndThenSeesIt(bool $changedBefore): void
    {
        $admin = $this->race->admin();
        $customer = $this->race->customer();
        if ($changedBefore) {
            $this->change($admin->id, ['kind' => 'close', 'from' => '2026-12-12']);
        }

        $this->workers->prepare([0 => $this->race->job(self::NOW, ['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => self::TIME, 'ip' => '198.51.100.1', 'pause' => 'in-transaction'])]);
        $this->workers->go([0]);
        $this->workers->awaitPause(0, 'in-transaction');

        $this->workers->prepare([1 => $this->race->job(self::NOW, ['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'close', 'from' => self::DAY], 'confirm' => ''])]);
        $this->workers->go([1]);
        // La modifica deve aspettare: se finisce mentre la prenotazione è ancora a metà, non l'ha vista.
        $early = $this->workers->tryResult(1, self::WAIT_SECONDS);

        $this->workers->resume(0);
        $booked = $this->workers->result(0);
        $changed = $early ?? $this->workers->result(1);

        self::assertSame('Booked', $this->statusOf($booked));
        self::assertSame([], $this->race->violations(self::NOW), $early === null ? 'La modifica ha aspettato.' : 'La modifica non ha aspettato la prenotazione.');
        self::assertSame('NeedsConfirmation', $this->statusOf($changed), 'Il titolare rivede chi c\'è adesso.');
        self::assertSame((string) $booked->int('booking'), $changed->string('fingerprint'));
        self::assertSame(1, $this->activeIn(self::DAY, self::TIME));
    }

    /**
     * Il titolare ha appena bloccato l'orario per chiudere il giorno; il cliente prenota in quell'istante. La prenotazione
     * aspetta la modifica e poi trova la fascia sparita: nessuna prenotazione nel giorno chiuso.
     */
    #[DataProvider('schedules')]
    public function testABookingWaitsForAChangeInProgressAndThenFindsTheSlotGone(bool $changedBefore): void
    {
        $admin = $this->race->admin();
        $customer = $this->race->customer();
        if ($changedBefore) {
            $this->change($admin->id, ['kind' => 'close', 'from' => '2026-12-12']);
        }

        $this->workers->prepare([0 => $this->race->job(self::NOW, ['op' => 'change', 'staff' => $admin->id, 'change' => ['kind' => 'close', 'from' => self::DAY], 'confirm' => '', 'pause' => 'schedule-locked'])]);
        $this->workers->go([0]);
        $this->workers->awaitPause(0, 'schedule-locked');

        $this->workers->prepare([1 => $this->race->job(self::NOW, ['op' => 'book', 'user' => $customer->id, 'date' => self::DAY, 'time' => self::TIME, 'ip' => '198.51.100.1'])]);
        $this->workers->go([1]);
        // La prenotazione deve aspettare: se finisce mentre l'orario è bloccato, ha prenotato su un orario vecchio.
        $early = $this->workers->tryResult(1, self::WAIT_SECONDS);

        $this->workers->resume(0);
        $changed = $this->workers->result(0);
        $booked = $early ?? $this->workers->result(1);

        self::assertSame([], $this->race->violations(self::NOW));
        self::assertNull($early, 'La prenotazione doveva aspettare la modifica dell\'orario.');
        self::assertSame('Applied', $this->statusOf($changed));
        self::assertSame('NotFound', $this->statusOf($booked));
        self::assertSame(0, $this->activeIn(self::DAY, self::TIME));
    }

    /**
     * Una modifica fatta prima della gara, da un processo: l'orario passa nel database.
     *
     * @param array<string, mixed> $change
     */
    private function change(int $admin, array $change): void
    {
        $result = $this->workers->run(0, $this->race->job(self::NOW, ['op' => 'change', 'staff' => $admin, 'change' => $change, 'confirm' => 'seen']));
        self::assertSame('Applied', $this->statusOf($result));
    }

    /** Lo stato dell'esito, dopo aver controllato che il processo non abbia lanciato errori. */
    private function statusOf(Payload $result): string
    {
        $values = $result->values();
        self::assertTrue(($values['ok'] ?? false) === true, 'Il processo ha lanciato: ' . json_encode($values));
        self::assertSame([], $values['reported'] ?? [], 'Errori nel log del processo.');

        return $result->string('status');
    }

    private function activeIn(string $date, string $time): int
    {
        return $this->race->count(sprintf("SELECT COUNT(*) AS total FROM bookings WHERE slot_date = '%s' AND slot_time = '%s' AND active = 1", $date, $time));
    }
}
