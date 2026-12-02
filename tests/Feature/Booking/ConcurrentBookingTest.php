<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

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
 * Le gare fra richieste vere (BookingRaces), leggere: un giro per gara, nella suite normale. Girano su un file SQLite
 * oppure, con le variabili FOURSTREET_TEST_DATABASE_* (gruppo "database", come in CI), su MariaDB.
 * La versione pesante è nella suite "stress" (tests/Stress/ConcurrentBookingStressTest.php).
 */
#[Group('database')]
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
final class ConcurrentBookingTest extends BookingRaces
{
    protected static function rounds(): int
    {
        return 1;
    }
}
