<?php

declare(strict_types=1);

namespace FourStreet\Tests\Unit\Booking;

use Closure;
use DateTimeImmutable;
use FourStreet\Account\EmailAddress;
use FourStreet\Account\FullName;
use FourStreet\Account\NewUser;
use FourStreet\Account\PdoUserRepository;
use FourStreet\Account\User;
use FourStreet\Asset\AssetUrls;
use FourStreet\Booking\Booking;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\BookingEmails;
use FourStreet\Booking\BookingNotifier;
use FourStreet\Booking\BookingRules;
use FourStreet\Booking\BookingStatus;
use FourStreet\Booking\CreatedBy;
use FourStreet\Booking\GymEmail;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\PdoBookingRepository;
use FourStreet\Booking\Schedule\CancelledBooking;
use FourStreet\Booking\Schedule\ChangeOutcome;
use FourStreet\Booking\Schedule\ChangePlan;
use FourStreet\Booking\Schedule\ChangeStatus;
use FourStreet\Booking\Schedule\DayKind;
use FourStreet\Booking\Schedule\DayPlan;
use FourStreet\Booking\Schedule\DayWrite;
use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Booking\Schedule\RulesChange;
use FourStreet\Booking\Schedule\RulesEditor;
use FourStreet\Booking\Schedule\ScheduleChange;
use FourStreet\Booking\Schedule\ScheduleConflict;
use FourStreet\Booking\Schedule\ScheduleEditor;
use FourStreet\Booking\Schedule\ScheduleStore;
use FourStreet\Booking\ScheduledSlot;
use FourStreet\Booking\SlotTime;
use FourStreet\Booking\Staff\GymEmailRound;
use FourStreet\Booking\Staff\GymEmailSender;
use FourStreet\Booking\Weekday;
use FourStreet\Booking\WeeklySchedule;
use FourStreet\Config\SiteConfig;
use FourStreet\Database\ConflictRetry;
use FourStreet\Database\Database;
use FourStreet\Http\Origin;
use FourStreet\Mail\Mailer;
use FourStreet\Mail\MailTemplates;
use FourStreet\Security\Fingerprinter;
use FourStreet\Security\RateLimit\PdoRateLimitStore;
use FourStreet\Security\RateLimit\RateLimiter;
use FourStreet\Tests\Support\CollectingReporter;
use FourStreet\Tests\Support\InMemoryMailer;
use FourStreet\Tests\Support\MovableClock;
use FourStreet\Tests\Support\RecordingPause;
use FourStreet\Tests\Support\SiteFixture;
use FourStreet\Tests\Support\SlowMailer;
use FourStreet\Tests\Support\TestDatabase;
use FourStreet\Text\ItalianDateFormatter;
use FourStreet\View\Icons;
use FourStreet\View\View;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Le modifiche dell'orario fatte dal titolare, senza HTTP, sul database dei test (SQLite in memoria, MariaDB in CI):
 * le regole (il passato non si tocca, l'inaugurazione, il cambio dell'ora, le sovrapposizioni), la settimana tipo che
 * vale da domani, la conferma con l'impronta delle prenotazioni, le disdette con le email (e il loro stato nel
 * database, con il tetto di tempo degli invii) e le gare.
 * L'orologio parte da mercoledì 25 novembre 2026, 08:00; l'inaugurazione è domenica 6 dicembre alle 15:00.
 */
#[Group('database')]
#[CoversClass(ScheduleEditor::class)]
#[CoversClass(RulesEditor::class)]
#[CoversClass(ChangePlan::class)]
#[CoversClass(ChangeOutcome::class)]
#[CoversClass(CancelledBooking::class)]
#[CoversClass(PdoSchedule::class)]
#[CoversClass(GymEmailSender::class)]
#[CoversClass(GymEmailRound::class)]
final class ScheduleEditorTest extends TestCase
{
    private MovableClock $clock;

    private Database $database;

    private InMemoryMailer $mailer;

    private CollectingReporter $reporter;

    private SiteConfig $site;

    private PdoSchedule $schedule;

    private User $staff;

    /** Le attese prima di rifare una transazione che ha perso una gara: registrate, mai vere. */
    private RecordingPause $pause;

    protected function setUp(): void
    {
        $this->clock = MovableClock::at('2026-11-25 08:00:00');
        $this->database = TestDatabase::create($this->clock);
        $this->mailer = new InMemoryMailer();
        $this->reporter = new CollectingReporter();
        $this->site = SiteFixture::config();
        $this->schedule = new PdoSchedule($this->database, $this->site->booking);
        $this->staff = $this->user('titolare@example.test', 'Titolare Prova');
        $this->pause = new RecordingPause();
    }

    public function testTheWeekChangesFromTomorrowAndLeavesTodayAndOwnTimesAlone(): void
    {
        // Lunedì 7 dicembre alle 08:00: oggi è lunedì.
        $this->clock->moveTo('2026-12-07 08:00:00');
        $editor = $this->editor();
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-14'), self::time('21:00')))->status);

        $outcome = $editor->apply($this->staff, ScheduleChange::addWeekdayTime(Weekday::Monday, self::time('06:00')));

        self::assertSame(ChangeStatus::Applied, $outcome->status);
        self::assertSame('2026-12-08', $outcome->plan()->weekday?->from->value);
        self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00'], $this->times('2026-12-07'), 'Oggi resta com\'è.');
        self::assertSame(['06:00', '07:00', '09:30', '12:30', '17:30', '18:30', '20:00'], $this->times('2026-12-21'));
        self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00', '21:00'], $this->times('2026-12-14'), 'Un giorno con un orario suo non segue la settimana tipo.');
    }

    public function testRemovingATimeFromTheWeekCancelsOnlyFutureBookingsOnDaysThatFollowIt(): void
    {
        $anna = $this->user('anna@example.test', 'Anna Bianchi');
        $luca = $this->user('luca@example.test', 'Luca Verdi');
        $monday = $this->book($anna, '2026-12-07', '18:30');
        $tuesday = $this->book($luca, '2026-12-08', '18:30');
        $editor = $this->editor();
        // Il 14 ha un orario suo, con le 18:30: la settimana tipo non lo tocca.
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-14'), self::time('21:00')))->status);
        $own = $this->book($luca, '2026-12-14', '18:30');

        $change = ScheduleChange::removeWeekdayTime(Weekday::Monday, self::time('18:30'));
        $first = $editor->apply($this->staff, $change);
        self::assertSame(ChangeStatus::NeedsConfirmation, $first->status);
        self::assertSame((string) $monday->id, $first->plan()->fingerprint());

        $done = $editor->apply($this->staff, $change, $first->plan()->fingerprint());
        self::assertSame(ChangeStatus::Applied, $done->status);
        self::assertSame([$monday->id], array_map(static fn(CancelledBooking $cancelled): int => $cancelled->entry->booking->id, $done->cancelled));
        self::assertSame(GymEmail::Sent, ($done->cancelled[0] ?? self::fail())->email);
        self::assertSame('sent', $this->gymEmail($monday), 'L\'esito dell\'email resta nel database.');
        self::assertNull($this->active($monday));
        self::assertSame(1, $this->active($tuesday));
        self::assertSame(1, $this->active($own));
        $email = $this->mailer->lastTo('anna@example.test');
        self::assertStringContainsString('dalle 18:30 alle 19:30. Quel giorno la fascia delle 18:30 non c\'è più. Ci dispiace', $email->text);
    }

    public function testClosingADayCancelsEveryBookingOfThatDayEvenOutsideTheSchedule(): void
    {
        $anna = $this->user('anna@example.test', 'Anna Bianchi');
        $booked = $this->book($anna, '2026-12-09', '07:00');
        $guest = $this->bookGuest('Marco Neri', '2026-12-09', '18:30');
        $orphan = $this->bookOutside($this->user('sara@example.test', 'Sara Neri'), '2026-12-09', '13:45');
        $other = $this->book($anna, '2026-12-10', '07:00');
        $editor = $this->editor();

        $change = ScheduleChange::close(self::day('2026-12-09'), self::day('2026-12-09'), 'ferie');
        $plan = $editor->plan($change);
        self::assertSame(self::ids($booked, $guest, $orphan), $plan->fingerprint());
        self::assertTrue($plan->closes($plan->affected[0] ?? self::fail()));

        $done = $editor->apply($this->staff, $change, $plan->fingerprint());

        self::assertSame(ChangeStatus::Applied, $done->status);
        self::assertSame([GymEmail::Sent, GymEmail::Sent, null], array_map(static fn(CancelledBooking $cancelled): ?GymEmail => $cancelled->email, $done->cancelled));
        self::assertSame(['sent', 'sent', null], [$this->gymEmail($booked), $this->gymEmail($orphan), $this->gymEmail($guest)], 'Chi non ha l\'account non ha un\'email, né uno stato.');
        self::assertTrue($this->schedule->day(self::day('2026-12-09'))->isClosed());
        self::assertSame('ferie', $this->schedule->day(self::day('2026-12-09'))->note);
        self::assertSame(1, $this->active($other));
        self::assertStringContainsString('Quel giorno la palestra resta chiusa.', $this->mailer->lastTo('anna@example.test')->text);
        self::assertStringNotContainsString('ferie', $this->mailer->lastTo('anna@example.test')->text, 'La nota è solo del titolare.');
    }

    public function testOnlyTheBookingsTheOwnerSawAreCancelled(): void
    {
        $anna = $this->user('anna@example.test', 'Anna Bianchi');
        $this->book($anna, '2026-12-09', '07:00');
        $editor = $this->editor();
        $change = ScheduleChange::close(self::day('2026-12-09'), self::day('2026-12-09'), null);
        $seen = $editor->plan($change)->fingerprint();

        // Fra la conferma e l'invio prenota un altro: la conferma si ripete, con lui, e nulla cambia.
        $late = $this->book($this->user('luca@example.test'), '2026-12-09', '18:30');
        $again = $editor->apply($this->staff, $change, $seen);

        self::assertSame(ChangeStatus::NeedsConfirmation, $again->status);
        self::assertStringContainsString((string) $late->id, $again->plan()->fingerprint());
        self::assertFalse($this->schedule->day(self::day('2026-12-09'))->isClosed());
        self::assertSame([], $this->mailer->sent);
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, $change, $again->plan()->fingerprint())->status);
    }

    public function testTwoChangesOneAfterTheOtherBothStay(): void
    {
        $this->book($this->user('anna@example.test'), '2026-12-07', '07:00');
        $editor = $this->editor();
        $first = ScheduleChange::removeWeekdayTime(Weekday::Monday, self::time('07:00'));
        $seen = $editor->plan($first)->fingerprint();

        // Prima della conferma, un altro invio (un altro telefono) toglie le 09:30.
        self::assertSame(ChangeStatus::Applied, $this->editor()->apply($this->staff, ScheduleChange::removeWeekdayTime(Weekday::Monday, self::time('09:30')))->status);
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, $first, $seen)->status);

        self::assertSame(['12:30', '17:30', '18:30', '20:00'], array_map(static fn(SlotTime $time): string => $time->value, $this->schedule->week()->on(Weekday::Monday)));

        // E un giorno chiuso non si riapre con un orario aggiunto da una pagina rimasta aperta.
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::close(self::day('2026-12-15'), self::day('2026-12-15'), null))->status);
        $late = $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-15'), self::time('21:00')));
        self::assertSame(ChangeStatus::Refused, $late->status);
        self::assertSame('Questo giorno è chiuso: per aggiungere una fascia, prima riaprilo.', $late->refusal()->message);
    }

    /**
     * @return iterable<string, array{string, Closure(): ScheduleChange, string, bool}>
     */
    public static function refusals(): iterable
    {
        yield 'giorno passato' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::close(self::day('2026-11-24'), self::day('2026-11-24'), null), 'Martedì 24 novembre è passato: un giorno passato non si cambia.', false];
        yield 'passato prima di "c\'è già"' => ['2026-12-08 08:00:00', static fn(): ScheduleChange => ScheduleChange::addTime(self::day('2026-12-07'), self::time('18:30')), 'Lunedì 7 dicembre è passato: un giorno passato non si cambia.', false];
        yield 'già nel giorno' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::addTime(self::day('2026-12-07'), self::time('18:30')), 'La fascia delle 18:30 c\'è già.', true];
        yield 'prima dell\'inaugurazione' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::close(self::day('2026-12-05'), self::day('2026-12-07'), null), 'Sabato 5 dicembre è prima dell\'inaugurazione (domenica 6 dicembre): quel giorno non ci sono fasce.', false];
        yield 'prima dell\'ora d\'inaugurazione' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::addTime(self::day('2026-12-06'), self::time('10:00')), 'Le fasce cominciano dall\'inaugurazione, domenica 6 dicembre alle 15:00.', true];
        yield 'oltre la portata' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::addTime(self::day('2037-01-05'), self::time('21:00')), 'Quel giorno è troppo lontano: il pannello arriva a dieci anni da oggi.', false];
        yield 'fascia di oggi già cominciata' => ['2026-12-07 07:30:00', static fn(): ScheduleChange => ScheduleChange::removeTime(self::day('2026-12-07'), self::time('07:00')), 'La fascia delle 07:00 di oggi è già cominciata: non si toglie più.', true];
        yield 'fascia di oggi che comincia adesso' => ['2026-12-07 09:30:00', static fn(): ScheduleChange => ScheduleChange::removeTime(self::day('2026-12-07'), self::time('09:30')), 'La fascia delle 09:30 di oggi è già cominciata: non si toglie più.', true];
        yield 'chiudere oggi quando la prima fascia comincia adesso' => ['2026-12-07 07:00:00', static fn(): ScheduleChange => ScheduleChange::close(self::day('2026-12-07'), self::day('2026-12-07'), null), 'Oggi la fascia delle 07:00 è già cominciata: oggi non si chiude più. Chiudi da domani, oppure togli una per una le fasce di oggi che restano.', false];
        yield 'fascia di oggi già passata' => ['2026-12-07 12:00:00', static fn(): ScheduleChange => ScheduleChange::addTime(self::day('2026-12-07'), self::time('11:00')), 'Oggi le 11:00 sono già passate: si aggiungono solo fasce che devono ancora cominciare.', true];
        yield 'chiudere oggi a giornata cominciata' => ['2026-12-07 07:30:00', static fn(): ScheduleChange => ScheduleChange::close(self::day('2026-12-07'), self::day('2026-12-08'), null), 'Oggi la fascia delle 07:00 è già cominciata: oggi non si chiude più. Chiudi da domani, oppure togli una per una le fasce di oggi che restano.', false];
        yield 'sovrapposte' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::addTime(self::day('2026-12-07'), self::time('19:00')), 'Le fasce delle 18:30 e delle 19:00 si sovrappongono: ogni fascia dura 60 minuti.', true];
        yield 'oltre la mezzanotte' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::addWeekdayTime(Weekday::Sunday, self::time('23:30')), 'La fascia delle 23:30 finirebbe dopo la mezzanotte: ogni fascia dura 60 minuti.', true];
        yield 'già nella settimana tipo' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::addWeekdayTime(Weekday::Monday, self::time('07:00')), 'Il lunedì c\'è già la fascia delle 07:00.', true];
        yield 'non nella settimana tipo' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::removeWeekdayTime(Weekday::Sunday, self::time('07:00')), 'La domenica non c\'è la fascia delle 07:00.', true];
        yield 'non nel giorno' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::removeTime(self::day('2026-12-07'), self::time('08:00')), 'La fascia delle 08:00 non c\'è.', true];
        yield 'l\'ora del cambio dell\'ora' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::addTime(self::day('2027-03-28'), self::time('02:30')), 'Domenica 28 marzo 2027 le 02:30 non esistono: è il giorno del cambio dell\'ora.', true];
        yield 'nessuna chiusura da togliere' => ['2026-11-25 08:00:00', static fn(): ScheduleChange => ScheduleChange::reopen(self::day('2026-12-07'), self::day('2026-12-09')), 'In questi giorni non c\'è nessuna chiusura da togliere.', false];
        yield 'settimana già cominciata' => ['2026-12-14 08:00:00', static fn(): ScheduleChange => ScheduleChange::copyWeek(self::day('2026-12-07')), 'La settimana dopo è già cominciata: si copia solo in una settimana che deve ancora cominciare.', false];
    }

    /**
     * @param Closure(): ScheduleChange $change
     */
    #[DataProvider('refusals')]
    public function testWhatTheScheduleDoesNotAllow(string $now, Closure $change, string $message, bool $aboutTime): void
    {
        $this->clock->moveTo($now);

        $outcome = $this->editor()->apply($this->staff, $change());

        self::assertSame(ChangeStatus::Refused, $outcome->status);
        self::assertSame($message, $outcome->refusal()->message);
        self::assertSame($aboutTime, $outcome->refusal()->aboutTime);
        self::assertSame(0, $this->rows('schedule_days') + $this->rows('schedule_weekly_slots'), 'Nulla è cambiato.');
    }

    public function testADayLikeTheWeekGoesBackToFollowingIt(): void
    {
        $editor = $this->editor();
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-09'), self::time('21:00')))->status);
        self::assertSame(DayKind::Changed, $this->schedule->day(self::day('2026-12-09'))->kind);

        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::removeTime(self::day('2026-12-09'), self::time('21:00')))->status);
        self::assertSame(DayKind::Week, $this->schedule->day(self::day('2026-12-09'))->kind);
        self::assertSame(0, $this->rows('schedule_days'), 'Nessuna eccezione che non serve.');

        self::assertSame(ChangeStatus::Unchanged, $editor->apply($this->staff, ScheduleChange::backToWeek(self::day('2026-12-09')))->status);
    }

    public function testReopeningTodayKeepsWhatHasStartedAndFollowsTheWeekForTheRest(): void
    {
        $this->clock->moveTo('2026-12-08 08:00:00');
        $editor = $this->editor();
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::close(self::day('2026-12-09'), self::day('2026-12-09'), null))->status);

        // Il giorno dopo, alle 13:00, il titolare riapre: le fasce già passate non tornano.
        $this->clock->moveTo('2026-12-09 13:00:00');
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::reopen(self::day('2026-12-09'), self::day('2026-12-09')))->status);

        self::assertSame(['17:30', '18:30', '20:00'], $this->times('2026-12-09'));
        self::assertSame(DayKind::Changed, $this->schedule->day(self::day('2026-12-09'))->kind);
    }

    public function testGoingBackToTheWeekTodayKeepsTheSlotsThatHaveStarted(): void
    {
        // Mercoledì 9 dicembre ha un orario suo, con le 21:00 in più.
        $this->clock->moveTo('2026-12-08 08:00:00');
        $editor = $this->editor();
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-09'), self::time('21:00')))->status);

        // Alle 10:00 del 9 le 07:00 e le 09:30 sono cominciate e restano; il resto segue la settimana tipo, senza le 21:00.
        $this->clock->moveTo('2026-12-09 10:00:00');
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::backToWeek(self::day('2026-12-09')))->status);

        self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00'], $this->times('2026-12-09'));
        self::assertSame(DayKind::Week, $this->schedule->day(self::day('2026-12-09'))->kind, 'Uguale alla settimana tipo: torna a seguirla.');
    }

    public function testASlotCanStartRightAtTheOpening(): void
    {
        $outcome = $this->editor()->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-06'), self::time('15:00')));

        self::assertSame(ChangeStatus::Applied, $outcome->status);
        self::assertSame(['15:00'], $this->times('2026-12-06'));
    }

    public function testClosingTodayLeavesTheBookingThatIsStartingRightNow(): void
    {
        // Mercoledì 9 dicembre ha soltanto le 18:30; una prenotazione arrivata alle 13:45, fuori dall'orario, comincia adesso.
        $this->schedule->saveDay(self::day('2026-12-09'), false, [self::time('18:30')], null, $this->staff->id, $this->clock->now());
        $starting = $this->bookOutside($this->user('anna@example.test', 'Anna Bianchi'), '2026-12-09', '13:45');
        $this->clock->moveTo('2026-12-09 13:45:00');
        $editor = $this->editor();

        $change = ScheduleChange::close(self::day('2026-12-09'), self::day('2026-12-09'), null);
        self::assertSame('', $editor->plan($change)->fingerprint(), 'Già cominciata: non è fra quelle da disdire.');
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, $change)->status);

        self::assertTrue($this->schedule->day(self::day('2026-12-09'))->isClosed());
        self::assertSame(1, $this->active($starting));
        self::assertSame([], $this->mailer->sent);
    }

    public function testTheOpeningDayReopensWithTheWeekEvenIfItStartsLater(): void
    {
        $editor = $this->editor();
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addWeekdayTime(Weekday::Sunday, self::time('10:00')))->status);
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addWeekdayTime(Weekday::Sunday, self::time('16:00')))->status);
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::close(self::day('2026-12-06'), self::day('2026-12-06'), null))->status);

        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::reopen(self::day('2026-12-06'), self::day('2026-12-06')))->status);

        self::assertSame(DayKind::Week, $this->schedule->day(self::day('2026-12-06'))->kind);
        self::assertSame(['16:00'], array_map(static fn(ScheduledSlot $slot): string => $slot->time->value, $this->calendar()->slotsOn(self::day('2026-12-06'))), 'Le 10:00 sono prima dell\'inaugurazione.');
    }

    public function testCopyingAWeekMakesTheNextOneLookTheSame(): void
    {
        $editor = $this->editor();
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::close(self::day('2026-12-08'), self::day('2026-12-08'), 'corso'))->status);
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-09'), self::time('21:00')))->status);
        $guest = $this->bookGuest('Marco Neri', '2026-12-15', '07:00');

        $copy = ScheduleChange::copyWeek(self::day('2026-12-07'));
        $plan = $editor->plan($copy);
        self::assertSame((string) $guest->id, $plan->fingerprint(), 'Martedì 15 chiude: la sua prenotazione va disdetta.');
        self::assertSame(['2026-12-15', '2026-12-16'], array_map(static fn(DayWrite $day): string => $day->date->value, $plan->days));

        $done = $editor->apply($this->staff, $copy, $plan->fingerprint());
        self::assertSame(ChangeStatus::Applied, $done->status);
        self::assertSame([null], array_map(static fn(CancelledBooking $cancelled): ?GymEmail => $cancelled->email, $done->cancelled));
        self::assertTrue($this->schedule->day(self::day('2026-12-15'))->isClosed());
        self::assertSame('corso', $this->schedule->day(self::day('2026-12-15'))->note);
        self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00', '21:00'], $this->times('2026-12-16'));
        self::assertSame(DayKind::Week, $this->schedule->day(self::day('2026-12-14'))->kind);
    }

    public function testCopyingAWeekLeavesTheDaysInBetweenThatStayTheSame(): void
    {
        $editor = $this->editor();
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::close(self::day('2026-12-08'), self::day('2026-12-08'), null))->status);
        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-10'), self::time('21:00')))->status);
        // Mercoledì 16, fra i due giorni che cambiano, resta com'è: e la prenotazione di quel giorno pure.
        $between = $this->book($this->user('anna@example.test', 'Anna Bianchi'), '2026-12-16', '07:00');

        $copy = ScheduleChange::copyWeek(self::day('2026-12-07'));
        $plan = $editor->plan($copy);
        self::assertSame(['2026-12-15', '2026-12-17'], array_map(static fn(DayWrite $day): string => $day->date->value, $plan->days));
        self::assertSame('', $plan->fingerprint());

        self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, $copy)->status);
        self::assertSame(1, $this->active($between));
        self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00', '21:00'], $this->times('2026-12-17'));
    }

    public function testACancellationStandsEvenIfTheEmailsDoNotLeaveAndAfterTwoFailuresTheRestStayPending(): void
    {
        $people = [];
        foreach (['a', 'b', 'c'] as $index => $name) {
            $people[] = $this->book($this->user($name . '@example.test'), '2026-12-09', ['07:00', '09:30', '12:30'][$index]);
        }
        $guest = $this->bookGuest('Marco Neri', '2026-12-09', '18:30');
        $this->mailer->failing = true;
        $editor = $this->editor();
        $change = ScheduleChange::close(self::day('2026-12-09'), self::day('2026-12-09'), null);

        $done = $editor->apply($this->staff, $change, $editor->plan($change)->fingerprint());

        // La terza non si prova nemmeno: resta in attesa, com'è davvero, da mandare dalla pagina Disdette.
        self::assertSame(ChangeStatus::Applied, $done->status);
        self::assertSame([GymEmail::Failed, GymEmail::Failed, GymEmail::Pending, null], array_map(static fn(CancelledBooking $cancelled): ?GymEmail => $cancelled->email, $done->cancelled));
        self::assertSame(['failed', 'failed', 'pending', null], array_map($this->gymEmail(...), [...$people, $guest]));
        self::assertCount(2, $this->reporter->reported, 'La terza email non si prova nemmeno.');
        foreach ([...$people, $guest] as $booking) {
            self::assertNull($this->active($booking));
        }
    }

    public function testTheEmailsOfAChangeStopAtTheTimeLimitAndTheRestStayPending(): void
    {
        $people = [];
        foreach (['07:00', '09:30', '12:30', '17:30', '18:30'] as $index => $time) {
            $people[] = $this->book($this->user('cliente' . $index . '@example.test'), '2026-12-09', $time);
        }
        // Una casella lenta: ogni invio dura 5 secondi. Si comincia a 0, 5 e 10 secondi; a 15 il tempo è finito.
        $slow = new SlowMailer($this->mailer, $this->clock, 5);
        $editor = $this->editor(mailer: $slow);
        $change = ScheduleChange::close(self::day('2026-12-09'), self::day('2026-12-09'), null);
        $started = $this->clock->now();

        $done = $editor->apply($this->staff, $change, $editor->plan($change)->fingerprint());

        self::assertSame(ChangeStatus::Applied, $done->status);
        self::assertSame([GymEmail::Sent, GymEmail::Sent, GymEmail::Sent, GymEmail::Pending, GymEmail::Pending], array_map(static fn(CancelledBooking $cancelled): ?GymEmail => $cancelled->email, $done->cancelled));
        self::assertSame(['sent', 'sent', 'sent', 'pending', 'pending'], array_map($this->gymEmail(...), $people));
        self::assertCount(3, $this->mailer->sent);
        self::assertSame(15, $this->clock->now()->getTimestamp() - $started->getTimestamp(), 'Un invio cominciato finisce; dopo, nessuno nuovo.');
        foreach ($people as $booking) {
            self::assertNull($this->active($booking), 'Le disdette valgono tutte, anche quelle con l\'email rimasta indietro.');
        }
    }

    public function testTheTimeLimitHoldsForTheWholeRequestNotForEachChange(): void
    {
        $first = $this->book($this->user('anna@example.test'), '2026-12-09', '07:00');
        $second = $this->book($this->user('luca@example.test'), '2026-12-09', '09:30');
        $third = $this->book($this->user('sara@example.test'), '2026-12-10', '07:00');
        $fourth = $this->book($this->user('bea@example.test'), '2026-12-10', '09:30');
        // Due modifiche nella stessa richiesta (come la riapertura di una chiusura lunga, fatta a pezzi): un tempo solo.
        $editor = $this->editor(mailer: new SlowMailer($this->mailer, $this->clock, 5));
        foreach (['2026-12-09', '2026-12-10'] as $date) {
            $change = ScheduleChange::close(self::day($date), self::day($date), null);
            self::assertSame(ChangeStatus::Applied, $editor->apply($this->staff, $change, $editor->plan($change)->fingerprint())->status);
        }

        self::assertSame(['sent', 'sent', 'sent', 'pending'], array_map($this->gymEmail(...), [$first, $second, $third, $fourth]));
    }

    public function testAChangeThatLosesARaceIsDoneAgainFromTheStart(): void
    {
        // Cinque gare perse di fila: l'orario portato nel database nello stesso istante da un'altra richiesta, stalli, la
        // riga cambiata dopo la lettura (MariaDB 11.6.2+). Ogni volta si rifà tutto da capo, dopo una breve attesa.
        $failures = [new ScheduleConflict('Gara persa.'), self::deadlock(), self::changedSinceRead(), self::deadlock(), new ScheduleConflict('Gara persa.')];
        $store = self::failingStore($this->schedule, $failures);

        $outcome = $this->editor($store)->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-09'), self::time('21:00')));

        self::assertSame(ChangeStatus::Applied, $outcome->status);
        self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00', '21:00'], $this->times('2026-12-09'));
        self::assertCount(5, $this->pause->waits, 'Un\'attesa prima di ogni nuovo tentativo (registrata: nessuna attesa vera).');

        $broken = new PDOException('Disco pieno.');
        $broken->errorInfo = ['HY000', 1021, 'Disk full'];
        $this->expectExceptionObject($broken);
        $this->editor(self::failingStore($this->schedule, [$broken]))->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-10'), self::time('21:00')));
    }

    public function testARulesSaveThatLosesARaceIsDoneAgainFromTheStart(): void
    {
        // Due telefoni che salvano le regole insieme, la prima volta: su MySQL e MariaDB uno dei due va in stallo
        // (o, su MariaDB 11.6.2+, trova la riga cambiata dopo la sua lettura) e si rifà da capo, anche più volte.
        $deadlock = self::deadlock();
        $changed = self::changedSinceRead();

        $saved = $this->rulesEditor(self::failingStore($this->schedule, [$deadlock, $changed, $deadlock, $changed]))->save($this->staff, new RulesChange(null, 7, 30, 60, 2));

        self::assertTrue($saved->saved);
        self::assertSame([7, 30, 60, 2], $this->rules());
        self::assertCount(4, $this->pause->waits);

        // Una gara persa a ogni tentativo: l'errore arriva a chi ha chiamato, e nulla cambia.
        try {
            $this->rulesEditor(self::failingStore($this->schedule, array_fill(0, ConflictRetry::ATTEMPTS, $deadlock)))->save($this->staff, new RulesChange(null, 9, 0, 0, 6));
            self::fail('Uno stallo a ogni tentativo: il salvataggio non riesce.');
        } catch (PDOException $error) {
            self::assertSame($deadlock, $error);
        }
        self::assertSame([7, 30, 60, 2], $this->rules());

        // Un errore che non è una gara persa non si riprova.
        $broken = new PDOException('Disco pieno.');
        $broken->errorInfo = ['HY000', 1021, 'Disk full'];
        $this->expectExceptionObject($broken);
        $this->rulesEditor(self::failingStore($this->schedule, [$broken]))->save($this->staff, new RulesChange(null, 9, 0, 0, 6));
    }

    public function testChangesCountTowardsTheirOwnGenerousLimit(): void
    {
        $editor = $this->editor();
        for ($attempt = 1; $attempt <= 150; ++$attempt) {
            $editor->apply($this->staff, ScheduleChange::backToWeek(self::day('2026-12-09')));
        }

        $throttled = $editor->apply($this->staff, ScheduleChange::addTime(self::day('2026-12-09'), self::time('21:00')));

        self::assertSame(ChangeStatus::Throttled, $throttled->status);
        self::assertSame(900, $throttled->retryAfter);
        self::assertSame(['07:00', '09:30', '12:30', '17:30', '18:30', '20:00'], $this->times('2026-12-09'));
    }

    /**
     * Un orario che, alle prime transazioni, lancia gli errori dati: una gara persa con un'altra richiesta.
     *
     * @param list<Throwable> $failures
     */
    private static function failingStore(PdoSchedule $inner, array $failures): ScheduleStore
    {
        return new class ($inner, $failures) implements ScheduleStore {
            /**
             * @param list<Throwable> $failures
             */
            public function __construct(
                private readonly PdoSchedule $inner,
                private array $failures,
            ) {}

            public function rules(): BookingRules
            {
                return $this->inner->rules();
            }

            public function day(LocalDate $date): DayPlan
            {
                return $this->inner->day($date);
            }

            public function week(): WeeklySchedule
            {
                return $this->inner->week();
            }

            public function isInDatabase(): bool
            {
                return $this->inner->isInDatabase();
            }

            public function weekTimesOn(LocalDate $date): array
            {
                return $this->inner->weekTimesOn($date);
            }

            public function closuresFrom(LocalDate $from): array
            {
                return $this->inner->closuresFrom($from);
            }

            public function lock(DateTimeImmutable $at): void
            {
                $this->inner->lock($at);
            }

            public function transaction(Closure $work): mixed
            {
                return $this->inner->transaction(function () use ($work): mixed {
                    $result = $work();
                    $failure = array_shift($this->failures);
                    if ($failure !== null) {
                        throw $failure;
                    }

                    return $result;
                });
            }

            public function saveWeekday(Weekday $day, array $times, LocalDate $from, ?int $by, DateTimeImmutable $at): void
            {
                $this->inner->saveWeekday($day, $times, $from, $by, $at);
            }

            public function saveDay(LocalDate $date, bool $closed, array $times, ?string $note, ?int $by, DateTimeImmutable $at): void
            {
                $this->inner->saveDay($date, $closed, $times, $note, $by, $at);
            }

            public function resetDay(LocalDate $date, ?int $by, DateTimeImmutable $at): void
            {
                $this->inner->resetDay($date, $by, $at);
            }

            public function saveRules(RulesChange $rules, ?int $by, DateTimeImmutable $at): void
            {
                // Come una transazione che perde la gara dopo aver scritto: si annulla tutta.
                $this->inner->transaction(function () use ($rules, $by, $at): void {
                    $this->inner->saveRules($rules, $by, $at);
                    $failure = array_shift($this->failures);
                    if ($failure !== null) {
                        throw $failure;
                    }
                });
            }

            public function forget(): void
            {
                $this->inner->forget();
            }
        };
    }

    /**
     * Il servizio come lo collega AdminModule, con un GymEmailSender suo: le email di una richiesta.
     *
     * @param Mailer|null $mailer la posta; senza, quella in memoria del test
     */
    private function editor(?ScheduleStore $store = null, ?Mailer $mailer = null): ScheduleEditor
    {
        $store ??= $this->schedule;
        $calendar = BookingCalendar::from($store, $this->site);
        $view = new View(SiteFixture::templateDirectory(), new AssetUrls(SiteFixture::PUBLIC_DIR, SiteFixture::mtimes()), new Icons());
        $dates = new ItalianDateFormatter();
        $bookings = new PdoBookingRepository($this->database);
        $emails = new BookingEmails(new MailTemplates($view), Origin::fromUrl('https://fourstreet.studio'), $this->site, $dates, $calendar);
        $notifier = new BookingNotifier($emails, $mailer ?? $this->mailer, $this->reporter);

        return new ScheduleEditor(
            $calendar,
            $store,
            $bookings,
            new GymEmailSender($bookings, new PdoUserRepository($this->database), $emails, $notifier, $this->clock),
            new RateLimiter(new PdoRateLimitStore($this->database), new Fingerprinter(str_repeat('k', 32)), $this->clock),
            $dates,
            $this->clock,
            new ConflictRetry($this->pause),
        );
    }

    /** Le regole salvate dal pannello, come le ricarica il sito con il limite dei tentativi del titolare. */
    private function rulesEditor(ScheduleStore $store): RulesEditor
    {
        return new RulesEditor($store, new RateLimiter(new PdoRateLimitStore($this->database), new Fingerprinter(str_repeat('k', 32)), $this->clock), $this->clock, new ConflictRetry($this->pause));
    }

    /** Uno stallo, come lo dà PDO su MySQL e MariaDB. */
    private static function deadlock(): PDOException
    {
        $error = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        $error->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        return $error;
    }

    /** La riga cambiata dopo la lettura, come la dà MariaDB 11.6.2+ con innodb_snapshot_isolation. */
    private static function changedSinceRead(): PDOException
    {
        $error = new PDOException('SQLSTATE[HY000]: General error: 1020 Record has changed since last read');
        $error->errorInfo = ['HY000', 1020, 'Record has changed since last read in table \'booking_settings\''];

        return $error;
    }

    /**
     * Le regole in vigore lette da capo: giorni prenotabili, chiusura delle prenotazioni e delle disdette, massimo.
     *
     * @return list<int>
     */
    private function rules(): array
    {
        $rules = $this->calendar()->rules();

        return [$rules->daysAhead, $rules->bookingClosesMinutesBefore, $rules->cancelClosesMinutesBefore, $rules->maxUpcoming];
    }

    /** Com'è l'email della palestra di quella prenotazione nel database: "pending", "sent"…, oppure null. */
    private function gymEmail(Booking $booking): ?string
    {
        return $this->database->fetchOne('SELECT gym_email FROM bookings WHERE id = :id', ['id' => $booking->id])?->nullableString('gym_email');
    }

    private function calendar(): BookingCalendar
    {
        return BookingCalendar::from(new PdoSchedule($this->database, $this->site->booking), $this->site);
    }

    /**
     * Gli orari d'inizio di quel giorno, come li vede il sito adesso.
     *
     * @return list<string>
     */
    private function times(string $date): array
    {
        return array_map(static fn(ScheduledSlot $slot): string => $slot->time->value, $this->calendar()->slotsOn(self::day($date)));
    }

    private function book(User $customer, string $date, string $time): Booking
    {
        $slot = $this->calendar()->slot(self::day($date), self::time($time)) ?? self::fail(sprintf('Nessuna fascia il %s alle %s.', $date, $time));
        $result = (new PdoBookingRepository($this->database))->place($customer->id, $slot, 5, null, $this->clock->now(), CreatedBy::Customer);
        self::assertSame(BookingStatus::Booked, $result->status);

        return $result->booking();
    }

    private function bookGuest(string $name, string $date, string $time): Booking
    {
        $slot = $this->calendar()->slot(self::day($date), self::time($time)) ?? self::fail(sprintf('Nessuna fascia il %s alle %s.', $date, $time));
        $result = (new PdoBookingRepository($this->database))->placeGuest(FullName::tryFrom($name) ?? self::fail(), $slot, 5, $this->staff->id, $this->clock->now());
        self::assertSame(BookingStatus::Booked, $result->status);

        return $result->booking();
    }

    /** Una prenotazione in una fascia che l'orario non ha: arrivata mentre il titolare cambiava l'orario. */
    private function bookOutside(User $customer, string $date, string $time): Booking
    {
        $start = self::day($date)->at(self::time($time), $this->site->timezone) ?? self::fail();
        $slot = new ScheduledSlot(self::day($date), self::time($time), $start, $this->calendar()->endOf($start));
        $result = (new PdoBookingRepository($this->database))->place($customer->id, $slot, 5, null, $this->clock->now(), CreatedBy::Customer);
        self::assertSame(BookingStatus::Booked, $result->status);

        return $result->booking();
    }

    private function active(Booking $booking): ?int
    {
        return $this->database->fetchOne('SELECT active FROM bookings WHERE id = :id', ['id' => $booking->id])?->nullableInt('active');
    }

    private function rows(string $table): int
    {
        return $this->database->fetchOne('SELECT COUNT(*) AS total FROM ' . $table)?->int('total') ?? 0;
    }

    private function user(string $email, string $name = 'Cliente Prova'): User
    {
        $users = new PdoUserRepository($this->database);
        $user = $users->create(new NewUser(FullName::tryFrom($name) ?? self::fail(), EmailAddress::tryFrom($email) ?? self::fail(), 'hash', $this->clock->now(), str_repeat('0', 64)));
        $users->markEmailVerified($user, $this->clock->now());

        return $users->findById($user->id) ?? self::fail();
    }

    private static function ids(Booking ...$bookings): string
    {
        $ids = array_map(static fn(Booking $booking): int => $booking->id, $bookings);
        sort($ids);

        return implode(',', $ids);
    }

    private static function time(string $value): SlotTime
    {
        return SlotTime::tryFrom($value) ?? self::fail($value);
    }

    private static function day(string $value): LocalDate
    {
        return LocalDate::tryFrom($value) ?? self::fail($value);
    }
}
