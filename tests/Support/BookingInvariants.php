<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support;

use DateTimeImmutable;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\GymEmail;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Booking\SlotTime;
use FourStreet\Config\SiteConfig;
use FourStreet\Database\Database;
use FourStreet\Database\UtcDateTime;

/**
 * Le regole che le prenotazioni nel database rispettano sempre, dopo qualunque sequenza di richieste, anche insieme:
 *
 * - in ogni fascia al più tanti posti attivi quanti la capienza, ognuno con un numero diverso, da 1 alla capienza;
 * - per ogni cliente al più una prenotazione attiva al giorno; per chi non ha l'account, un nome una volta per fascia;
 * - la persona è un cliente oppure, solo se l'ha inserita la palestra, un nome;
 * - attiva vuol dire con il posto e senza disdetta; disdetta vuol dire senza posto, con quando e chi l'ha disdetta;
 * - l'email della palestra c'è solo per le disdette della palestra a un cliente registrato, mai rimasta "in invio";
 * - nessuna prenotazione attiva non ancora iniziata sta in una fascia che l'orario non ha (si presenterebbe a palestra
 *   chiusa), e il suo inizio è quello della sua fascia.
 *
 * L'orario si legge da capo, come lo vede il sito adesso.
 */
final readonly class BookingInvariants
{
    public function __construct(
        private Database $database,
        private SiteConfig $site,
    ) {}

    /**
     * Le regole violate adesso, a parole (con il numero della prenotazione); vuoto se valgono tutte.
     *
     * @return list<string>
     */
    public function violations(DateTimeImmutable $now): array
    {
        $calendar = BookingCalendar::from(new PdoSchedule($this->database, $this->site->booking), $this->site);
        $capacity = $calendar->rules()->capacity;
        $violations = [];
        $seats = [];
        $days = [];
        $guests = [];

        foreach ($this->database->fetchAll(
            'SELECT id, user_id, guest_name, slot_date, slot_time, starts_at, seat, active, created_by, cancelled_at, cancelled_by, gym_email FROM bookings ORDER BY id',
        ) as $row) {
            $id = $row->int('id');
            $user = $row->nullableInt('user_id');
            $guest = $row->nullableString('guest_name');
            $date = $row->string('slot_date');
            $time = $row->string('slot_time');
            $slot = $date . ' ' . $time;
            $seat = $row->nullableInt('seat');
            $cancelledBy = $row->nullableString('cancelled_by');
            $gymEmail = $row->nullableString('gym_email');
            $active = $row->nullableInt('active') !== null;

            if (($user === null) === ($guest === null) || ($guest !== null && $row->string('created_by') !== 'admin')) {
                $violations[] = sprintf('Prenotazione %d: la persona deve essere un cliente oppure un nome inserito dalla palestra.', $id);
            }

            if ($active) {
                if ($seat === null || $seat < 1 || $seat > $capacity) {
                    $violations[] = sprintf('Prenotazione %d attiva nella fascia %s: posto %s fuori da 1-%d.', $id, $slot, $seat ?? 'nessuno', $capacity);
                }
                if ($row->nullableString('cancelled_at') !== null || $cancelledBy !== null || $gymEmail !== null) {
                    $violations[] = sprintf('Prenotazione %d attiva con i segni di una disdetta.', $id);
                }
                $seats[$slot][] = $seat;
                if ($user !== null) {
                    $days[$user . ' ' . $date][] = $id;
                }
                if ($guest !== null) {
                    $guests[$slot . ' ' . $guest][] = $id;
                }
                $violations = [...$violations, ...self::scheduled($calendar, $id, $date, $time, $row->string('starts_at'), $now)];

                continue;
            }

            if ($seat !== null || $row->nullableString('cancelled_at') === null || $cancelledBy === null) {
                $violations[] = sprintf('Prenotazione %d disdetta: deve avere il posto libero, l\'ora e l\'autore della disdetta.', $id);
            }
            $owed = $cancelledBy === 'admin' && $user !== null;
            if ($owed && GymEmail::tryFrom($gymEmail ?? '') === null) {
                $violations[] = sprintf('Prenotazione %d disdetta dalla palestra a un cliente: l\'email della palestra deve avere uno stato, non "%s".', $id, $gymEmail ?? 'nessuno');
            }
            if (!$owed && $gymEmail !== null) {
                $violations[] = sprintf('Prenotazione %d: un\'email della palestra ("%s") che non è dovuta.', $id, $gymEmail);
            }
            if ($gymEmail === GymEmail::Sending->value) {
                $violations[] = sprintf('Prenotazione %d: l\'email della palestra è rimasta "in invio".', $id);
            }
        }

        foreach ($seats as $slot => $taken) {
            if (count($taken) > $capacity) {
                $violations[] = sprintf('Fascia %s: %d prenotazioni attive su %d posti.', $slot, count($taken), $capacity);
            }
            if (count(array_unique($taken)) !== count($taken)) {
                $violations[] = sprintf('Fascia %s: lo stesso posto preso due volte (%s).', $slot, implode(', ', $taken));
            }
        }
        foreach ($days as $key => $ids) {
            if (count($ids) > 1) {
                $violations[] = sprintf('Cliente e giorno %s: %d prenotazioni attive (%s), al più una.', $key, count($ids), implode(', ', $ids));
            }
        }
        foreach ($guests as $key => $ids) {
            if (count($ids) > 1) {
                $violations[] = sprintf('Fascia e nome %s: %d prenotazioni attive (%s), al più una.', $key, count($ids), implode(', ', $ids));
            }
        }

        return $violations;
    }

    /**
     * Una prenotazione attiva che non è ancora iniziata sta in una fascia vera dell'orario, con il suo inizio.
     *
     * @return list<string>
     */
    private static function scheduled(BookingCalendar $calendar, int $id, string $date, string $time, string $startsAt, DateTimeImmutable $now): array
    {
        $day = LocalDate::tryFrom($date);
        $start = SlotTime::tryFrom($time);
        if ($day === null || $start === null) {
            return [sprintf('Prenotazione %d: fascia scritta male (%s %s).', $id, $date, $time)];
        }
        if ($startsAt <= UtcDateTime::format($now)) {
            return [];
        }
        $slot = $calendar->slot($day, $start);
        if ($slot === null) {
            return [sprintf('Prenotazione %d attiva il %s alle %s, che deve ancora cominciare, in una fascia che l\'orario non ha: il cliente troverebbe la palestra chiusa.', $id, $date, $time)];
        }
        if (UtcDateTime::format($slot->startsAt) !== $startsAt) {
            return [sprintf('Prenotazione %d: comincia alle %s UTC, la sua fascia alle %s UTC.', $id, $startsAt, UtcDateTime::format($slot->startsAt))];
        }

        return [];
    }
}
