<?php

declare(strict_types=1);

namespace FourStreet\Booking\Schedule;

use FourStreet\Account\User;
use FourStreet\Booking\Staff\StaffThrottle;
use FourStreet\Clock\Clock;
use FourStreet\Database\ConflictRetry;
use FourStreet\Security\RateLimit\RateLimiter;

/**
 * Le regole delle prenotazioni che il titolare cambia dal pannello: si salvano tutte insieme, e da lì valgono al posto
 * di quelle del file. Non toccano le prenotazioni già fatte: meno giorni prenotabili o meno prenotazioni future
 * valgono per le prossime, chi ha già prenotato resta prenotato.
 *
 * Due salvataggi insieme (due telefoni) passano uno alla volta e resta l'ultimo, tutto intero. Su MySQL e MariaDB la
 * prima volta, quando le righe delle regole non ci sono ancora, i due si possono bloccare a vicenda: il database ne
 * ferma uno (stallo), e quello si rifà da capo dopo una breve attesa (ConflictRetry), come una modifica dell'orario.
 */
final readonly class RulesEditor
{
    public function __construct(
        private ScheduleStore $schedule,
        private RateLimiter $limiter,
        private Clock $clock,
        private ConflictRetry $conflicts = new ConflictRetry(),
    ) {}

    /** Salva le regole. Ogni invio conta per il limite dei tentativi delle modifiche del titolare (una volta sola). */
    public function save(User $staff, RulesChange $rules): RulesOutcome
    {
        $limit = StaffThrottle::hitSchedule($this->limiter, $staff);
        if (!$limit->allowed) {
            return RulesOutcome::throttled($limit->retryAfter);
        }

        $this->conflicts->run(function () use ($rules, $staff): void {
            $this->schedule->saveRules($rules, $staff->id, $this->clock->now());
        });

        return RulesOutcome::saved();
    }
}
