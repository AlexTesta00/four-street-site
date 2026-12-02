<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

use FourStreet\Application;
use FourStreet\Booking\BookingCancellation;
use FourStreet\Booking\BookingModule;
use FourStreet\Booking\Http\CancelBookingController;
use FourStreet\Booking\Http\ConfirmBookingController;
use FourStreet\Booking\SlotBooking;
use FourStreet\Booking\Staff\StaffBooking;
use FourStreet\Booking\Staff\StaffCancellation;
use FourStreet\Http\Response;
use FourStreet\Tests\Support\AccountFixture;
use FourStreet\Tests\Support\DatabaseSnapshot;
use FourStreet\Tests\Support\SiteFixture;
use FourStreet\Tests\Support\TestBrowser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Ogni rifiuto delle prenotazioni e delle disdette, del cliente e del titolare, dalle pagine vere: la risposta giusta,
 * nessuna riga scritta (prenotazioni, orario, regole), nessuna email, nessun errore nel log. E ogni successo è
 * idempotente: lo stesso modulo inviato di nuovo e la pagina dopo il redirect ricaricata non scrivono e non mandano
 * nulla, e le pagine dopo l'azione mostrano com'è davvero.
 *
 * L'orologio: lunedì 7 dicembre 2026 alle 08:00, il giorno dopo l'inaugurazione.
 */
#[Group('database')]
#[CoversClass(Application::class)]
#[CoversClass(BookingModule::class)]
#[CoversClass(ConfirmBookingController::class)]
#[CoversClass(CancelBookingController::class)]
#[CoversClass(SlotBooking::class)]
#[CoversClass(BookingCancellation::class)]
#[CoversClass(StaffBooking::class)]
#[CoversClass(StaffCancellation::class)]
final class BookingRefusalsTest extends TestCase
{
    private const string CUSTOMER = 'anna@example.test';

    private const string OTHER = 'luca@example.test';

    private const string OWNER = 'titolare@example.test';

    private AccountFixture $fixture;

    private TestBrowser $customer;

    private TestBrowser $owner;

    protected function setUp(): void
    {
        $this->fixture = new AccountFixture(site: ['booking' => SiteFixture::booking(['max_upcoming' => 2])], now: '2026-12-07 08:00:00');
        $this->fixture->customer(self::CUSTOMER, 'Anna Bianchi');
        $this->fixture->customer(self::OTHER, 'Luca Verdi');
        $this->fixture->admin(self::OWNER);
        $this->customer = $this->fixture->browser('203.0.113.7');
        $this->owner = $this->fixture->browser('203.0.113.9');
        self::assertSame(303, $this->fixture->logIn($this->customer, self::CUSTOMER)->status);
        self::assertSame(303, $this->fixture->logIn($this->owner, self::OWNER)->status);
    }

    public function testEveryRefusalOfTheCustomerWritesNothingAndSendsNothing(): void
    {
        // Mercoledì 9 alle 18:30, piena.
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->fixture->book($this->fixture->customer($name . '@example.test'), '2026-12-09', '18:30');
        }
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-09', 'fascia' => '18:30'], 409, 'Fascia al completo.</h1>');

        // Già prenotato quel giorno; poi il massimo di prenotazioni future (2 in questo sito).
        $thursday = $this->booked('2026-12-10', '07:00');
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-10', 'fascia' => '18:30'], 409, 'Hai già una prenotazione.</h1>');
        $this->booked('2026-12-11', '07:00');
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-12', 'fascia' => '07:00'], 409);

        // Passata, cominciata, inesistente, la domenica, oltre i giorni prenotabili, valori manomessi.
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-07', 'fascia' => '07:00'], 409);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-09', 'fascia' => '08:00'], 404);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-13', 'fascia' => '07:00'], 404);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-22', 'fascia' => '07:00'], 404);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-02-30', 'fascia' => '07:00'], 404);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-09', 'fascia' => '25:00'], 404);

        // Le disdette: di un altro, inesistente, numero manomesso. (Un quarto d'ora dopo: ogni invio conta per il limite
        // dei tentativi, dodici ogni quindici minuti, e qui si guarda un rifiuto alla volta.)
        $this->fixture->clock->travel('+16 minutes');
        $other = $this->fixture->book($this->fixture->user(self::OTHER), '2026-12-14', '07:00');
        $this->refused($this->customer, sprintf('/account/prenotazioni/%d/disdici/', $other->id), [], 404);
        $this->refused($this->customer, '/account/prenotazioni/999999/disdici/', [], 404);

        // Il modulo da un altro sito o con il token sbagliato.
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-15', 'fascia' => '07:00'], 403, 'Il modulo è scaduto.</h1>', ['Sec-Fetch-Site' => 'cross-site']);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-15', 'fascia' => '07:00', 'csrf' => str_repeat('A', 43)], 403);
        $this->refused($this->customer, sprintf('/account/prenotazioni/%d/disdici/', $thursday), ['csrf' => str_repeat('A', 43)], 403);

        // Senza account: si entra prima (all'accesso), e nulla di scritto.
        $anonymous = $this->fixture->browser('203.0.113.50');
        $anonymous->get('/prenota/conferma/?giorno=2026-12-17&fascia=07:00');
        $this->refused($anonymous, '/prenota/conferma/', ['giorno' => '2026-12-17', 'fascia' => '07:00'], 303);
        $this->refused($anonymous, sprintf('/account/prenotazioni/%d/disdici/', $thursday), [], 303);

        // Il titolare chiude un giorno e toglie una fascia: lì non si prenota più.
        $this->changed('/gestione/orari/settimana/', ['azione' => 'chiudi', 'giorno' => '2026-12-15', 'nota' => '']);
        $this->changed('/gestione/orari/settimana/', ['azione' => 'togli', 'giorno' => '2026-12-16', 'orario' => '12:30']);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-15', 'fascia' => '07:00'], 404);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-16', 'fascia' => '12:30'], 404);

        // Le prenotazioni spente dal pannello: "presto", e nulla di scritto. La disdetta invece resta possibile.
        $this->fixture->clock->travel('+16 minutes');
        $this->changed('/gestione/impostazioni/', ['prenotazioni' => 'spente', 'giorni-prenotabili' => '14', 'chiusura-prenotazioni' => '0', 'chiusura-disdette' => '0', 'prenotazioni-future' => '2']);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-17', 'fascia' => '07:00'], 503);
        $soon = $this->customer->get('/prenota/');
        self::assertSame(503, $soon->status, 'Anche la pagina delle fasce.');
        self::assertStringContainsString('Prenotazioni presto.</h1>', $soon->body);

        // La disdetta della palestra: il cliente non la disdice di nuovo.
        $this->fixture->clock->moveTo('2026-12-07 09:00:00');
        self::assertSame(303, $this->owner->post(sprintf('/gestione/prenotazioni/%d/disdici/', $thursday))->status);
        $this->refused($this->customer, sprintf('/account/prenotazioni/%d/disdici/', $thursday), [], 404);
    }

    public function testTooManyAttemptsKeepTheCancellationPageAndTheBooking(): void
    {
        // Una prenotazione, poi undici invii sbagliati: la disdetta è il tredicesimo in un quarto d'ora, oltre il limite.
        $id = $this->booked('2026-12-09', '18:30');
        for ($attempt = 1; $attempt <= 11; ++$attempt) {
            self::assertSame(404, $this->customer->post('/prenota/conferma/', ['giorno' => '2026-12-09', 'fascia' => '08:00'])->status);
        }

        $throttled = $this->refused($this->customer, sprintf('/account/prenotazioni/%d/disdici/', $id), [], 429, 'Troppi tentativi in poco tempo. Riprova tra 15 minuti.');
        self::assertSame('900', $throttled->header('Retry-After'));
        self::assertStringContainsString('Disdici la prenotazione?</h1>', $throttled->body, 'La stessa pagina di conferma, con l\'avviso.');
        self::assertStringContainsString('<input type="hidden" name="csrf" value="' . $this->customer->csrfToken() . '">', $throttled->body);

        // L'avviso non dice nulla delle prenotazioni degli altri.
        $other = $this->fixture->book($this->fixture->user(self::OTHER), '2026-12-14', '07:00');
        $this->refused($this->customer, sprintf('/account/prenotazioni/%d/disdici/', $other->id), [], 404);

        // Un quarto d'ora dopo la disdetta passa.
        $this->fixture->clock->travel('+15 minutes');
        self::assertSame(303, $this->customer->post(sprintf('/account/prenotazioni/%d/disdici/', $id))->status);
        self::assertSame('', $this->fixture->seats('2026-12-09', '18:30'));
    }

    public function testEveryRefusalOfTheOwnerWritesNothingAndSendsNothing(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->fixture->book($this->fixture->customer($name . '@example.test'), '2026-12-09', '18:30');
        }
        $this->fixture->customer('nuovo@example.test');
        $this->fixture->database->execute("UPDATE users SET email_verified_at = NULL WHERE email = 'nuovo@example.test'");

        $form = static fn(string $day, string $time, string $email, string $name = ''): array => ['giorno' => $day, 'fascia' => $time, 'email' => $email, 'nome' => $name];
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-09', '18:30', '', 'Ospite Prova'), 409);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-09', '18:30', self::CUSTOMER), 409);
        // Un indirizzo che non è di nessun cliente, o non ancora confermato: il modulo torna con l'errore.
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-10', '18:30', 'nessuno@example.test'), 422);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-10', '18:30', 'nuovo@example.test'), 422);

        // Il cliente ha già una prenotazione quel giorno.
        $this->fixture->book($this->fixture->user(self::CUSTOMER), '2026-12-10', '07:00');
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-10', '18:30', self::CUSTOMER), 409);

        // Passata, inesistente, la domenica, oltre la portata del pannello, valori manomessi.
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-07', '07:00', '', 'Ospite Prova'), 409);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-09', '08:00', '', 'Ospite Prova'), 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-13', '07:00', '', 'Ospite Prova'), 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2037-01-05', '07:00', '', 'Ospite Prova'), 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-13-01', '07:00', '', 'Ospite Prova'), 404);

        // Giorno chiuso e fascia tolta.
        $this->changed('/gestione/orari/settimana/', ['azione' => 'chiudi', 'giorno' => '2026-12-15', 'nota' => '']);
        $this->changed('/gestione/orari/settimana/', ['azione' => 'togli', 'giorno' => '2026-12-16', 'orario' => '12:30']);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-15', '07:00', '', 'Ospite Prova'), 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-16', '12:30', self::OTHER), 404);

        // Disdette: inesistente, già cominciata.
        $this->refused($this->owner, '/gestione/prenotazioni/999999/disdici/', [], 404);
        $started = $this->fixture->database->fetchOne("SELECT id FROM bookings WHERE slot_date = '2026-12-09' AND slot_time = '18:30' AND seat = 1")?->int('id');
        self::assertNotNull($started);
        $this->fixture->clock->moveTo('2026-12-09 18:30:00');
        $this->refused($this->owner, sprintf('/gestione/prenotazioni/%d/disdici/', $started), [], 404);

        // Il modulo da un altro sito o con il token sbagliato; un cliente sulle pagine del titolare.
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', $form('2026-12-17', '07:00', '', 'Ospite Prova'), 403, 'Il modulo è scaduto.</h1>', ['Sec-Fetch-Site' => 'cross-site']);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', [...$form('2026-12-17', '07:00', '', 'Ospite Prova'), 'csrf' => str_repeat('A', 43)], 403);
        $this->refused($this->customer, '/gestione/prenotazioni/nuova/', $form('2026-12-17', '07:00', '', 'Ospite Prova'), 404);
        $this->refused($this->customer, sprintf('/gestione/prenotazioni/%d/disdici/', $started), [], 404);
        $this->refused($this->customer, '/gestione/orari/settimana/', ['azione' => 'chiudi', 'giorno' => '2026-12-18', 'nota' => ''], 404);
        $this->refused($this->customer, '/gestione/disdette/', [], 404);
    }

    public function testEverySuccessIsIdempotentUnderASecondSubmitAndAReload(): void
    {
        // Il cliente prenota: il secondo invio porta alla stessa prenotazione, il ricarico non fa nulla.
        $id = $this->booked('2026-12-09', '18:30');
        $again = $this->repeated($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-09', 'fascia' => '18:30']);
        self::assertSame(sprintf('/account/?avviso=prenotazione-gia-tua&prenotazione=%d', $id), $again->header('Location'));
        $this->reloaded($this->customer, sprintf('/account/?avviso=prenotazione-confermata&prenotazione=%d', $id));
        self::assertSame(1, substr_count($this->customer->get('/account/')->body, '/account/prenotazioni/' . $id . '/disdici/'), 'L\'account mostra la prenotazione una volta.');
        self::assertStringContainsString('Anna Bianchi', $this->owner->get('/gestione/?giorno=2026-12-09')->body);

        // Il cliente disdice: idem.
        $sent = count($this->fixture->mailer->sent);
        self::assertSame(303, $this->customer->post(sprintf('/account/prenotazioni/%d/disdici/', $id))->status);
        self::assertSame(['Prenotazione disdetta: mercoledì 9 dicembre, ore 18:30'], $this->subjectsSince($sent));
        $again = $this->repeated($this->customer, sprintf('/account/prenotazioni/%d/disdici/', $id), []);
        self::assertSame(sprintf('/account/?avviso=prenotazione-gia-disdetta&prenotazione=%d', $id), $again->header('Location'));
        $this->reloaded($this->customer, sprintf('/account/?avviso=prenotazione-disdetta&prenotazione=%d', $id));
        self::assertStringNotContainsString('/account/prenotazioni/' . $id . '/disdici/', $this->customer->get('/account/')->body);
        self::assertStringNotContainsString('Anna Bianchi', $this->owner->get('/gestione/?giorno=2026-12-09')->body);

        // Il titolare inserisce un cliente: una conferma sola, anche al secondo invio.
        $sent = count($this->fixture->mailer->sent);
        $fields = ['giorno' => '2026-12-10', 'fascia' => '18:30', 'email' => self::OTHER, 'nome' => ''];
        $inserted = $this->owner->post('/gestione/prenotazioni/nuova/', $fields);
        self::assertSame(303, $inserted->status);
        self::assertCount($sent + 1, $this->fixture->mailer->sent);
        self::assertSame('Prenotazione confermata: giovedì 10 dicembre, ore 18:30', $this->fixture->mailer->lastTo(self::OTHER)->subject);
        $this->repeated($this->owner, '/gestione/prenotazioni/nuova/', $fields);
        $this->reloaded($this->owner, (string) $inserted->header('Location'));
        self::assertStringContainsString('Luca Verdi', $this->owner->get('/gestione/?giorno=2026-12-10')->body);

        // Una persona senza account, due volte lo stesso nome nella stessa fascia: una persona.
        $guest = ['giorno' => '2026-12-10', 'fascia' => '18:30', 'email' => '', 'nome' => 'Ospite Prova'];
        $placed = $this->owner->post('/gestione/prenotazioni/nuova/', $guest);
        self::assertSame(303, $placed->status);
        $this->repeated($this->owner, '/gestione/prenotazioni/nuova/', $guest);
        self::assertSame('1,2', $this->fixture->seats('2026-12-10', '18:30'), 'Il cliente e la persona senza account, una volta ciascuno.');

        // Il titolare disdice: un'email della palestra, una volta sola.
        $luca = $this->fixture->database->fetchOne("SELECT b.id AS id FROM bookings b JOIN users u ON u.id = b.user_id WHERE u.email = 'luca@example.test'")?->int('id');
        self::assertNotNull($luca);
        $sent = count($this->fixture->mailer->sent);
        $cancelled = $this->owner->post(sprintf('/gestione/prenotazioni/%d/disdici/', $luca));
        self::assertSame(303, $cancelled->status);
        self::assertSame(['Prenotazione disdetta dalla palestra: giovedì 10 dicembre, ore 18:30'], $this->subjectsSince($sent, self::OTHER));
        self::assertCount($sent + 1, $this->fixture->mailer->sent);
        $this->repeated($this->owner, sprintf('/gestione/prenotazioni/%d/disdici/', $luca), []);
        $this->reloaded($this->owner, (string) $cancelled->header('Location'));
        self::assertStringNotContainsString('Luca Verdi', $this->owner->get('/gestione/?giorno=2026-12-10')->body);

        // "Invia le email rimaste" senza nulla da mandare: nessuna email, nulla di scritto.
        $this->repeated($this->owner, '/gestione/disdette/', []);
    }

    /** Il cliente prenota: 303 all'account e una conferma sola. Ne dà il numero. */
    private function booked(string $day, string $time): int
    {
        $sent = count($this->fixture->mailer->sent);
        $response = $this->customer->post('/prenota/conferma/', ['giorno' => $day, 'fascia' => $time]);
        self::assertSame(303, $response->status, sprintf('La prenotazione del %s alle %s doveva riuscire.', $day, $time));
        self::assertMatchesRegularExpression('#^/account/\?avviso=prenotazione-confermata&prenotazione=\d+$#', (string) $response->header('Location'));
        self::assertCount($sent + 1, $this->fixture->mailer->sent);

        return (int) substr((string) strrchr((string) $response->header('Location'), '='), 1);
    }

    /**
     * Una modifica del titolare (orario o regole) senza prenotazioni da disdire: 303.
     *
     * @param array<string, string> $fields
     */
    private function changed(string $uri, array $fields): void
    {
        self::assertSame(303, $this->owner->post($uri, $fields)->status, sprintf('%s %s.', $uri, json_encode($fields)));
    }

    /**
     * La richiesta, rifiutata con quel codice: non scrive nulla, non manda email e non lascia errori nel log.
     *
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    private function refused(TestBrowser $browser, string $uri, array $fields, int $status, ?string $text = null, array $headers = ['Sec-Fetch-Site' => 'same-origin']): Response
    {
        $before = DatabaseSnapshot::of($this->fixture->database);
        $sent = count($this->fixture->mailer->sent);

        $response = $browser->post($uri, $fields, $headers);

        $what = sprintf('%s %s', $uri, json_encode($fields));
        self::assertSame($status, $response->status, $what);
        if ($text !== null) {
            self::assertStringContainsString($text, $response->body, $what);
        }
        self::assertSame($before->tables, DatabaseSnapshot::of($this->fixture->database)->tables, 'Un rifiuto non scrive nulla: ' . $what);
        self::assertCount($sent, $this->fixture->mailer->sent, 'Un rifiuto non manda email: ' . $what);
        self::assertSame([], $this->fixture->reporter->reported, 'Nessun errore nel log: ' . $what);

        return $response;
    }

    /**
     * Lo stesso modulo inviato di nuovo dopo un successo: 303, nulla di scritto, nessuna email.
     *
     * @param array<string, string> $fields
     */
    private function repeated(TestBrowser $browser, string $uri, array $fields): Response
    {
        return $this->refused($browser, $uri, $fields, 303);
    }

    /** La pagina dopo il redirect, ricaricata due volte: 200, nulla di scritto, nessuna email. */
    private function reloaded(TestBrowser $browser, string $location): void
    {
        $before = DatabaseSnapshot::of($this->fixture->database);
        $sent = count($this->fixture->mailer->sent);
        self::assertSame(200, $browser->get($location)->status, $location);
        self::assertSame(200, $browser->get($location)->status, $location);
        self::assertSame($before->tables, DatabaseSnapshot::of($this->fixture->database)->tables, 'Il ricarico non scrive nulla.');
        self::assertCount($sent, $this->fixture->mailer->sent, 'Il ricarico non manda email.');
    }

    /**
     * Gli oggetti delle email mandate dopo le prime $sent (a quell'indirizzo, se c'è).
     *
     * @return list<string>
     */
    private function subjectsSince(int $sent, string $email = self::CUSTOMER): array
    {
        $subjects = [];
        foreach (array_slice($this->fixture->mailer->sent, $sent) as $message) {
            if ($message->to->email === $email) {
                $subjects[] = $message->subject;
            }
        }

        return $subjects;
    }
}
