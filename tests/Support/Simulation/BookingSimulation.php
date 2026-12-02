<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Simulation;

use DateTimeImmutable;
use FourStreet\Account\User;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\SlotTime;
use FourStreet\Database\UtcDateTime;
use FourStreet\Http\Response;
use FourStreet\Mail\MailNotSent;
use FourStreet\Tests\Support\AccountFixture;
use FourStreet\Tests\Support\BookingInvariants;
use FourStreet\Tests\Support\DatabaseSnapshot;
use FourStreet\Tests\Support\TestBrowser;
use FourStreet\Text\ItalianDateFormatter;
use LogicException;
use PHPUnit\Framework\Assert;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Throwable;

/**
 * Una sequenza casuale di richieste vere all'applicazione (TestBrowser), decisa da un seme: sempre la stessa per lo
 * stesso seme, su ogni macchina. Clienti che prenotano e disdicono (anche due volte lo stesso modulo, anche le
 * prenotazioni degli altri), il titolare che inserisce persone con e senza account, disdice, cambia l'orario (un giorno,
 * la settimana tipo, le chiusure, la copia della settimana, con la conferma subito, più tardi o mai), cambia le regole
 * e manda le email rimaste; la posta che cade e torna; l'orologio che avanza di minuti, di ore, di giorni, fino all'inizio
 * esatto di una fascia, alla chiusura delle prenotazioni o alla mezzanotte, un secondo prima o dopo.
 *
 * Dopo ogni passo valgono:
 * - la risposta che la simulazione si aspettava, decisa prima di mandare la richiesta (Oracle), e mai una 500;
 * - tutte le regole del database (BookingInvariants);
 * - le email giuste, una sola volta, e nessun'altra (MailLedger); nel log solo le email non partite;
 * - una richiesta rifiutata non ha scritto nulla;
 * - i numeri delle pagine (le fasce di /prenota/ e della landing, l'account, il giorno e il mese del pannello)
 *   coincidono con le righe (PageReader), su una pagina scelta a caso a ogni passo.
 *
 * Al primo errore il messaggio dice il seme, il passo, i passi fatti e il comando per rifarli.
 */
final class BookingSimulation
{
    /** I clienti della sequenza. */
    private const array NAMES = ['Anna Bianchi', 'Luca Verdi', 'Sara Neri', 'Marco Gialli', 'Giulia Rossi', 'Paolo Blu', 'Elena Viola', 'Davide Grigi'];

    /** Le persone senza account che il titolare inserisce: poche, così lo stesso nome torna. */
    private const array GUESTS = ['Ospite Uno', 'Ospite Due', 'Ospite Tre'];

    /** Orari che l'orario di solito non ha, o che si sovrappongono, o che il cambio dell'ora salta. */
    private const array ODD_TIMES = ['06:00', '08:00', '10:00', '15:00', '19:00', '21:30', '23:30', '02:30', '00:00'];

    /** Dove comincia l'orologio: prima dell'inaugurazione, un secondo prima, fine anno, i due cambi dell'ora, il 29 febbraio. */
    private const array STARTS = [
        '2026-11-25 08:00:00',
        '2026-12-06 14:59:59',
        '2026-12-07 06:59:59',
        '2026-12-30 21:00:00',
        '2027-03-26 10:00:00',
        '2027-10-29 10:00:00',
        '2028-02-26 10:00:00',
    ];

    /** Le scelte di "fino a quando" del pannello (SettingsForm::DEADLINES), le più utili qui. */
    private const array DEADLINES = [0, 15, 30, 60, 120, 1440];

    /** Il tempo simulato si ferma qui, dall'inizio: le sessioni dei clienti restano valide. */
    private const int MAX_DAYS = 24;

    private readonly Randomizer $random;

    private readonly AccountFixture $fixture;

    private readonly User $admin;

    private readonly TestBrowser $owner;

    /** @var non-empty-list<array{user: User, browser: TestBrowser}> */
    private readonly array $customers;

    private readonly ThrottleModel $throttle;

    private readonly ItalianDateFormatter $dates;

    private readonly DateTimeImmutable $start;

    /** @var list<string> */
    private array $log = [];

    /** @var list<array{action: string, fields: array<string, string>}> le conferme lasciate aperte dal titolare */
    private array $confirmations = [];

    private bool $mailUp = true;

    private int $notes = 0;

    /** @var array{LocalDate, SlotTime}|null la fascia contesa, finché non comincia */
    private ?array $hot = null;

    /**
     * Prepara il sito della sequenza: l'orologio al suo inizio, il titolare e i clienti con l'accesso fatto.
     */
    public function __construct(
        private readonly int $seed,
        private readonly int $steps,
    ) {
        $this->random = new Randomizer(new Xoshiro256StarStar($seed));
        $this->throttle = new ThrottleModel();
        $this->dates = new ItalianDateFormatter();
        $start = $this->pick(self::STARTS);
        $this->fixture = new AccountFixture(now: $start);
        $this->start = $this->fixture->clock->now();
        $this->admin = $this->fixture->admin();
        $this->owner = $this->fixture->browser('203.0.113.1');
        $this->fixture->logIn($this->owner, $this->admin->email->value);
        $customers = [];
        foreach (self::NAMES as $index => $name) {
            $email = sprintf('cliente%d@example.test', $index + 1);
            $user = $this->fixture->customer($email, $name);
            $browser = $this->fixture->browser(sprintf('198.51.100.%d', $index + 1));
            $this->fixture->logIn($browser, $email);
            $customers[] = ['user' => $user, 'browser' => $browser];
        }
        $this->customers = $customers;
        $this->fixture->mailer->sent = [];
        $this->log[] = sprintf('Inizio: %s, %d clienti.', $start, count($customers));
    }

    public function run(): void
    {
        for ($step = 1; $step <= $this->steps; ++$step) {
            $ledger = MailLedger::of($this->fixture->database);
            $sent = count($this->fixture->mailer->sent);
            $mailUp = $this->mailUp;
            $at = $this->now()->format('Y-m-d H:i:s');
            try {
                $this->log[] = sprintf('%3d. %s %s', $step, $at, $this->act());
                $this->check($ledger, $sent, $mailUp);
            } catch (Throwable $error) {
                Assert::fail($this->report($step, $error));
            }
        }
    }

    /** Un passo a caso; dice che cosa ha fatto. */
    private function act(): string
    {
        $roll = $this->random->getInt(1, 100);

        return match (true) {
            $roll <= 28 => $this->customerBooks(),
            $roll <= 38 => $this->customerCancels(),
            $roll <= 47 => $this->ownerBooks(),
            $roll <= 53 => $this->ownerCancels(),
            $roll <= 66 => $this->ownerChangesTheSchedule(),
            $roll <= 69 => $this->ownerConfirmsLater(),
            $roll <= 72 => $this->ownerChangesTheRules(),
            $roll <= 75 => $this->ownerSendsTheRemainingEmails(),
            $roll <= 78 => $this->mailGoesUpOrDown(),
            default => $this->timePasses(),
        };
    }

    private function customerBooks(): string
    {
        ['user' => $user, 'browser' => $browser] = $this->customer();
        [$date, $time] = $this->hotSlot() ?? [null, null];
        if ($date === null || $time === null || $this->random->getInt(1, 100) > 60) {
            $date = $this->day(-1, $this->calendar()->rules()->daysAhead + 1);
            $time = $this->time($date);
        }
        $twice = $this->random->getInt(1, 5) === 1;
        $outcomes = [];

        for ($send = 1; $send <= ($twice ? 2 : 1); ++$send) {
            $oracle = $this->oracle();
            // Con le prenotazioni spente la pagina "presto" risponde prima che il tentativo si conti.
            $within = !$oracle->online() || $this->throttle->hit('cliente-' . $user->id, 12, 900, $this->now());
            $expected = $oracle->customerBooking($user, $date, $time, $within);
            $before = DatabaseSnapshot::of($this->fixture->database);
            $response = $this->request($browser, 'POST', '/prenota/conferma/', ['giorno' => $date->value, 'fascia' => $time->value]);
            $outcomes[] = $expected;

            $status = match ($expected) {
                'Off' => 503,
                'Throttled' => 429,
                'NotFound' => 404,
                'Booked', 'AlreadyYours' => 303,
                default => 409,
            };
            Assert::assertSame($status, $response->status, sprintf('La prenotazione di %s il %s alle %s doveva finire "%s".', $user->email->value, $date, $time, $expected));
            if ($expected === 'Booked') {
                $id = $this->bookingFrom($response, '#^/account/\?avviso=prenotazione-confermata' . ($this->mailUp ? '' : '-senza-email') . '&prenotazione=(\d+)$#');
                $this->assertBooking($id, $user->id, null, $date, $time, 'customer');
                $this->maybeReload($browser, $response);
            } elseif ($expected === 'AlreadyYours') {
                $id = $this->bookingFrom($response, '#^/account/\?avviso=prenotazione-gia-tua&prenotazione=(\d+)$#');
                $this->assertBooking($id, $user->id, null, $date, $time, null);
                $this->assertUnchanged($before, 'Lo stesso modulo inviato di nuovo non scrive nulla.');
            } else {
                $this->assertUnchanged($before, 'Una prenotazione rifiutata non scrive nulla.');
            }
        }

        return sprintf('%s prenota %s %s: %s', $user->email->value, $date, $time, implode(', ', $outcomes));
    }

    private function customerCancels(): string
    {
        ['user' => $user, 'browser' => $browser] = $this->customer();
        $id = $this->bookingId($this->random->getInt(1, 100) <= 65 ? $user->id : null);
        $twice = $this->random->getInt(1, 5) === 1;
        $outcomes = [];

        for ($send = 1; $send <= ($twice ? 2 : 1); ++$send) {
            $within = $this->throttle->hit('cliente-' . $user->id, 12, 900, $this->now());
            $expected = $this->oracle()->customerCancellation($user, $id, $within);
            $cancellable = $this->oracle()->customerCancellation($user, $id, true) === 'Cancelled';
            $before = DatabaseSnapshot::of($this->fixture->database);
            $response = $this->request($browser, 'POST', sprintf('/account/prenotazioni/%d/disdici/', $id));
            $outcomes[] = $expected;

            $status = match ($expected) {
                'Throttled' => $cancellable ? 429 : 404,
                'Cancelled', 'AlreadyCancelled' => 303,
                default => 404,
            };
            Assert::assertSame($status, $response->status, sprintf('La disdetta %d di %s doveva finire "%s".', $id, $user->email->value, $expected));
            if ($expected === 'Cancelled') {
                Assert::assertSame(sprintf('/account/?avviso=prenotazione-disdetta%s&prenotazione=%d', $this->mailUp ? '' : '-senza-email', $id), $response->header('Location'));
                $this->assertCancelled($id, 'customer');
                $this->maybeReload($browser, $response);
            } else {
                if ($expected === 'AlreadyCancelled') {
                    Assert::assertSame(sprintf('/account/?avviso=prenotazione-gia-disdetta&prenotazione=%d', $id), $response->header('Location'));
                }
                $this->assertUnchanged($before, 'Una disdetta rifiutata o ripetuta non scrive nulla.');
            }
        }

        return sprintf('%s disdice %d: %s', $user->email->value, $id, implode(', ', $outcomes));
    }

    private function ownerBooks(): string
    {
        [$date, $time] = $this->hotSlot() ?? [null, null];
        if ($date === null || $time === null || $this->random->getInt(1, 100) > 60) {
            $date = $this->day(-1, 20);
            $time = $this->time($date);
        }
        $roll = $this->random->getInt(1, 10);
        $guest = $roll <= 5 ? $this->pick(self::GUESTS) : null;
        $customer = $guest === null && $roll < 10 ? $this->customer()['user'] : null;
        $fields = ['giorno' => $date->value, 'fascia' => $time->value, ...match (true) {
            $guest !== null => ['nome' => $guest],
            $customer !== null => ['email' => $customer->email->value],
            default => ['email' => 'nessuno@example.test'],
        }];
        $twice = $this->random->getInt(1, 5) === 1;
        $outcomes = [];

        for ($send = 1; $send <= ($twice ? 2 : 1); ++$send) {
            $within = $this->throttle->hit('titolare', 60, 900, $this->now());
            $expected = $this->oracle()->staffBooking($customer, $guest, $date, $time, $within);
            $before = DatabaseSnapshot::of($this->fixture->database);
            $response = $this->request($this->owner, 'POST', '/gestione/prenotazioni/nuova/', $fields);
            $outcomes[] = $expected;

            $status = match ($expected) {
                'Throttled' => 429,
                'NotFound' => 404,
                'Booked', 'AlreadyYours' => 303,
                // Il modulo con l'errore sul campo torna solo se nella fascia c'è ancora posto; piena, la sua pagina (409).
                'UnknownCustomer' => $this->taken($date, $time) >= $this->calendar()->rules()->capacity ? 409 : 422,
                default => 409,
            };
            Assert::assertSame($status, $response->status, sprintf('Il titolare che prenota %s il %s alle %s doveva finire "%s".', $guest ?? $customer?->email->value ?? 'un indirizzo sconosciuto', $date, $time, $expected));
            if ($expected === 'Booked') {
                $id = $this->bookingFrom($response, '#^/gestione/\?giorno=' . $date->value . '&avviso=prenotazione-inserita(?:-senza-email)?&prenotazione=(\d+)$#');
                $this->assertBooking($id, $customer?->id, $guest, $date, $time, 'admin');
            } else {
                $this->assertUnchanged($before, 'Una prenotazione del titolare rifiutata o ripetuta non scrive nulla.');
            }
        }

        return sprintf('il titolare prenota %s il %s alle %s: %s', $guest ?? $customer?->email->value ?? 'nessuno@example.test', $date, $time, implode(', ', $outcomes));
    }

    private function ownerCancels(): string
    {
        $id = $this->bookingId(null);
        $twice = $this->random->getInt(1, 5) === 1;
        $outcomes = [];

        for ($send = 1; $send <= ($twice ? 2 : 1); ++$send) {
            $within = $this->throttle->hit('titolare', 60, 900, $this->now());
            $expected = $this->oracle()->staffCancellation($id, $within);
            $cancellable = $this->oracle()->staffCancellation($id, true) === 'Cancelled';
            $before = DatabaseSnapshot::of($this->fixture->database);
            $response = $this->request($this->owner, 'POST', sprintf('/gestione/prenotazioni/%d/disdici/', $id));
            $outcomes[] = $expected;

            $status = match ($expected) {
                'Throttled' => $cancellable ? 429 : 404,
                'Cancelled', 'AlreadyCancelled' => 303,
                default => 404,
            };
            Assert::assertSame($status, $response->status, sprintf('La disdetta %d del titolare doveva finire "%s".', $id, $expected));
            if ($expected === 'Cancelled') {
                $this->assertCancelled($id, 'admin');
            } else {
                $this->assertUnchanged($before, 'Una disdetta del titolare rifiutata o ripetuta non scrive nulla.');
            }
        }

        return sprintf('il titolare disdice %d: %s', $id, implode(', ', $outcomes));
    }

    private function ownerChangesTheSchedule(): string
    {
        // Spesso il giorno della fascia contesa: lì ci sono prenotazioni da confermare e disdire.
        $hot = $this->hotSlot();
        $date = $hot !== null && $this->random->getInt(1, 100) <= 60 ? $hot[0] : $this->day(-2, 16);
        $monday = $date->addDays(1 - $date->weekday()->value);
        $note = $this->random->getInt(1, 2) === 1 ? '' : sprintf('nota-segreta-%d', ++$this->notes);
        $times = $this->calendar()->plan($date)->times;
        $existing = $times === [] ? $this->time($date) : $this->pick($times);
        $weekday = (string) $this->random->getInt(1, 7);
        [$uri, $fields, $what] = match ($this->random->getInt(1, 9)) {
            1 => ['/gestione/orari/settimana/', ['azione' => 'aggiungi', 'giorno' => $date->value, 'orario' => $this->pick(self::ODD_TIMES)], $date->value],
            2, 3 => ['/gestione/orari/settimana/', ['azione' => 'togli', 'giorno' => $date->value, 'orario' => $existing->value], $date->value],
            4 => ['/gestione/orari/settimana/', ['azione' => 'chiudi', 'giorno' => $date->value, 'nota' => $note], $date->value],
            5 => ['/gestione/orari/settimana/', ['azione' => $this->random->getInt(1, 2) === 1 ? 'riapri' : 'settimana-tipo', 'giorno' => $date->value], $date->value],
            6 => ['/gestione/orari/settimana/', ['azione' => 'copia', 'da' => $monday->value], $monday->value],
            7 => ['/gestione/orari/', ['azione' => $this->random->getInt(1, 2) === 1 ? 'aggiungi' : 'togli', 'giorno-settimana' => $weekday, 'orario' => $this->random->getInt(1, 2) === 1 ? $existing->value : $this->pick(self::ODD_TIMES)], 'settimana tipo, giorno ' . $weekday],
            8 => ['/gestione/chiusure/', ['azione' => 'chiudi', 'da' => $date->value, 'a' => $date->addDays($this->random->getInt(0, 2))->value, 'nota' => $note], $date->value],
            default => ['/gestione/chiusure/', ['azione' => 'riapri', 'da' => $date->value, 'a' => $date->addDays($this->random->getInt(0, 2))->value], $date->value],
        };

        return sprintf('il titolare %s %s: %s', $fields['azione'], $what, $this->submitChange($uri, $fields, ''));
    }

    /** Una conferma lasciata aperta da un passo di prima: ora il titolare la invia (le prenotazioni possono essere cambiate). */
    private function ownerConfirmsLater(): string
    {
        if ($this->confirmations === []) {
            return $this->ownerChangesTheSchedule();
        }
        $index = $this->random->getInt(0, count($this->confirmations) - 1);
        ['action' => $action, 'fields' => $fields] = array_splice($this->confirmations, $index, 1)[0] ?? throw new LogicException('Nessuna conferma.');

        return sprintf('il titolare conferma più tardi %s %s', $fields['azione'] ?? '', $this->submitChange($action, $fields, $fields['prenotazioni'] ?? ''));
    }

    /**
     * Manda una modifica dell'orario; se chiede la conferma, a volte conferma subito, a volte la lascia per dopo.
     *
     * @param array<string, string> $fields
     */
    private function submitChange(string $uri, array $fields, string $confirmed): string
    {
        $within = $this->throttle->hit('titolare-orari', 150, 900, $this->now());
        $before = DatabaseSnapshot::of($this->fixture->database);
        $active = $this->activeIds();
        $response = $this->request($this->owner, 'POST', $uri, $fields);

        if (!$within) {
            Assert::assertSame(429, $response->status, 'Troppe modifiche: il limite.');
            $this->assertUnchanged($before, 'Una modifica fermata dal limite non scrive nulla.');

            return 'troppe modifiche';
        }
        if ($response->status === 200 && preg_match('#<form method="post" action="([^"]+)" class="fs-actions" data-submit-once>(.*?)</form>#s', $response->body, $form) === 1) {
            $this->assertUnchanged($before, 'La pagina di conferma non cambia nulla.');
            preg_match_all('#<input type="hidden" name="([^"]+)" value="([^"]*)">#', $form[2], $inputs, PREG_SET_ORDER);
            $hidden = [];
            foreach ($inputs as [, $name, $value]) {
                if ($name !== 'csrf') {
                    $hidden[html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
            $action = html_entity_decode($form[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $choice = $this->random->getInt(1, 10);
            if ($choice <= 6) {
                return 'chiede conferma, conferma: ' . $this->submitChange($action, $hidden, $hidden['prenotazioni'] ?? '');
            }
            if ($choice <= 9) {
                $this->confirmations[] = ['action' => $action, 'fields' => $hidden];

                return 'chiede conferma, per dopo';
            }

            return 'chiede conferma, lasciata';
        }

        Assert::assertContains($response->status, [303, 422], sprintf('Una modifica dell\'orario risponde 303, 422 o con la conferma, non %d.', $response->status));
        if ($response->status === 422) {
            $this->assertUnchanged($before, 'Una modifica rifiutata non scrive nulla.');

            return 'rifiutata';
        }

        // Disdette solo le prenotazioni che il titolare ha visto e confermato.
        $seen = $confirmed === '' ? [] : array_map(intval(...), explode(',', $confirmed));
        $cancelled = array_values(array_diff($active, $this->activeIds()));
        Assert::assertSame([], array_values(array_diff($cancelled, $seen)), sprintf('La modifica ha disdetto prenotazioni che il titolare non ha confermato (%s).', implode(', ', $cancelled)));

        return $cancelled === [] ? 'fatta' : 'fatta, disdette ' . implode(', ', $cancelled);
    }

    private function ownerChangesTheRules(): string
    {
        $rules = [
            'prenotazioni' => $this->random->getInt(1, 12) === 1 ? 'spente' : 'accese',
            'giorni-prenotabili' => (string) $this->random->getInt(0, 14),
            'chiusura-prenotazioni' => (string) $this->pick(self::DEADLINES),
            'chiusura-disdette' => (string) $this->pick(self::DEADLINES),
            'prenotazioni-future' => (string) $this->random->getInt(1, 6),
        ];
        $within = $this->throttle->hit('titolare-orari', 150, 900, $this->now());
        $response = $this->request($this->owner, 'POST', '/gestione/impostazioni/', $rules);
        if (!$within) {
            Assert::assertSame(429, $response->status);

            return 'regole: troppe modifiche';
        }
        Assert::assertSame(303, $response->status, 'Le regole si salvano.');
        $saved = $this->calendar()->rules();
        Assert::assertSame(
            [$rules['prenotazioni'] === 'accese', (int) $rules['giorni-prenotabili'], (int) $rules['chiusura-prenotazioni'], (int) $rules['chiusura-disdette'], (int) $rules['prenotazioni-future']],
            [$saved->online, $saved->daysAhead, $saved->bookingClosesMinutesBefore, $saved->cancelClosesMinutesBefore, $saved->maxUpcoming],
        );

        return 'regole ' . implode(' ', $rules);
    }

    private function ownerSendsTheRemainingEmails(): string
    {
        $within = $this->throttle->hit('titolare-orari', 150, 900, $this->now());
        $before = $this->pendingEmails();
        $response = $this->request($this->owner, 'POST', '/gestione/disdette/');
        Assert::assertSame($within ? 303 : 429, $response->status);

        return sprintf('il titolare manda le email rimaste (%d da mandare)', $before);
    }

    private function mailGoesUpOrDown(): string
    {
        $this->mailUp = !$this->mailUp;
        $this->fixture->mailer->failing = !$this->mailUp;

        return $this->mailUp ? 'la posta torna' : 'la posta cade';
    }

    private function timePasses(): string
    {
        $now = $this->now();
        $limit = $this->start->modify(sprintf('+%d days', self::MAX_DAYS));
        $next = $this->nextStart();
        $rules = $this->calendar()->rules();
        $target = match ($this->random->getInt(1, 9)) {
            1 => $now->modify(sprintf('+%d minutes', $this->random->getInt(1, 90))),
            2 => $now->modify(sprintf('+%d hours', $this->random->getInt(1, 20))),
            3 => $now->modify('+1 day'),
            4 => $next,
            5 => $next?->modify('-1 second'),
            6 => $next?->modify(sprintf('-%d minutes', $rules->bookingClosesMinutesBefore)),
            7 => $next?->modify(sprintf('-%d minutes -1 second', $rules->cancelClosesMinutesBefore)),
            8 => $now->setTimezone($this->fixture->site->timezone)->modify('tomorrow')->modify('-1 second'),
            default => $now->setTimezone($this->fixture->site->timezone)->modify('tomorrow'),
        };
        if ($target === null || $target <= $now) {
            $target = $now->modify('+1 minute');
        }
        if ($target > $limit) {
            $target = $now->modify('+1 minute');
        }
        // L'istante esatto, non l'ora scritta: nell'ora che il ritorno all'ora solare ripete, le 02:30 sono due.
        $this->fixture->clock->set($target);

        return 'l\'orologio va a ' . $this->now()->format('Y-m-d H:i:s');
    }

    /** Dopo ogni passo: il log, le regole del database, le email, una pagina. */
    private function check(MailLedger $before, int $sent, bool $mailUp): void
    {
        foreach ($this->fixture->reporter->reported as $error) {
            Assert::assertTrue($error instanceof MailNotSent && !$mailUp, 'Nel log solo le email non partite, a posta giù: ' . $error::class . ': ' . $error->getMessage());
        }
        $this->fixture->reporter->reported = [];

        Assert::assertSame([], (new BookingInvariants($this->fixture->database, $this->fixture->site))->violations($this->now()), 'Le regole del database.');

        $after = MailLedger::of($this->fixture->database);
        $messages = array_slice($this->fixture->mailer->sent, $sent);
        Assert::assertSame($after->expectedSince($before, $mailUp, $this->dates), MailLedger::actual($messages), 'Le email del passo: quelle giuste, una volta sola.');
        Assert::assertSame([], $after->problems($messages));

        $this->checkAPage();
    }

    /** Una pagina a caso: i suoi numeri sono quelli del database. */
    private function checkAPage(): void
    {
        $calendar = $this->calendar();
        $now = $this->now();
        switch ($this->random->getInt(1, 5)) {
            case 1:
                ['user' => $user, 'browser' => $browser] = $this->customer();
                $page = $this->request($browser, 'GET', '/prenota/?giorno=' . $this->day(0, 14)->value);
                if ($page->status === 503) {
                    Assert::assertFalse($calendar->rules()->online);

                    return;
                }
                Assert::assertSame(200, $page->status);
                $shown = PageReader::bookingDay($page->body);
                if ($shown['day'] === null) {
                    return;
                }
                $day = self::date($shown['day']);
                Assert::assertSame($this->counts($day, $calendar), $shown['slots'], 'I posti presi di /prenota/ il ' . $day);
                Assert::assertSame($this->mine($user, $day), $shown['mine'], 'La fascia del cliente su /prenota/ il ' . $day);

                return;

            case 2:
                $page = $this->request($this->customer()['browser'], 'GET', '/');
                Assert::assertSame(200, $page->status);
                $shown = PageReader::landing($page->body);
                if ($shown['day'] !== null) {
                    Assert::assertSame($this->counts(self::date($shown['day']), $calendar), $shown['slots'], 'I posti presi della landing il ' . $shown['day']);
                }

                return;

            case 3:
                ['user' => $user, 'browser' => $browser] = $this->customer();
                $page = $this->request($browser, 'GET', '/account/');
                Assert::assertSame(200, $page->status);
                Assert::assertSame($this->agenda($user, $calendar, $now), PageReader::agenda($page->body), 'Le prenotazioni dell\'account di ' . $user->email->value);

                return;

            case 4:
                $day = $this->day(-1, 16);
                $page = $this->request($this->owner, 'GET', '/gestione/?giorno=' . $day->value);
                Assert::assertSame(200, $page->status);
                Assert::assertSame($this->roster($day, $calendar), PageReader::roster($page->body), 'Il giorno del pannello ' . $day);

                return;

            default:
                $day = $this->day(-1, 16);
                $page = $this->request($this->owner, 'GET', '/gestione/calendario/?mese=' . substr($day->value, 0, 7));
                Assert::assertSame(200, $page->status);
                foreach (PageReader::month($page->body) as $date => $shown) {
                    $booked = $this->count('SELECT COUNT(*) AS total FROM bookings WHERE slot_date = :d AND active = 1', ['d' => $date]);
                    if ($shown['closed']) {
                        Assert::assertSame($booked, $shown['outside'], 'Il giorno chiuso ' . $date . ' nel mese: le prenotazioni rimaste fuori dall\'orario.');
                    } else {
                        Assert::assertSame($booked, $shown['booked'], 'Le persone del ' . $date . ' nel mese.');
                    }
                }

                return;
        }
    }

    /**
     * Una richiesta, mai con un errore.
     *
     * @param array<string, string> $fields
     */
    private function request(TestBrowser $browser, string $method, string $uri, array $fields = []): Response
    {
        $response = $method === 'GET' ? $browser->get($uri) : $browser->post($uri, $fields);
        Assert::assertNotSame(500, $response->status, sprintf('%s %s rispose 500.', $method, $uri));
        Assert::assertLessThan(500, $response->status === 503 ? 0 : $response->status, sprintf('%s %s rispose %d.', $method, $uri, $response->status));

        return $response;
    }

    /** Dopo un 303, a volte si ricarica la pagina dell'avviso: si legge soltanto. */
    private function maybeReload(TestBrowser $browser, Response $response): void
    {
        if ($this->random->getInt(1, 3) === 1) {
            $before = DatabaseSnapshot::of($this->fixture->database);
            $sent = count($this->fixture->mailer->sent);
            Assert::assertSame(200, $browser->follow($response)->status);
            $this->assertUnchanged($before, 'Ricaricare la pagina dopo il redirect non scrive nulla.');
            Assert::assertCount($sent, $this->fixture->mailer->sent, 'Ricaricare non manda email.');
        }
    }

    /** Il numero della prenotazione nel redirect, che deve essere scritto così ($pattern, con il numero fra parentesi). */
    private function bookingFrom(Response $response, string $pattern): int
    {
        $location = (string) $response->header('Location');
        $id = preg_match($pattern, $location, $match) === 1 ? ($match[1] ?? null) : null;

        return $id === null ? Assert::fail(sprintf('Il redirect "%s" non è "%s".', $location, $pattern)) : (int) $id;
    }

    /**
     * La prenotazione è per quella persona e quella fascia, attiva; se è appena nata ($createdBy), scritta adesso da chi
     * l'ha chiesta.
     */
    private function assertBooking(int $id, ?int $user, ?string $guest, LocalDate $date, SlotTime $time, ?string $createdBy): void
    {
        $row = $this->fixture->database->fetchOne('SELECT user_id, guest_name, slot_date, slot_time, active, created_by, created_at FROM bookings WHERE id = :id', ['id' => $id]);
        Assert::assertNotNull($row, 'La prenotazione ' . $id . ' non c\'è.');
        Assert::assertSame(
            [$user, $guest, $date->value, $time->value, 1],
            [$row->nullableInt('user_id'), $row->nullableString('guest_name'), $row->string('slot_date'), $row->string('slot_time'), $row->nullableInt('active')],
            'La prenotazione ' . $id . ' è per la persona e la fascia chieste, attiva.',
        );
        if ($createdBy !== null) {
            Assert::assertSame([$createdBy, UtcDateTime::format($this->now())], [$row->string('created_by'), $row->string('created_at')], 'La prenotazione ' . $id . ' è appena nata, da chi l\'ha chiesta.');
        }
    }

    private function assertCancelled(int $id, string $by): void
    {
        $row = $this->fixture->database->fetchOne('SELECT active, cancelled_by, cancelled_at FROM bookings WHERE id = :id', ['id' => $id]);
        Assert::assertNotNull($row);
        Assert::assertSame([null, $by, UtcDateTime::format($this->now())], [$row->nullableInt('active'), $row->nullableString('cancelled_by'), $row->nullableString('cancelled_at')], 'La prenotazione ' . $id . ' è disdetta adesso, da chi l\'ha chiesto.');
    }

    private function assertUnchanged(DatabaseSnapshot $before, string $message): void
    {
        Assert::assertSame($before->tables, DatabaseSnapshot::of($this->fixture->database)->tables, $message);
    }

    /**
     * I posti presi di ogni fascia di quel giorno, come devono apparire sulle pagine dei clienti.
     *
     * @return array<string, int>
     */
    private function counts(LocalDate $day, BookingCalendar $calendar): array
    {
        $counts = [];
        foreach ($calendar->slotsOn($day) as $slot) {
            $counts[$slot->time->value] = min($calendar->rules()->capacity, $this->count(
                'SELECT COUNT(*) AS total FROM bookings WHERE slot_date = :d AND slot_time = :t AND active = 1',
                ['d' => $day->value, 't' => $slot->time->value],
            ));
        }

        return $counts;
    }

    /**
     * La fascia del cliente in quel giorno, se è fra quelle dell'orario.
     *
     * @return list<string>
     */
    private function mine(User $user, LocalDate $day): array
    {
        $row = $this->fixture->database->fetchOne('SELECT slot_time FROM bookings WHERE user_id = :u AND slot_date = :d AND active = 1', ['u' => $user->id, 'd' => $day->value]);
        if ($row === null || $this->calendar()->slot($day, self::slotTime($row->string('slot_time'))) === null) {
            return [];
        }

        return [$row->string('slot_time')];
    }

    /**
     * Le prenotazioni dell'account come devono apparire: attive, non ancora finite, dalla prima.
     *
     * @return list<string>
     */
    private function agenda(User $user, BookingCalendar $calendar, DateTimeImmutable $now): array
    {
        $entries = [];
        foreach ($this->fixture->database->fetchAll(
            'SELECT slot_date, starts_at, seat FROM bookings WHERE user_id = :u AND active = 1 ORDER BY starts_at, id',
            ['u' => $user->id],
        ) as $row) {
            $start = $calendar->local($row->dateTime('starts_at'));
            $end = $calendar->endOf($start);
            if ($end <= $now) {
                continue;
            }
            $day = self::date($row->string('slot_date'));
            $entries[] = sprintf('%s, dalle %s alle %s · posto %d', ucfirst($this->dates->format($day->calendarDay(), withYear: false, capitalize: false)), $start->format('H:i'), $end->format('H:i'), $row->int('seat'));
        }

        return $entries;
    }

    /**
     * Le persone di ogni fascia del giorno del pannello: quelle dell'orario e quelle rimaste fuori.
     *
     * @return array<string, int>
     */
    private function roster(LocalDate $day, BookingCalendar $calendar): array
    {
        $counts = [];
        foreach ($calendar->slotsOn($day) as $slot) {
            $counts[$slot->time->value] = 0;
        }
        foreach ($this->fixture->database->fetchAll('SELECT slot_time FROM bookings WHERE slot_date = :d AND active = 1', ['d' => $day->value]) as $row) {
            $time = $row->string('slot_time');
            $counts[$time] = ($counts[$time] ?? 0) + 1;
        }
        ksort($counts, SORT_STRING);

        return $counts;
    }

    /** L'inizio della prossima fascia con una prenotazione attiva, oppure null. */
    private function nextStart(): ?DateTimeImmutable
    {
        $row = $this->fixture->database->fetchOne(
            'SELECT starts_at FROM bookings WHERE active = 1 AND starts_at > :now ORDER BY starts_at LIMIT 1',
            ['now' => UtcDateTime::format($this->now())],
        );

        return $row?->dateTime('starts_at');
    }

    /** Un numero di prenotazione: una del cliente, oppure una qualsiasi; a volte uno che non c'è. */
    private function bookingId(?int $user): int
    {
        $rows = $user === null
            ? $this->fixture->database->fetchAll('SELECT id FROM bookings ORDER BY id')
            : $this->fixture->database->fetchAll('SELECT id FROM bookings WHERE user_id = :u ORDER BY id', ['u' => $user]);
        if ($rows === [] || $this->random->getInt(1, 10) === 1) {
            return ($this->fixture->database->fetchOne('SELECT MAX(id) AS top FROM bookings')?->nullableInt('top') ?? 0) + $this->random->getInt(1, 5);
        }

        return $this->pick($rows)->int('id');
    }

    /**
     * @return list<int>
     */
    private function activeIds(): array
    {
        return array_map(static fn($row): int => $row->int('id'), $this->fixture->database->fetchAll('SELECT id FROM bookings WHERE active = 1 ORDER BY id'));
    }

    private function taken(LocalDate $date, SlotTime $time): int
    {
        return $this->count('SELECT COUNT(*) AS total FROM bookings WHERE slot_date = :d AND slot_time = :t AND active = 1', ['d' => $date->value, 't' => $time->value]);
    }

    private function pendingEmails(): int
    {
        return $this->count("SELECT COUNT(*) AS total FROM bookings WHERE gym_email IN ('pending', 'failed') AND starts_at > :now", ['now' => UtcDateTime::format($this->now())]);
    }

    /**
     * @return array{user: User, browser: TestBrowser}
     */
    private function customer(): array
    {
        return $this->pick($this->customers);
    }

    /**
     * La fascia contesa: le 18:30 del primo giorno da domani che le ha, entro i giorni prenotabili. Clienti e titolare
     * la scelgono spesso, così si riempie, le stesse persone si incontrano e si arriva a "Completo".
     *
     * @return array{LocalDate, SlotTime}|null
     */
    private function hotSlot(): ?array
    {
        $calendar = $this->calendar();
        if ($this->hot !== null) {
            $slot = $calendar->slot($this->hot[0], $this->hot[1]);
            if ($slot !== null && $this->now() < $slot->startsAt) {
                return $this->hot;
            }
        }
        $today = $calendar->today($this->now());
        $time = self::slotTime('18:30');
        for ($offset = 1; $offset <= max(1, $calendar->rules()->daysAhead); ++$offset) {
            $date = $today->addDays($offset);
            if ($calendar->slot($date, $time) !== null) {
                return $this->hot = [$date, $time];
            }
        }

        return $this->hot = null;
    }

    /** Un giorno fra $from e $to giorni da oggi, nel fuso del sito. */
    private function day(int $from, int $to): LocalDate
    {
        return $this->calendar()->today($this->now())->addDays($this->random->getInt($from, $to));
    }

    /** Un orario di quel giorno, quasi sempre fra quelli che ha. */
    private function time(LocalDate $date): SlotTime
    {
        $times = $this->calendar()->plan($date)->times;
        if ($times !== [] && $this->random->getInt(1, 10) <= 8) {
            return $this->pick($times);
        }

        return self::slotTime($this->pick(self::ODD_TIMES));
    }

    /**
     * Uno a caso, deciso dal seme.
     *
     * @template T
     *
     * @param non-empty-list<T> $items
     *
     * @return T
     */
    private function pick(array $items): mixed
    {
        $picked = array_slice($items, $this->random->getInt(0, count($items) - 1), 1);

        return $picked === [] ? throw new LogicException('Niente da scegliere.') : $picked[0];
    }

    private function oracle(): Oracle
    {
        return new Oracle($this->fixture->database, $this->calendar(), $this->fixture->site->timezone, $this->now());
    }

    private function calendar(): BookingCalendar
    {
        return $this->fixture->calendar();
    }

    private function now(): DateTimeImmutable
    {
        return $this->fixture->clock->now();
    }

    /**
     * @param array<string, int|string|null> $parameters
     */
    private function count(string $sql, array $parameters): int
    {
        return $this->fixture->database->fetchOne($sql, $parameters)?->int('total') ?? 0;
    }

    private function report(int $step, Throwable $error): string
    {
        return sprintf(
            "Sequenza casuale %d: il passo %d di %d non torna.\n%s\n\nPer rifarla: FOURSTREET_SEED=%d vendor/bin/phpunit --filter RandomSequences (su MariaDB con le variabili FOURSTREET_TEST_DATABASE_*).\n\nI passi:\n%s",
            $this->seed,
            $step,
            $this->steps,
            $error->getMessage(),
            $this->seed,
            implode("\n", $this->log),
        );
    }

    private static function date(string $value): LocalDate
    {
        return LocalDate::tryFrom($value) ?? throw new LogicException(sprintf('Giorno non valido: "%s".', $value));
    }

    private static function slotTime(string $value): SlotTime
    {
        return SlotTime::tryFrom($value) ?? throw new LogicException(sprintf('Orario non valido: "%s".', $value));
    }
}
