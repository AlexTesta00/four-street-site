<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

use FourStreet\Account\User;
use FourStreet\Admin\Form\ClosureForm;
use FourStreet\Admin\Http\CancelBookingController as StaffCancelController;
use FourStreet\Admin\Http\ClosuresController;
use FourStreet\Admin\Http\MonthController;
use FourStreet\Admin\Http\NewBookingController;
use FourStreet\Admin\Http\RosterController;
use FourStreet\Admin\Http\WeekController;
use FourStreet\Application;
use FourStreet\Booking\Http\CancelBookingController;
use FourStreet\Booking\Http\ConfirmBookingController;
use FourStreet\Booking\Http\DayController;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\Schedule\ScheduleChange;
use FourStreet\Booking\Staff\Month;
use FourStreet\Booking\Staff\ScheduleBoard;
use FourStreet\Tests\Support\AccountFixture;
use FourStreet\Tests\Support\DatabaseSnapshot;
use FourStreet\Tests\Support\TestBrowser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Le date ai bordi del calendario in ogni parametro delle prenotazioni, per il cliente e per il titolare, in GET e in
 * POST: l'anno 0000 e lo 0001, il 9999 fino al 31 dicembre, il giorno dopo (10000-01-01), il mese 0000-00, i numeri di
 * prenotazione enormi o scritti male. Ogni pagina risponde come per un giorno qualsiasi che non c'è (404) o che non si
 * può cambiare (422), mai con un errore: nessuna risposta 500, nessun errore nel log, nulla di scritto e nessuna email.
 * Gira anche su MariaDB (gruppo "database"): le date estreme arrivano fino alle query.
 */
#[Group('database')]
#[CoversClass(Application::class)]
#[CoversClass(LocalDate::class)]
#[CoversClass(Month::class)]
#[CoversClass(ScheduleChange::class)]
#[CoversClass(ScheduleBoard::class)]
#[CoversClass(DayController::class)]
#[CoversClass(ConfirmBookingController::class)]
#[CoversClass(CancelBookingController::class)]
#[CoversClass(RosterController::class)]
#[CoversClass(MonthController::class)]
#[CoversClass(WeekController::class)]
#[CoversClass(NewBookingController::class)]
#[CoversClass(ClosuresController::class)]
#[CoversClass(ClosureForm::class)]
#[CoversClass(StaffCancelController::class)]
final class ExtremeDatesTest extends TestCase
{
    /** I giorni scritti bene (AAAA-MM-GG) ma ai bordi del calendario: esistono, e nessuno è a portata. */
    private const array EDGE_DAYS = [
        '0000-01-01', // sabato: il suo lunedì è nell'anno -1
        '0000-01-02',
        '0000-01-03',
        '0000-02-29',
        '0000-12-31',
        '0001-01-01',
        '0001-01-07',
        '1969-12-31',
        '9998-12-31',
        '9999-01-01',
        '9999-11-01',
        '9999-12-27', // lunedì: la sua domenica è nell'anno 10000
        '9999-12-31',
    ];

    /** I giorni che non si leggono: il giorno dopo il 9999-12-31, lo zero, gli anni a cinque cifre o negativi. */
    private const array UNREADABLE_DAYS = ['10000-01-01', '0000-00-00', '9999-13-01', '-0001-12-27', '9999-12-32'];

    private AccountFixture $fixture;

    private TestBrowser $customer;

    private TestBrowser $owner;

    private User $client;

    protected function setUp(): void
    {
        $this->fixture = new AccountFixture();
        $this->owner = $this->fixture->browser();
        $this->fixture->logIn($this->owner, $this->fixture->admin()->email->value);
        $this->client = $this->fixture->customer('cliente@example.test', 'Cliente Prova');
        $this->customer = $this->fixture->browser('198.51.100.20');
        $this->fixture->logIn($this->customer, 'cliente@example.test');
        // Una prenotazione vera e un giorno chiuso: ci sono righe che una richiesta sbagliata potrebbe toccare.
        $this->fixture->book($this->client, '2026-12-09', '18:30');
        self::assertSame(303, $this->owner->post('/gestione/orari/settimana/', ['azione' => 'chiudi', 'giorno' => '2026-12-12', 'nota' => 'prova'])->status);
        $this->fixture->mailer->sent = [];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function days(): iterable
    {
        foreach ([...self::EDGE_DAYS, ...self::UNREADABLE_DAYS] as $day) {
            yield $day => [$day];
        }
    }

    #[DataProvider('days')]
    public function testADayAtTheEdgeOfTheCalendarIsNeverAnError(string $day): void
    {
        $readable = in_array($day, self::EDGE_DAYS, true);
        $encoded = rawurlencode($day);

        // Il cliente: la pagina delle fasce porta al primo giorno prenotabile (con l'avviso), il resto non c'è.
        $this->expect($this->customer, 'GET', '/prenota/?giorno=' . $encoded, [], $readable ? 200 : 404);
        $this->expect($this->customer, 'GET', '/prenota/conferma/?giorno=' . $encoded . '&fascia=18%3A30', [], 404);
        $this->expect($this->customer, 'POST', '/prenota/conferma/', ['giorno' => $day, 'fascia' => '18:30'], 404);

        // Il titolare: il giorno, la settimana dell'orario e le sue modifiche, una prenotazione nuova.
        $this->expect($this->owner, 'GET', '/gestione/?giorno=' . $encoded, [], 404);
        $this->expect($this->owner, 'GET', '/gestione/orari/settimana/?da=' . $encoded, [], 404);
        $this->expect($this->owner, 'GET', '/gestione/orari/settimana/?da=2026-12-07&aperto=' . $encoded, [], 200);
        foreach (['aggiungi' => ['orario' => '21:00'], 'togli' => ['orario' => '18:30'], 'chiudi' => ['nota' => ''], 'riapri' => [], 'settimana-tipo' => []] as $action => $fields) {
            $this->expect($this->owner, 'POST', '/gestione/orari/settimana/', ['azione' => $action, 'giorno' => $day, ...$fields], 404);
        }
        $this->expect($this->owner, 'POST', '/gestione/orari/settimana/', ['azione' => 'copia', 'da' => $day], 404);
        $this->expect($this->owner, 'GET', '/gestione/prenotazioni/nuova/?giorno=' . $encoded . '&fascia=18%3A30', [], 404);
        $this->expect($this->owner, 'POST', '/gestione/prenotazioni/nuova/', ['giorno' => $day, 'fascia' => '18:30', 'nome' => 'Ospite Prova'], 404);

        // Le chiusure: il modulo dice cosa correggere (422); una riapertura scritta male è un modulo manomesso (404).
        foreach (['', $day, '9999-12-31', '0000-01-01', '2026-12-31'] as $to) {
            $this->expect($this->owner, 'POST', '/gestione/chiusure/', ['azione' => 'chiudi', 'da' => $day, 'a' => $to, 'nota' => ''], 422);
        }
        foreach ([$day, '9999-12-31'] as $to) {
            $this->expect($this->owner, 'POST', '/gestione/chiusure/', ['azione' => 'riapri', 'da' => $day, 'a' => $to], $readable ? 422 : 404);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function months(): iterable
    {
        foreach (['0000-00', '0000-01', '0000-12', '0001-01', '9999-12', '9999-13', '10000-01', '-0001-12', '2026-00'] as $month) {
            yield $month => [$month];
        }
    }

    #[DataProvider('months')]
    public function testAMonthAtTheEdgeOfTheCalendarIsNotFound(string $month): void
    {
        $this->expect($this->owner, 'GET', '/gestione/calendario/?mese=' . rawurlencode($month), [], 404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bookingNumbers(): iterable
    {
        foreach (['0', '-1', '00', '01', '9223372036854775807', '9223372036854775808', '99999999999999999999', '1e3', '%201'] as $id) {
            yield $id => [$id];
        }
    }

    #[DataProvider('bookingNumbers')]
    public function testABookingNumberThatCannotBeIsNotFound(string $id): void
    {
        $this->expect($this->customer, 'GET', '/account/prenotazioni/' . $id . '/disdici/', [], 404);
        $this->expect($this->customer, 'POST', '/account/prenotazioni/' . $id . '/disdici/', [], 404);
        $this->expect($this->owner, 'GET', '/gestione/prenotazioni/' . $id . '/disdici/', [], 404);
        $this->expect($this->owner, 'POST', '/gestione/prenotazioni/' . $id . '/disdici/', [], 404);
    }

    /**
     * Una richiesta, con la risposta attesa: nessun errore nel log, nulla di scritto, nessuna email.
     *
     * @param array<string, string> $fields
     */
    private function expect(TestBrowser $browser, string $method, string $uri, array $fields, int $status): void
    {
        $request = sprintf('%s %s %s', $method, $uri, http_build_query($fields));
        $before = DatabaseSnapshot::of($this->fixture->database);

        $response = $method === 'GET' ? $browser->get($uri) : $browser->post($uri, $fields);

        self::assertSame([], array_map(static fn(Throwable $error): string => $error::class . ': ' . $error->getMessage(), $this->fixture->reporter->reported), 'Nessun errore nel log: ' . $request);
        self::assertSame($status, $response->status, $request);
        self::assertSame($before->tables, DatabaseSnapshot::of($this->fixture->database)->tables, 'Nulla di scritto: ' . $request);
        self::assertSame([], $this->fixture->mailer->sent, 'Nessuna email: ' . $request);
    }
}
