<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Simulation;

use DateTimeImmutable;
use DateTimeZone;
use FourStreet\Account\User;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\ScheduledSlot;
use FourStreet\Booking\SlotTime;
use FourStreet\Database\Database;
use FourStreet\Database\UtcDateTime;
use LogicException;

/**
 * Come deve finire una richiesta, detto dalla simulazione per conto suo, prima di mandarla: dalle righe del database e
 * dalle regole scritte qui, non dai servizi che si provano. Del sito usa solo l'orario (quali fasce esistono quel
 * giorno, BookingCalendar), che ha le sue prove; i conti sul tempo (i giorni prenotabili, la chiusura prima della
 * fascia, l'inizio) li rifà qui, con gli istanti.
 *
 * Gli esiti hanno i nomi di BookingStatus e CancellationStatus, più "Off" (prenotazioni spente dal titolare) e
 * "AlreadyYours" (lo stesso modulo inviato di nuovo: la prenotazione c'è già, nella stessa fascia).
 */
final readonly class Oracle
{
    public function __construct(
        private Database $database,
        private BookingCalendar $calendar,
        private DateTimeZone $timezone,
        private DateTimeImmutable $now,
    ) {}

    /**
     * La prenotazione del cliente dal sito: prima la fascia, poi le regole del cliente, poi i posti (SlotBooking).
     * Con le prenotazioni spente dal titolare la pagina "presto" risponde prima di contare il tentativo: chi chiama
     * conta il tentativo solo se online() dice che sono accese.
     */
    public function customerBooking(User $customer, LocalDate $date, SlotTime $time, bool $withinLimit): string
    {
        $rules = $this->calendar->rules();
        if (!$rules->online) {
            return 'Off';
        }
        if (!$withinLimit) {
            return 'Throttled';
        }
        $slot = $this->calendar->slot($date, $time);
        $today = LocalDate::of($this->now, $this->timezone);
        if ($slot === null || $date->isAfter($today->addDays($rules->daysAhead))) {
            return 'NotFound';
        }
        if ($date->isBefore($today) || $this->now->getTimestamp() >= $slot->startsAt->getTimestamp() - $rules->bookingClosesMinutesBefore * 60) {
            return 'Closed';
        }

        return $this->seatFor($customer, $slot, $rules->maxUpcoming, $rules->capacity);
    }

    /**
     * La prenotazione inserita dal titolare: per un cliente registrato ($customer), per una persona senza account ($guest)
     * oppure per un indirizzo che non è di nessun cliente (tutti e due null). Senza giorni prenotabili, senza chiusura
     * prima della fascia e senza massimo (StaffBooking).
     */
    public function staffBooking(?User $customer, ?string $guest, LocalDate $date, SlotTime $time, bool $withinLimit): string
    {
        if (!$withinLimit) {
            return 'Throttled';
        }
        $year = (int) LocalDate::of($this->now, $this->timezone)->calendarDay()->format('Y');
        $reachable = !$date->isBefore(self::day(sprintf('%04d-01-01', $year - 10))) && !$date->isAfter(self::day(sprintf('%04d-12-31', $year + 10)));
        $slot = $reachable ? $this->calendar->slot($date, $time) : null;
        if ($slot === null) {
            return 'NotFound';
        }
        if ($this->now >= $slot->startsAt) {
            return 'Closed';
        }
        $capacity = $this->calendar->rules()->capacity;
        if ($customer !== null) {
            return $this->seatFor($customer, $slot, null, $capacity);
        }
        if ($guest === null) {
            return 'UnknownCustomer';
        }
        if ($this->count('SELECT COUNT(*) AS total FROM bookings WHERE slot_date = :d AND slot_time = :t AND guest_name = :g AND active = 1', ['d' => $date->value, 't' => $time->value, 'g' => $guest]) > 0) {
            return 'AlreadyYours';
        }

        return $this->taken($slot) >= $capacity ? 'Full' : 'Booked';
    }

    /** La disdetta del cliente: solo una sua, attiva, finché la disdetta è aperta (BookingCancellation). */
    public function customerCancellation(User $customer, int $bookingId, bool $withinLimit): string
    {
        if (!$withinLimit) {
            return 'Throttled';
        }
        $row = $this->database->fetchOne('SELECT user_id, active, cancelled_by, starts_at FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($row === null || $row->nullableInt('user_id') !== $customer->id) {
            return 'NotFound';
        }
        if ($row->nullableInt('active') === null) {
            return $row->nullableString('cancelled_by') === 'customer' ? 'AlreadyCancelled' : 'NotFound';
        }
        $closes = $row->dateTime('starts_at')->getTimestamp() - $this->calendar->rules()->cancelClosesMinutesBefore * 60;

        return $this->now->getTimestamp() < $closes ? 'Cancelled' : 'NotFound';
    }

    /** La disdetta del titolare: qualsiasi prenotazione attiva non ancora iniziata (StaffCancellation). */
    public function staffCancellation(int $bookingId, bool $withinLimit): string
    {
        if (!$withinLimit) {
            return 'Throttled';
        }
        $row = $this->database->fetchOne('SELECT active, starts_at FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($row === null) {
            return 'NotFound';
        }
        if ($row->nullableInt('active') === null) {
            return 'AlreadyCancelled';
        }

        return $this->now < $row->dateTime('starts_at') ? 'Cancelled' : 'NotFound';
    }

    /** Il cliente in quella fascia: una al giorno, al massimo $maxUpcoming future, poi i posti (PdoBookingRepository). */
    private function seatFor(User $customer, ScheduledSlot $slot, ?int $maxUpcoming, int $capacity): string
    {
        $sameDay = $this->database->fetchOne(
            'SELECT slot_time FROM bookings WHERE user_id = :u AND slot_date = :d AND active = 1',
            ['u' => $customer->id, 'd' => $slot->date->value],
        );
        if ($sameDay !== null) {
            return $sameDay->string('slot_time') === $slot->time->value ? 'AlreadyYours' : 'AlreadyBooked';
        }
        $upcoming = $this->count(
            'SELECT COUNT(*) AS total FROM bookings WHERE user_id = :u AND active = 1 AND starts_at > :now',
            ['u' => $customer->id, 'now' => UtcDateTime::format($this->now)],
        );
        if ($maxUpcoming !== null && $upcoming >= $maxUpcoming) {
            return 'TooManyUpcoming';
        }

        return $this->taken($slot) >= $capacity ? 'Full' : 'Booked';
    }

    private function taken(ScheduledSlot $slot): int
    {
        return $this->count('SELECT COUNT(*) AS total FROM bookings WHERE slot_date = :d AND slot_time = :t AND active = 1', ['d' => $slot->date->value, 't' => $slot->time->value]);
    }

    /**
     * @param array<string, int|string|null> $parameters
     */
    private function count(string $sql, array $parameters): int
    {
        return $this->database->fetchOne($sql, $parameters)?->int('total') ?? 0;
    }

    /** Le prenotazioni dal sito sono accese (nel file e dal pannello). */
    public function online(): bool
    {
        return $this->calendar->rules()->online;
    }

    private static function day(string $value): LocalDate
    {
        return LocalDate::tryFrom($value) ?? throw new LogicException($value);
    }
}
