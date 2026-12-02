<?php

declare(strict_types=1);

namespace FourStreet\Tests\Stress;

use FourStreet\Booking\BookingCancellation;
use FourStreet\Booking\PdoBookingRepository;
use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Booking\Schedule\RulesEditor;
use FourStreet\Booking\Schedule\ScheduleEditor;
use FourStreet\Booking\SlotBooking;
use FourStreet\Booking\Staff\GymCancellations;
use FourStreet\Booking\Staff\GymEmailSender;
use FourStreet\Booking\Staff\StaffBooking;
use FourStreet\Booking\Staff\StaffCancellation;
use FourStreet\Tests\Support\Concurrency\BookingRaces;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Le gare fra richieste vere (BookingRaces), pesanti: 15 giri per gara, per FOURSTREET_STRESS_SCALE. Solo nella suite
 * "stress" (composer test:stress), sul database di FOURSTREET_TEST_DATABASE_* se c'è (MariaDB, come in produzione),
 * altrimenti su un file SQLite temporaneo.
 */
#[Group('stress')]
#[Group('processes')]
#[CoversClass(PdoBookingRepository::class)]
#[CoversClass(PdoSchedule::class)]
#[CoversClass(SlotBooking::class)]
#[CoversClass(BookingCancellation::class)]
#[CoversClass(StaffBooking::class)]
#[CoversClass(StaffCancellation::class)]
#[CoversClass(ScheduleEditor::class)]
#[CoversClass(RulesEditor::class)]
#[CoversClass(GymCancellations::class)]
#[CoversClass(GymEmailSender::class)]
final class ConcurrentBookingStressTest extends BookingRaces
{
    protected static function rounds(): int
    {
        return 15 * Stress::scale();
    }
}
