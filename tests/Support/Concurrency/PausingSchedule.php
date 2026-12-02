<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use Closure;
use DateTimeImmutable;
use FourStreet\Booking\BookingRules;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\Schedule\DayPlan;
use FourStreet\Booking\Schedule\RulesChange;
use FourStreet\Booking\Schedule\ScheduleStore;
use FourStreet\Booking\Weekday;
use FourStreet\Booking\WeeklySchedule;

/**
 * L'orario vero, con una sosta appena una modifica lo blocca (ScheduleStore::lock(), la prima istruzione della sua
 * transazione): è il momento in cui una prenotazione che arriva deve aspettare la modifica, oppure vederla.
 */
final readonly class PausingSchedule implements ScheduleStore
{
    public function __construct(
        private ScheduleStore $inner,
        private RaceWorker $worker,
    ) {}

    public function lock(DateTimeImmutable $at): void
    {
        $this->inner->lock($at);
        $this->worker->pause('schedule-locked');
    }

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

    public function transaction(Closure $work): mixed
    {
        return $this->inner->transaction($work);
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
        $this->inner->saveRules($rules, $by, $at);
    }

    public function forget(): void
    {
        $this->inner->forget();
    }
}
