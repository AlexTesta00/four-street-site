<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

use DateTimeImmutable;
use DateTimeZone;
use FourStreet\Application;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\BookingCancellation;
use FourStreet\Booking\BookingEmails;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\SlotBooking;
use FourStreet\Booking\Staff\ScheduleBoard;
use FourStreet\Booking\Staff\StaffBooking;
use FourStreet\Booking\Staff\StaffCancellation;
use FourStreet\Http\Response;
use FourStreet\Tests\Support\AccountFixture;
use FourStreet\Tests\Support\DatabaseSnapshot;
use FourStreet\Tests\Support\SiteFixture;
use FourStreet\Tests\Support\TestBrowser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * I bordi del tempo, dalle pagine vere, con l'orologio finto spostato al secondo: la chiusura delle prenotazioni e delle
 * disdette e i giorni prenotabili un secondo prima, nell'istante esatto e un secondo dopo, per il cliente e per il
 * titolare; la fascia che comincia adesso; l'istante dell'inaugurazione; la mezzanotte, il 31 dicembre e il 29 febbraio;
 * i due cambi dell'ora (l'ora che manca e quella che si ripete) nelle pagine, nelle prenotazioni e nelle email; e il fuso
 * della macchina diverso da quello del sito. Ogni rifiuto non scrive nulla e non manda email.
 */
#[Group('database')]
#[CoversClass(Application::class)]
#[CoversClass(BookingCalendar::class)]
#[CoversClass(SlotBooking::class)]
#[CoversClass(BookingCancellation::class)]
#[CoversClass(StaffBooking::class)]
#[CoversClass(StaffCancellation::class)]
#[CoversClass(BookingEmails::class)]
#[CoversClass(ScheduleBoard::class)]
final class TimeEdgesTest extends TestCase
{
    private const string CUSTOMER = 'anna@example.test';

    private const string OTHER = 'luca@example.test';

    private const string OWNER = 'titolare@example.test';

    private AccountFixture $fixture;

    private TestBrowser $customer;

    private TestBrowser $other;

    private TestBrowser $owner;

    private string $machineTimezone;

    protected function setUp(): void
    {
        $this->machineTimezone = date_default_timezone_get();
        // Il sito di serie; ogni test lo rifà con le sue regole e il suo istante (start()).
        $this->start([], AccountFixture::NOW);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->machineTimezone);
    }

    /**
     * @return iterable<string, array{array<string, int>, string, string, int}>
     */
    public static function customerBookings(): iterable
    {
        // Mercoledì 9 dicembre 2026, fascia delle 18:30 (17:30 UTC).
        yield 'chiusura 30 minuti prima: un secondo prima' => [['booking_closes_minutes_before' => 30], '2026-12-09 17:59:59', '2026-12-09', 303];
        yield 'chiusura 30 minuti prima: l\'istante esatto' => [['booking_closes_minutes_before' => 30], '2026-12-09 18:00:00', '2026-12-09', 409];
        yield 'chiusura 30 minuti prima: un secondo dopo' => [['booking_closes_minutes_before' => 30], '2026-12-09 18:00:01', '2026-12-09', 409];
        yield 'fino all\'inizio: un secondo prima' => [[], '2026-12-09 18:29:59', '2026-12-09', 303];
        yield 'la fascia che comincia adesso' => [[], '2026-12-09 18:30:00', '2026-12-09', 409];
        yield 'la fascia cominciata da un secondo' => [[], '2026-12-09 18:30:01', '2026-12-09', 409];
        // Martedì 8 dicembre più 14 giorni: martedì 22. A mezzanotte entra mercoledì 23.
        yield 'giorni prenotabili: l\'ultimo, un secondo prima di mezzanotte' => [[], '2026-12-08 23:59:59', '2026-12-22', 303];
        yield 'giorni prenotabili: il giorno dopo l\'ultimo, un secondo prima di mezzanotte' => [[], '2026-12-08 23:59:59', '2026-12-23', 404];
        yield 'giorni prenotabili: a mezzanotte esatta entra un giorno' => [[], '2026-12-09 00:00:00', '2026-12-23', 303];
        yield 'giorni prenotabili a zero: oggi sì' => [['days_ahead' => 0], '2026-12-09 08:00:00', '2026-12-09', 303];
        yield 'giorni prenotabili a zero: domani no' => [['days_ahead' => 0], '2026-12-09 23:59:59', '2026-12-10', 404];
    }

    /**
     * @param array<string, int> $rules
     */
    #[DataProvider('customerBookings')]
    public function testTheCustomerBooksToTheSecond(array $rules, string $now, string $day, int $status): void
    {
        $this->start($rules, '2026-12-07 08:00:00');
        $this->fixture->clock->moveTo($now);

        if ($status === 303) {
            $this->booked($this->customer, $day, '18:30', self::CUSTOMER);
        } else {
            $this->refused($this->customer, '/prenota/conferma/', ['giorno' => $day, 'fascia' => '18:30'], $status);
        }
    }

    /**
     * @return iterable<string, array{int, string, int}>
     */
    public static function customerCancellations(): iterable
    {
        yield 'chiusura 120 minuti prima: un secondo prima' => [120, '2026-12-09 16:29:59', 303];
        yield 'chiusura 120 minuti prima: l\'istante esatto' => [120, '2026-12-09 16:30:00', 404];
        yield 'chiusura 120 minuti prima: un secondo dopo' => [120, '2026-12-09 16:30:01', 404];
        yield 'fino all\'inizio: un secondo prima' => [0, '2026-12-09 18:29:59', 303];
        yield 'fino all\'inizio: la fascia comincia adesso' => [0, '2026-12-09 18:30:00', 404];
    }

    #[DataProvider('customerCancellations')]
    public function testTheCustomerCancelsToTheSecond(int $closes, string $now, int $status): void
    {
        $this->start(['cancel_closes_minutes_before' => $closes], '2026-12-07 08:00:00');
        $id = $this->booked($this->customer, '2026-12-09', '18:30', self::CUSTOMER);
        $this->fixture->clock->moveTo($now);

        $uri = sprintf('/account/prenotazioni/%d/disdici/', $id);
        if ($status !== 303) {
            $this->refused($this->customer, $uri, [], $status);

            return;
        }
        $sent = count($this->fixture->mailer->sent);
        $response = $this->customer->post($uri);
        self::assertSame(303, $response->status);
        self::assertSame(sprintf('/account/?avviso=prenotazione-disdetta&prenotazione=%d', $id), $response->header('Location'));
        self::assertSame(['Prenotazione disdetta: mercoledì 9 dicembre, ore 18:30'], $this->subjectsSince($sent, self::CUSTOMER));
    }

    public function testTheOwnerHasNoDeadlineButTheStart(): void
    {
        $this->start(['booking_closes_minutes_before' => 30, 'cancel_closes_minutes_before' => 120], '2026-12-07 08:00:00');
        $id = $this->booked($this->customer, '2026-12-09', '18:30', self::CUSTOMER);

        // Oltre i giorni prenotabili dei clienti e dopo la loro chiusura: per il titolare sì, fino all'inizio.
        $this->guestBooked('2027-01-20', '18:30');
        $this->fixture->clock->moveTo('2026-12-09 18:29:59');
        $this->guestBooked('2026-12-09', '18:30');
        $sent = count($this->fixture->mailer->sent);
        $cancelled = $this->owner->post(sprintf('/gestione/prenotazioni/%d/disdici/', $id));
        self::assertSame(303, $cancelled->status);
        self::assertSame(['Prenotazione disdetta dalla palestra: mercoledì 9 dicembre, ore 18:30'], $this->subjectsSince($sent, self::CUSTOMER));

        // Alle 18:30 in punto la fascia è cominciata: niente più prenotazioni né disdette, nemmeno per il titolare.
        $this->fixture->clock->moveTo('2026-12-09 18:30:00');
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2026-12-09', 'fascia' => '18:30', 'email' => '', 'nome' => 'Ospite Tardi'], 409);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2026-12-09', 'fascia' => '18:30', 'email' => self::OTHER, 'nome' => ''], 409);
        $guest = $this->fixture->database->fetchOne("SELECT id FROM bookings WHERE slot_date = '2026-12-09' AND guest_name IS NOT NULL")?->int('id');
        self::assertNotNull($guest);
        $this->refused($this->owner, sprintf('/gestione/prenotazioni/%d/disdici/', $guest), [], 404);
        // Anche la settimana dell'orario la dice cominciata, e non la lascia togliere.
        $week = $this->owner->get('/gestione/orari/settimana/?da=2026-12-07');
        self::assertSame(200, $week->status);
        self::assertStringContainsString('<span class="fs-hours__time">18:30<span class="sr-only">, 1 prenotato, cominciata</span></span>', $week->body);
        self::assertStringNotContainsString('Togli le 18:30 di mercoledì 9 dicembre', $week->body);
        self::assertStringContainsString('Togli le 20:00 di mercoledì 9 dicembre', $week->body);
    }

    public function testTheOpeningInstant(): void
    {
        // Domenica 6 dicembre, inaugurazione alle 15:00: la fascia delle 14:00 non c'è, quella delle 15:00 sì.
        $this->start(['schedule' => [...SiteFixture::week(), 'domenica' => ['14:00', '15:00', '16:30']]], '2026-12-05 10:00:00');

        $day = $this->customer->get('/prenota/?giorno=2026-12-06');
        self::assertSame(200, $day->status);
        self::assertStringNotContainsString('<span class="sr-only">Fascia delle </span>14:00', $day->body);
        self::assertStringContainsString('<span class="sr-only">Fascia delle </span>15:00', $day->body);
        self::assertStringContainsString('<span class="sr-only">Fascia delle </span>16:30', $day->body);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-06', 'fascia' => '14:00'], 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2026-12-06', 'fascia' => '14:00', 'email' => '', 'nome' => 'Ospite Presto'], 404);

        $this->fixture->clock->moveTo('2026-12-06 14:59:59');
        $this->booked($this->customer, '2026-12-06', '15:00', self::CUSTOMER);
        $this->guestBooked('2026-12-06', '15:00');

        foreach (['2026-12-06 15:00:00', '2026-12-06 15:00:01'] as $now) {
            $this->fixture->clock->moveTo($now);
            $this->refused($this->other, '/prenota/conferma/', ['giorno' => '2026-12-06', 'fascia' => '15:00'], 409);
            $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2026-12-06', 'fascia' => '15:00', 'email' => '', 'nome' => 'Ospite Tardi'], 409);
        }
    }

    public function testFromTheLastSecondOfTheYearToTheFirstOfTheNext(): void
    {
        $this->start([], '2026-12-30 10:00:00');
        $this->fixture->clock->moveTo('2026-12-31 23:59:59');

        // Giovedì 31 dicembre più 14 giorni: giovedì 14 gennaio.
        $days = $this->customer->get('/prenota/');
        self::assertStringContainsString('giorno=2027-01-14', $days->body);
        self::assertStringNotContainsString('giorno=2027-01-15', $days->body);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-31', 'fascia' => '20:00'], 409);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2027-01-15', 'fascia' => '07:00'], 404);
        $this->booked($this->customer, '2027-01-14', '07:00', self::CUSTOMER);

        $this->fixture->clock->moveTo('2027-01-01 00:00:00');
        self::assertStringContainsString('giorno=2027-01-15', $this->customer->get('/prenota/')->body);
        $this->booked($this->customer, '2027-01-15', '07:00', self::CUSTOMER);
        $this->booked($this->customer, '2027-01-01', '07:00', self::CUSTOMER);

        $account = $this->customer->get('/account/')->body;
        $positions = array_map(static fn(string $day): int|false => strpos($account, $day), ['1 gennaio', '14 gennaio', '15 gennaio']);
        self::assertNotContains(false, $positions, 'L\'account mostra le tre prenotazioni.');
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'Le prenotazioni dell\'account sono in ordine di giorno, oltre la fine dell\'anno.');
    }

    public function testTheLeapDay(): void
    {
        $this->start([], '2028-02-20 10:00:00');

        $id = $this->booked($this->customer, '2028-02-29', '18:30', self::CUSTOMER);

        self::assertSame('2028-02-29 17:30:00', $this->startsAt($id));
        $email = $this->fixture->mailer->lastTo(self::CUSTOMER);
        self::assertSame('Prenotazione confermata: martedì 29 febbraio, ore 18:30', $email->subject);
        self::assertStringContainsString("\r\nDTSTART:20280229T173000Z\r\nDTEND:20280229T183000Z\r\n", $email->attachments[0]->content ?? '');
        $this->guestBooked('2028-02-29', '18:30');

        // Il 29 febbraio di un anno che non è bisestile non esiste.
        self::assertSame(404, $this->customer->get('/prenota/conferma/?giorno=2027-02-29&fascia=18:30')->status);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2027-02-29', 'fascia' => '18:30'], 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2029-02-29', 'fascia' => '18:30', 'email' => '', 'nome' => 'Ospite Prova'], 404);
    }

    public function testTheHourSkippedBySummerTime(): void
    {
        // Domenica 28 marzo 2027 alle 02:00 si passa alle 03:00: le 02:30 non esistono.
        $this->start(['schedule' => [...SiteFixture::week(), 'domenica' => ['00:30', '02:30', '03:30']], 'booking_closes_minutes_before' => 60], '2027-03-26 10:00:00');

        $day = $this->customer->get('/prenota/?giorno=2027-03-28');
        self::assertStringContainsString('<span class="sr-only">Fascia delle </span>00:30', $day->body);
        self::assertStringNotContainsString('<span class="sr-only">Fascia delle </span>02:30', $day->body);
        self::assertStringContainsString('<span class="sr-only">Fascia delle </span>03:30', $day->body);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2027-03-28', 'fascia' => '02:30'], 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2027-03-28', 'fascia' => '02:30', 'email' => '', 'nome' => 'Ospite Prova'], 404);

        // Le 00:30 (23:30 UTC del 27) chiudono un'ora prima: alle 23:30 del giorno prima.
        $this->fixture->clock->moveTo('2027-03-27 23:29:59');
        $early = $this->booked($this->other, '2027-03-28', '00:30', self::OTHER);
        self::assertSame('2027-03-27 23:30:00', $this->startsAt($early));
        $this->fixture->clock->moveTo('2027-03-27 23:30:00');
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2027-03-28', 'fascia' => '00:30'], 409);

        // Le 03:30 dell'ora legale (01:30 UTC) chiudono un'ora vera prima: alle 01:30 dell'ora solare, non alle "02:30".
        $this->fixture->clock->moveTo('2027-03-28 01:29:59');
        $id = $this->booked($this->customer, '2027-03-28', '03:30', self::CUSTOMER);
        self::assertSame('2027-03-28 01:30:00', $this->startsAt($id));
        $email = $this->fixture->mailer->lastTo(self::CUSTOMER);
        self::assertSame('Prenotazione confermata: domenica 28 marzo, ore 03:30', $email->subject);
        self::assertStringContainsString("\r\nDTSTART:20270328T013000Z\r\nDTEND:20270328T023000Z\r\n", $email->attachments[0]->content ?? '');
        $this->fixture->clock->moveTo('2027-03-28 01:30:00');
        $this->refused($this->other, '/prenota/conferma/', ['giorno' => '2027-03-28', 'fascia' => '03:30'], 409);
        // Il titolare fino all'inizio vero: alle 03:29:59 dell'ora legale sì, alle 03:30 no.
        $this->fixture->clock->moveTo('2027-03-28 03:29:59');
        $this->guestBooked('2027-03-28', '03:30');
        $this->fixture->clock->moveTo('2027-03-28 03:30:00');
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2027-03-28', 'fascia' => '03:30', 'email' => '', 'nome' => 'Ospite Tardi'], 409);
    }

    public function testTheHourRepeatedByWinterTime(): void
    {
        // Domenica 31 ottobre 2027 alle 03:00 si torna alle 02:00: le 02:30 capitano due volte, e la fascia è una sola,
        // con il suo istante (quello che sceglie PHP). Pagine, posti, disdette ed email contano quell'istante, mai l'ora
        // scritta: alle 02:45 della prima volta la fascia non è ancora cominciata, alle 02:15 della seconda sì (o il
        // contrario, se l'istante è il primo).
        $this->start(['schedule' => [...SiteFixture::week(), 'domenica' => ['00:30', '02:30', '03:30']]], '2027-10-29 10:00:00');
        $start = $this->fixture->slot('2027-10-31', '02:30')->startsAt;

        $day = $this->customer->get('/prenota/?giorno=2027-10-31')->body;
        $positions = array_map(static fn(string $time): int|false => strpos($day, '<span class="sr-only">Fascia delle </span>' . $time), ['00:30', '02:30', '03:30']);
        self::assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'Le fasce in ordine.');
        self::assertSame(1, substr_count($day, '<span class="sr-only">Fascia delle </span>02:30'), 'Le 02:30 sono una fascia sola.');

        $this->fixture->clock->set($start->modify('-45 minutes'));
        $id = $this->booked($this->customer, '2027-10-31', '02:30', self::CUSTOMER);
        self::assertSame($start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $this->startsAt($id));
        $email = $this->fixture->mailer->lastTo(self::CUSTOMER);
        self::assertSame('Prenotazione confermata: domenica 31 ottobre, ore 02:30', $email->subject);
        $utc = static fn(DateTimeImmutable $moment): string => $moment->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
        self::assertStringContainsString(sprintf("\r\nDTSTART:%s\r\nDTEND:%s\r\n", $utc($start), $utc($start->modify('+60 minutes'))), $email->attachments[0]->content ?? '');

        $this->fixture->clock->set($start->modify('-1 second'));
        $this->guestBooked('2027-10-31', '02:30');

        $this->fixture->clock->set($start->modify('+45 minutes'));
        $this->refused($this->other, '/prenota/conferma/', ['giorno' => '2027-10-31', 'fascia' => '02:30'], 409);
        $this->refused($this->customer, sprintf('/account/prenotazioni/%d/disdici/', $id), [], 404);
        $this->refused($this->owner, '/gestione/prenotazioni/nuova/', ['giorno' => '2027-10-31', 'fascia' => '02:30', 'email' => '', 'nome' => 'Ospite Tardi'], 409);
        $this->refused($this->owner, sprintf('/gestione/prenotazioni/%d/disdici/', $id), [], 404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function machineTimezones(): iterable
    {
        foreach (['UTC', 'America/Los_Angeles', 'Asia/Kathmandu', 'Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $timezone) {
            yield $timezone => [$timezone];
        }
    }

    #[DataProvider('machineTimezones')]
    public function testTheMachineTimezoneChangesNothing(string $timezone): void
    {
        date_default_timezone_set($timezone);
        // Lunedì 7 dicembre alle 23:59:59 di San Marino: in UTC sono le 22:59:59 dello stesso lunedì, a Kiritimati è già
        // martedì, a Pago Pago è lunedì mattina. Per il sito è lunedì sera ovunque.
        $this->start([], '2026-12-07 23:59:59');

        $days = $this->customer->get('/prenota/')->body;
        self::assertStringContainsString('giorno=2026-12-21', $days);
        self::assertStringNotContainsString('giorno=2026-12-22', $days);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-07', 'fascia' => '20:00'], 409);
        $this->refused($this->customer, '/prenota/conferma/', ['giorno' => '2026-12-22', 'fascia' => '07:00'], 404);
        $id = $this->booked($this->customer, '2026-12-21', '20:00', self::CUSTOMER);

        self::assertSame('2026-12-21 19:00:00', $this->startsAt($id));
        $email = $this->fixture->mailer->lastTo(self::CUSTOMER);
        self::assertSame('Prenotazione confermata: lunedì 21 dicembre, ore 20:00', $email->subject);
        self::assertStringContainsString("\r\nDTSTART:20261221T190000Z\r\nDTEND:20261221T200000Z\r\n", $email->attachments[0]->content ?? '');
        self::assertStringContainsString('21 dicembre', $this->customer->get('/account/')->body);
        self::assertSame(200, $this->owner->get('/gestione/?giorno=2026-12-21')->status);
        self::assertStringContainsString('20:00', $this->owner->get('/gestione/?giorno=2026-12-21')->body);
        self::assertSame($timezone, date_default_timezone_get(), 'Il sito non cambia il fuso della macchina.');
    }

    /**
     * Il sito con quelle regole, all'istante dato: un cliente che ha già un account e il titolare, tutti e due dentro.
     *
     * @param array<string, mixed> $booking
     */
    private function start(array $booking, string $now): void
    {
        $this->fixture = new AccountFixture(site: ['booking' => SiteFixture::booking($booking)], now: $now);
        $this->fixture->customer(self::CUSTOMER, 'Anna Bianchi');
        $this->fixture->customer(self::OTHER, 'Luca Verdi');
        $this->fixture->admin(self::OWNER);
        $this->customer = $this->fixture->browser('203.0.113.7');
        $this->other = $this->fixture->browser('203.0.113.8');
        $this->owner = $this->fixture->browser('203.0.113.9');
        self::assertSame(303, $this->fixture->logIn($this->customer, self::CUSTOMER)->status);
        self::assertSame(303, $this->fixture->logIn($this->other, self::OTHER)->status);
        self::assertSame(303, $this->fixture->logIn($this->owner, self::OWNER)->status);
    }

    /** Il cliente prenota: 303 all'account, una conferma sola, e la prenotazione scritta. Ne dà il numero. */
    private function booked(TestBrowser $browser, string $day, string $time, string $email): int
    {
        $sent = count($this->fixture->mailer->sent);
        $response = $browser->post('/prenota/conferma/', ['giorno' => $day, 'fascia' => $time]);
        self::assertSame(303, $response->status, sprintf('La prenotazione del %s alle %s doveva riuscire.', $day, $time));
        self::assertMatchesRegularExpression('#^/account/\?avviso=prenotazione-confermata&prenotazione=\d+$#', (string) $response->header('Location'));
        $id = (int) substr((string) strrchr((string) $response->header('Location'), '='), 1);
        $label = self::day($day);
        self::assertSame([sprintf('Prenotazione confermata: %s, ore %s', $label, $time)], $this->subjectsSince($sent, $email));
        self::assertCount($sent + 1, $this->fixture->mailer->sent, 'Una email sola, al cliente.');

        return $id;
    }

    /** Il titolare inserisce una persona senza account: 303 al giorno del pannello, nessuna email. */
    private function guestBooked(string $day, string $time): void
    {
        $sent = count($this->fixture->mailer->sent);
        $response = $this->owner->post('/gestione/prenotazioni/nuova/', ['giorno' => $day, 'fascia' => $time, 'email' => '', 'nome' => 'Ospite Prova']);
        self::assertSame(303, $response->status, sprintf('Il titolare doveva inserire la persona il %s alle %s.', $day, $time));
        self::assertStringStartsWith(sprintf('/gestione/?giorno=%s&avviso=prenotazione-inserita', $day), (string) $response->header('Location'));
        self::assertCount($sent, $this->fixture->mailer->sent, 'A una persona senza account non va nessuna email.');
    }

    /**
     * La richiesta, rifiutata con quel codice: non scrive nulla e non manda email.
     *
     * @param array<string, string> $fields
     */
    private function refused(TestBrowser $browser, string $uri, array $fields, int $status): Response
    {
        $before = DatabaseSnapshot::of($this->fixture->database);
        $sent = count($this->fixture->mailer->sent);

        $response = $browser->post($uri, $fields);

        self::assertSame($status, $response->status, sprintf('%s %s alle %s.', $uri, json_encode($fields), $this->fixture->clock->now()->format(DATE_ATOM)));
        self::assertSame($before->tables, DatabaseSnapshot::of($this->fixture->database)->tables, 'Un rifiuto non scrive nulla.');
        self::assertCount($sent, $this->fixture->mailer->sent, 'Un rifiuto non manda email.');
        self::assertSame([], $this->fixture->reporter->reported, 'Nessun errore nel log.');

        return $response;
    }

    /**
     * Gli oggetti delle email mandate a quell'indirizzo dopo le prime $sent.
     *
     * @return list<string>
     */
    private function subjectsSince(int $sent, string $email): array
    {
        $subjects = [];
        foreach (array_slice($this->fixture->mailer->sent, $sent) as $message) {
            if ($message->to->email === $email) {
                $subjects[] = $message->subject;
            }
        }

        return $subjects;
    }

    /** L'istante d'inizio della prenotazione nel database (UTC). */
    private function startsAt(int $id): string
    {
        return $this->fixture->database->fetchOne('SELECT starts_at FROM bookings WHERE id = :id', ['id' => $id])?->string('starts_at') ?? self::fail('Prenotazione non trovata.');
    }

    /** "mercoledì 9 dicembre", come negli oggetti delle email. */
    private static function day(string $value): string
    {
        $day = LocalDate::tryFrom($value) ?? self::fail($value);
        $weekdays = [1 => 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];
        $months = [1 => 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
        $calendar = $day->calendarDay();

        return sprintf('%s %d %s', $weekdays[(int) $calendar->format('N')], (int) $calendar->format('j'), $months[(int) $calendar->format('n')]);
    }
}
