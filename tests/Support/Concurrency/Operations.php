<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use Closure;
use DateTimeImmutable;
use FourStreet\Account\EmailAddress;
use FourStreet\Account\FullName;
use FourStreet\Account\PdoUserRepository;
use FourStreet\Account\User;
use FourStreet\Asset\AssetUrls;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\BookingCancellation;
use FourStreet\Booking\BookingEmails;
use FourStreet\Booking\BookingNotifier;
use FourStreet\Booking\BookingResult;
use FourStreet\Booking\BookingStatus;
use FourStreet\Booking\CancellationResult;
use FourStreet\Booking\CancellationStatus;
use FourStreet\Booking\FirstFreeSeat;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\PdoBookingRepository;
use FourStreet\Booking\Schedule\CancelledBooking;
use FourStreet\Booking\Schedule\ChangeOutcome;
use FourStreet\Booking\Schedule\ChangeStatus;
use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Booking\Schedule\RulesChange;
use FourStreet\Booking\Schedule\RulesEditor;
use FourStreet\Booking\Schedule\ScheduleChange;
use FourStreet\Booking\Schedule\ScheduleEditor;
use FourStreet\Booking\SlotBooking;
use FourStreet\Booking\SlotTime;
use FourStreet\Booking\Staff\GymCancellations;
use FourStreet\Booking\Staff\GymEmailSender;
use FourStreet\Booking\Staff\StaffBooking;
use FourStreet\Booking\Staff\StaffCancellation;
use FourStreet\Booking\Weekday;
use FourStreet\Database\Database;
use FourStreet\Database\DatabaseConfig;
use FourStreet\Http\Origin;
use FourStreet\Mail\MailTemplates;
use FourStreet\Mail\Message;
use FourStreet\Security\Fingerprinter;
use FourStreet\Security\RateLimit\PdoRateLimitStore;
use FourStreet\Security\RateLimit\RateLimiter;
use FourStreet\Tests\Support\CollectingReporter;
use FourStreet\Tests\Support\FrozenClock;
use FourStreet\Tests\Support\InMemoryMailer;
use FourStreet\Tests\Support\SiteFixture;
use FourStreet\Text\ItalianDateFormatter;
use FourStreet\View\Icons;
use FourStreet\View\View;
use InvalidArgumentException;
use Throwable;

/**
 * I servizi di una richiesta, dentro un processo delle gare: collegati come li collegano BookingModule e AdminModule,
 * sul database del lavoro, con l'orologio fermo all'istante del lavoro e la posta in memoria (le email mandate tornano
 * nell'esito). prepare() costruisce tutto e apre la connessione prima della partenza, così alla partenza resta solo
 * l'operazione: una prenotazione del cliente o del titolare, una disdetta, una modifica dell'orario, "Invia le email
 * rimaste", le regole.
 *
 * Un lavoro può chiedere di fermarsi in un punto ("pause"), per mettere in fila due richieste in un ordine preciso:
 * "before-place" fra la lettura dell'orario e la transazione della prenotazione, "in-transaction" dentro la transazione
 * della prenotazione (prima di scrivere il posto), "schedule-locked" con l'orario appena bloccato da una modifica.
 */
final readonly class Operations
{
    /** La chiave segreta dei processi delle gare, la stessa del processo dei test: le impronte dei limiti coincidono. */
    public const string SECRET = 'chiave-di-prova-chiave-di-prova-chiave-di-prova';

    public function __construct(
        private Payload $job,
        private RaceWorker $worker,
    ) {}

    /**
     * @return Closure(): array<string, mixed> l'operazione, pronta a partire
     */
    public function prepare(): Closure
    {
        $job = $this->job;
        $database = new Database(new DatabaseConfig($job->string('dsn'), $job->optionalString('username'), $job->optionalString('password')));
        // La connessione si apre adesso, prima della partenza: alla partenza resta solo l'operazione.
        $database->fetchOne('SELECT 1 AS one');

        $clock = new FrozenClock(new DateTimeImmutable($job->string('now')));
        $site = SiteFixture::config(['booking' => SiteFixture::booking($job->payload('config')->values())]);
        $mailer = new InMemoryMailer();
        $reporter = new CollectingReporter();
        $pause = $job->optionalString('pause');

        $schedule = new PdoSchedule($database, $site->booking);
        $store = $pause === 'schedule-locked' ? new PausingSchedule($schedule, $this->worker) : $schedule;
        $calendar = BookingCalendar::from($store, $site);
        $repository = new PdoBookingRepository($database, $pause === 'in-transaction' ? new PausingSeats($this->worker) : new FirstFreeSeat());
        $bookings = $pause === 'before-place' ? new PausingBookings($repository, $this->worker) : $repository;
        $users = new PdoUserRepository($database);
        $limiter = new RateLimiter(new PdoRateLimitStore($database), new Fingerprinter(self::SECRET), $clock);
        $view = new View(SiteFixture::templateDirectory(), new AssetUrls(SiteFixture::PUBLIC_DIR, SiteFixture::mtimes()), new Icons());
        $dates = new ItalianDateFormatter();
        $emails = new BookingEmails(new MailTemplates($view), Origin::fromUrl('https://fourstreet.studio'), $site, $dates, $calendar);
        $notifier = new BookingNotifier($emails, $mailer, $reporter);
        $gymEmails = new GymEmailSender($bookings, $users, $emails, $notifier, $clock);

        $user = static fn(int $id): User => $users->findById($id) ?? throw new InvalidArgumentException(sprintf('Nessun utente %d.', $id));

        switch ($job->string('op')) {
            case 'book':
                $service = new SlotBooking($calendar, $bookings, $notifier, $limiter, $clock);
                $customer = $user($job->int('user'));
                [$date, $time, $ip] = [self::date($job->string('date')), self::time($job->string('time')), $job->string('ip')];

                return static fn(): array => self::withMail(self::booking($service->book($customer, $date, $time, $ip)), $mailer, $reporter);

            case 'guest':
                $service = new StaffBooking($calendar, $bookings, $users, $notifier, $limiter, $clock);
                $staff = $user($job->int('staff'));
                $guest = FullName::tryFrom($job->string('name')) ?? throw new InvalidArgumentException('Nome non valido.');
                [$date, $time] = [self::date($job->string('date')), self::time($job->string('time'))];

                return static fn(): array => self::withMail(self::booking($service->bookGuest($staff, $guest, $date, $time)), $mailer, $reporter);

            case 'staff-book':
                $service = new StaffBooking($calendar, $bookings, $users, $notifier, $limiter, $clock);
                $staff = $user($job->int('staff'));
                $email = EmailAddress::tryFrom($job->string('email')) ?? throw new InvalidArgumentException('Email non valida.');
                [$date, $time] = [self::date($job->string('date')), self::time($job->string('time'))];

                return static fn(): array => self::withMail(self::booking($service->bookCustomer($staff, $email, $date, $time)), $mailer, $reporter);

            case 'cancel':
                $service = new BookingCancellation($calendar, $bookings, $notifier, $limiter, $clock);
                $customer = $user($job->int('user'));
                [$id, $ip] = [$job->int('booking'), $job->string('ip')];

                return static fn(): array => self::withMail(self::cancellation($service->cancel($customer, $id, $ip)), $mailer, $reporter);

            case 'staff-cancel':
                $service = new StaffCancellation($bookings, $gymEmails, $limiter, $clock);
                $staff = $user($job->int('staff'));
                $id = $job->int('booking');

                return static fn(): array => self::withMail(self::cancellation($service->cancel($staff, $id)), $mailer, $reporter);

            case 'change':
                $editor = new ScheduleEditor($calendar, $store, $bookings, $gymEmails, $limiter, $dates, $clock);
                $staff = $user($job->int('staff'));
                $change = self::change($job->payload('change'));
                // "seen": le prenotazioni che il titolare ha visto nella pagina di conferma, prima della partenza.
                $confirmed = $job->optionalString('confirm') === 'seen' ? $editor->plan($change)->fingerprint() : ($job->optionalString('confirm') ?? '');

                return static fn(): array => self::withMail(self::outcome($editor->apply($staff, $change, $confirmed)), $mailer, $reporter);

            case 'resend':
                $service = new GymCancellations($calendar, $bookings, $gymEmails, $limiter, $clock);
                $staff = $user($job->int('staff'));

                return static function () use ($service, $staff, $mailer, $reporter): array {
                    $outcome = $service->resend($staff);

                    return self::withMail(['status' => $outcome->status->name, 'sent' => $outcome->sent], $mailer, $reporter);
                };

            case 'rules':
                $editor = new RulesEditor($store, $limiter, $clock);
                $staff = $user($job->int('staff'));
                $rules = $job->payload('rules');
                $change = new RulesChange(
                    $rules->has('online') ? $rules->string('online') === 'on' : null,
                    $rules->int('days_ahead'),
                    $rules->int('booking_closes'),
                    $rules->int('cancel_closes'),
                    max(1, $rules->int('max_upcoming')),
                );

                return static fn(): array => self::withMail(['status' => $editor->save($staff, $change)->saved ? 'Saved' : 'Throttled'], $mailer, $reporter);

            default:
                throw new InvalidArgumentException(sprintf('Operazione sconosciuta: "%s".', $job->string('op')));
        }
    }

    /**
     * L'esito, con le email mandate e gli errori finiti nel log.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function withMail(array $values, InMemoryMailer $mailer, CollectingReporter $reporter): array
    {
        return [...$values, 'emails' => self::emails($mailer), 'reported' => self::reported($reporter)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function booking(BookingResult $result): array
    {
        $id = in_array($result->status, [BookingStatus::Booked, BookingStatus::AlreadyBooked], true) ? $result->booking()->id : null;

        return ['status' => $result->status->name, 'booking' => $id, 'repeat' => $result->status === BookingStatus::AlreadyBooked && $result->isRepeat()];
    }

    /**
     * @return array<string, mixed>
     */
    private static function cancellation(CancellationResult $result): array
    {
        $id = in_array($result->status, [CancellationStatus::Cancelled, CancellationStatus::AlreadyCancelled], true) ? $result->booking()->id : null;

        return ['status' => $result->status->name, 'booking' => $id, 'email' => $result->status === CancellationStatus::Cancelled ? $result->email()->name : null];
    }

    /**
     * @return array<string, mixed>
     */
    private static function outcome(ChangeOutcome $outcome): array
    {
        return [
            'status' => $outcome->status->name,
            'cancelled' => array_map(static fn(CancelledBooking $cancelled): int => $cancelled->entry->booking->id, $outcome->cancelled),
            'fingerprint' => $outcome->status === ChangeStatus::Throttled ? null : $outcome->plan()->fingerprint(),
        ];
    }

    private static function change(Payload $change): ScheduleChange
    {
        return match ($change->string('kind')) {
            'close' => ScheduleChange::close(self::date($change->string('from')), self::date($change->optionalString('to') ?? $change->string('from')), $change->optionalString('note')),
            'reopen' => ScheduleChange::reopen(self::date($change->string('from')), self::date($change->optionalString('to') ?? $change->string('from'))),
            'add-time' => ScheduleChange::addTime(self::date($change->string('date')), self::time($change->string('time'))),
            'remove-time' => ScheduleChange::removeTime(self::date($change->string('date')), self::time($change->string('time'))),
            'back-to-week' => ScheduleChange::backToWeek(self::date($change->string('date'))),
            'copy-week' => ScheduleChange::copyWeek(self::date($change->string('monday'))),
            'add-weekday-time' => ScheduleChange::addWeekdayTime(Weekday::from($change->int('weekday')), self::time($change->string('time'))),
            'remove-weekday-time' => ScheduleChange::removeWeekdayTime(Weekday::from($change->int('weekday')), self::time($change->string('time'))),
            default => throw new InvalidArgumentException(sprintf('Modifica sconosciuta: "%s".', $change->string('kind'))),
        };
    }

    /**
     * @return list<array{to: string, subject: string, text: string}>
     */
    private static function emails(InMemoryMailer $mailer): array
    {
        return array_map(static fn(Message $message): array => ['to' => $message->to->email, 'subject' => $message->subject, 'text' => $message->text], $mailer->sent);
    }

    /**
     * @return list<string>
     */
    private static function reported(CollectingReporter $reporter): array
    {
        return array_map(static fn(Throwable $error): string => $error::class . ': ' . $error->getMessage(), $reporter->reported);
    }

    private static function date(string $value): LocalDate
    {
        return LocalDate::tryFrom($value) ?? throw new InvalidArgumentException(sprintf('Giorno non valido: "%s".', $value));
    }

    private static function time(string $value): SlotTime
    {
        return SlotTime::tryFrom($value) ?? throw new InvalidArgumentException(sprintf('Orario non valido: "%s".', $value));
    }
}
