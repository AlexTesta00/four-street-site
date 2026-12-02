<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

use FourStreet\Application;
use FourStreet\Booking\BookingEmails;
use FourStreet\Booking\BookingNotifier;
use FourStreet\Booking\Schedule\ScheduleEditor;
use FourStreet\Booking\Staff\GymCancellations;
use FourStreet\Booking\Staff\GymEmailSender;
use FourStreet\Booking\Staff\StaffCancellation;
use FourStreet\Http\Response;
use FourStreet\Mail\Message;
use FourStreet\Tests\Support\AccountFixture;
use FourStreet\Tests\Support\DatabaseSnapshot;
use FourStreet\Tests\Support\TestBrowser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Le email delle prenotazioni, tutte insieme e una per una: a ogni cambio di stato esattamente quelle giuste (a chi,
 * con quale oggetto, con il perché quando è la palestra a disdire, mai con la nota interna del titolare), mai due volte
 * (doppio invio, conferma ripetuta, "Invia le email rimaste" ripetuto), mai a una persona senza account, mai dopo un
 * rifiuto. Con la posta che cade, la disdetta della palestra resta da mandare e parte una volta sola quando torna.
 *
 * L'orologio: lunedì 7 dicembre 2026 alle 08:00.
 */
#[Group('database')]
#[CoversClass(Application::class)]
#[CoversClass(BookingEmails::class)]
#[CoversClass(BookingNotifier::class)]
#[CoversClass(ScheduleEditor::class)]
#[CoversClass(StaffCancellation::class)]
#[CoversClass(GymCancellations::class)]
#[CoversClass(GymEmailSender::class)]
final class BookingEmailsTest extends TestCase
{
    private const string ANNA = 'anna@example.test';

    private const string LUCA = 'luca@example.test';

    private const string SARA = 'sara@example.test';

    private const string NOTE = 'nota interna: idraulico alle 9, non dirlo';

    private AccountFixture $fixture;

    private TestBrowser $owner;

    /** @var array<string, TestBrowser> */
    private array $customers = [];

    protected function setUp(): void
    {
        $this->fixture = new AccountFixture(now: '2026-12-07 08:00:00');
        $this->fixture->admin('titolare@example.test');
        $this->owner = $this->fixture->browser('203.0.113.9');
        self::assertSame(303, $this->fixture->logIn($this->owner, 'titolare@example.test')->status);
        foreach ([self::ANNA => 'Anna Bianchi', self::LUCA => 'Luca Verdi', self::SARA => 'Sara Neri'] as $email => $name) {
            $this->fixture->customer($email, $name);
            $browser = $this->fixture->browser('203.0.113.' . (count($this->customers) + 20));
            $this->customers[$email] = $browser;
            self::assertSame(303, $this->fixture->logIn($browser, $email)->status);
        }
    }

    public function testClosingADayWritesToEachCustomerOnceWithTheReasonAndNeverTheNote(): void
    {
        // Mercoledì 9: Anna alle 07:00, Luca alle 18:30, una persona senza account alle 18:30; Sara è prenotata giovedì.
        $this->booked(self::ANNA, '2026-12-09', '07:00');
        $this->booked(self::LUCA, '2026-12-09', '18:30');
        $this->booked(self::SARA, '2026-12-10', '18:30');
        self::assertSame(303, $this->owner->post('/gestione/prenotazioni/nuova/', ['giorno' => '2026-12-09', 'fascia' => '18:30', 'email' => '', 'nome' => 'Ospite Prova'])->status);
        $sent = count($this->fixture->mailer->sent);

        // La prima risposta chiede la conferma e non cambia nulla, né manda nulla.
        $before = DatabaseSnapshot::of($this->fixture->database);
        $asked = $this->owner->post('/gestione/orari/settimana/', ['azione' => 'chiudi', 'giorno' => '2026-12-09', 'nota' => self::NOTE]);
        self::assertSame(200, $asked->status);
        self::assertSame($before->tables, DatabaseSnapshot::of($this->fixture->database)->tables);
        self::assertCount($sent, $this->fixture->mailer->sent);
        [$action, $fields] = self::confirmation($asked);

        $confirmed = $this->owner->post($action, $fields);
        self::assertSame(303, $confirmed->status);

        $emails = array_slice($this->fixture->mailer->sent, $sent);
        self::assertSame([
            self::ANNA . ' Prenotazione disdetta dalla palestra: mercoledì 9 dicembre, ore 07:00',
            self::LUCA . ' Prenotazione disdetta dalla palestra: mercoledì 9 dicembre, ore 18:30',
        ], self::listed($emails), 'Una email per ogni cliente con l\'account, nessuna a Sara né alla persona senza account.');
        foreach ($emails as $email) {
            self::assertStringContainsString('Quel giorno la palestra resta chiusa.', $email->text);
            self::assertStringNotContainsString('idraulico', $email->text, 'La nota del titolare resta nel pannello.');
            self::assertStringNotContainsString('idraulico', (string) $email->html);
        }

        // La stessa conferma inviata di nuovo: già chiuso, nulla di scritto, nessuna email.
        $before = DatabaseSnapshot::of($this->fixture->database);
        $again = $this->owner->post($action, $fields);
        self::assertContains($again->status, [200, 303]);
        self::assertSame($before->tables, DatabaseSnapshot::of($this->fixture->database)->tables);
        self::assertCount($sent + 2, $this->fixture->mailer->sent);

        // Le disdette della palestra sono "partite" e non ripartono con "Invia le email rimaste".
        self::assertSame(303, $this->owner->post('/gestione/disdette/')->status);
        self::assertCount($sent + 2, $this->fixture->mailer->sent);
        self::assertSame(2, (int) $this->fixture->database->fetchOne("SELECT COUNT(*) AS total FROM bookings WHERE gym_email = 'sent'")?->int('total'));
    }

    public function testRemovingASlotSaysWhichSlotIsGone(): void
    {
        $this->booked(self::ANNA, '2026-12-09', '18:30');
        $this->booked(self::LUCA, '2026-12-09', '07:00');
        $sent = count($this->fixture->mailer->sent);

        $asked = $this->owner->post('/gestione/orari/settimana/', ['azione' => 'togli', 'giorno' => '2026-12-09', 'orario' => '18:30']);
        self::assertSame(200, $asked->status);
        [$action, $fields] = self::confirmation($asked);
        self::assertSame(303, $this->owner->post($action, $fields)->status);

        $emails = array_slice($this->fixture->mailer->sent, $sent);
        self::assertSame([self::ANNA . ' Prenotazione disdetta dalla palestra: mercoledì 9 dicembre, ore 18:30'], self::listed($emails), 'Solo Anna: la fascia di Luca resta.');
        self::assertStringContainsString('Quel giorno la fascia delle 18:30 non c\'è più.', ($emails[0] ?? self::fail('Nessuna email.'))->text);
    }

    public function testTheGymCancellationWaitsForTheMailAndLeavesOnceWhenItIsBack(): void
    {
        $anna = $this->booked(self::ANNA, '2026-12-09', '18:30');
        $luca = $this->booked(self::LUCA, '2026-12-09', '07:00');
        $sent = count($this->fixture->mailer->sent);

        // La posta cade: le disdette si fanno, le email restano da mandare.
        $this->fixture->mailer->failing = true;
        foreach ([$anna, $luca] as $id) {
            $cancelled = $this->owner->post(sprintf('/gestione/prenotazioni/%d/disdici/', $id));
            self::assertSame(303, $cancelled->status);
            self::assertStringContainsString('avviso=prenotazione-disdetta-senza-email', (string) $cancelled->header('Location'));
        }
        self::assertCount($sent, $this->fixture->mailer->sent);
        self::assertSame(['failed', 'failed'], $this->gymEmails([$anna, $luca]));

        // Ancora giù: "Invia le email rimaste" non ne manda nessuna e le lascia da mandare.
        self::assertSame(303, $this->owner->post('/gestione/disdette/')->status);
        self::assertCount($sent, $this->fixture->mailer->sent);
        self::assertSame(['failed', 'failed'], $this->gymEmails([$anna, $luca]));

        // La posta torna: una per disdetta, poi più nulla, anche inviando di nuovo.
        $this->fixture->mailer->failing = false;
        self::assertSame(303, $this->owner->post('/gestione/disdette/')->status);
        self::assertSame([
            self::LUCA . ' Prenotazione disdetta dalla palestra: mercoledì 9 dicembre, ore 07:00',
            self::ANNA . ' Prenotazione disdetta dalla palestra: mercoledì 9 dicembre, ore 18:30',
        ], self::listed(array_slice($this->fixture->mailer->sent, $sent)));
        self::assertSame(['sent', 'sent'], $this->gymEmails([$anna, $luca]));
        self::assertSame(303, $this->owner->post('/gestione/disdette/')->status);
        self::assertCount($sent + 2, $this->fixture->mailer->sent);
        $this->fixture->clock->travel('+1 hour');
        self::assertSame(303, $this->owner->post('/gestione/disdette/')->status);
        self::assertCount($sent + 2, $this->fixture->mailer->sent);
    }

    public function testTheCustomersOwnStepsWriteOnlyToThem(): void
    {
        // Prenota: la conferma a lei, con l'evento; disdice: la disdetta a lei. Nessun altro riceve nulla.
        $id = $this->booked(self::ANNA, '2026-12-09', '18:30');
        $confirmation = $this->fixture->mailer->lastTo(self::ANNA);
        self::assertSame('prenotazione-4street.ics', $confirmation->attachments[0]->filename ?? null);
        self::assertStringContainsString("\r\nDTSTART:20261209T173000Z\r\nDTEND:20261209T183000Z\r\n", $confirmation->attachments[0]->content ?? '');
        $sent = count($this->fixture->mailer->sent);
        self::assertSame(303, $this->customer(self::ANNA)->post(sprintf('/account/prenotazioni/%d/disdici/', $id))->status);
        self::assertSame([self::ANNA . ' Prenotazione disdetta: mercoledì 9 dicembre, ore 18:30'], self::listed(array_slice($this->fixture->mailer->sent, $sent)));

        // Con la posta giù la prenotazione riesce lo stesso, la pagina lo dice e la conferma non riparte più tardi.
        $this->fixture->mailer->failing = true;
        $response = $this->customer(self::LUCA)->post('/prenota/conferma/', ['giorno' => '2026-12-10', 'fascia' => '18:30']);
        self::assertSame(303, $response->status);
        self::assertStringContainsString('avviso=prenotazione-confermata-senza-email', (string) $response->header('Location'));
        $this->fixture->mailer->failing = false;
        $sent = count($this->fixture->mailer->sent);
        self::assertSame(303, $this->owner->post('/gestione/disdette/')->status);
        self::assertCount($sent, $this->fixture->mailer->sent, '"Invia le email rimaste" manda solo le disdette della palestra.');
    }

    /** Il cliente prenota dal sito: una conferma sola, a lui. Ne dà il numero. */
    private function booked(string $email, string $day, string $time): int
    {
        $sent = count($this->fixture->mailer->sent);
        $response = $this->customer($email)->post('/prenota/conferma/', ['giorno' => $day, 'fascia' => $time]);
        self::assertSame(303, $response->status);
        $emails = array_slice($this->fixture->mailer->sent, $sent);
        self::assertCount(1, $emails);
        $confirmation = $emails[0];
        self::assertSame($email, $confirmation->to->email);
        self::assertStringStartsWith('Prenotazione confermata: ', $confirmation->subject);

        return (int) substr((string) strrchr((string) $response->header('Location'), '='), 1);
    }

    /** Il browser del cliente, già dentro il suo account. */
    private function customer(string $email): TestBrowser
    {
        return $this->customers[$email] ?? self::fail(sprintf('Nessun cliente %s.', $email));
    }

    /**
     * Lo stato dell'email della palestra di quelle prenotazioni.
     *
     * @param list<int> $ids
     *
     * @return list<string|null>
     */
    private function gymEmails(array $ids): array
    {
        return array_map(
            fn(int $id): ?string => $this->fixture->database->fetchOne('SELECT gym_email FROM bookings WHERE id = :id', ['id' => $id])?->nullableString('gym_email'),
            $ids,
        );
    }

    /**
     * Il modulo della pagina di conferma: dove va e i suoi campi nascosti (senza il token, che aggiunge il browser).
     *
     * @return array{string, array<string, string>}
     */
    private static function confirmation(Response $page): array
    {
        self::assertSame(1, preg_match('#<form method="post" action="([^"]+)" class="fs-actions" data-submit-once>(.*?)</form>#s', $page->body, $form), 'La pagina chiede la conferma.');
        preg_match_all('#<input type="hidden" name="([^"]+)" value="([^"]*)">#', $form[2], $inputs, PREG_SET_ORDER);
        $fields = [];
        foreach ($inputs as [, $name, $value]) {
            if ($name !== 'csrf') {
                $fields[html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return [html_entity_decode($form[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $fields];
    }

    /**
     * "destinatario oggetto", nell'ordine di invio.
     *
     * @param list<Message> $emails
     *
     * @return list<string>
     */
    private static function listed(array $emails): array
    {
        return array_map(static fn(Message $email): string => $email->to->email . ' ' . $email->subject, $emails);
    }
}
