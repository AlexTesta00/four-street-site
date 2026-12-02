<?php

declare(strict_types=1);

namespace FourStreet\Tests\Feature\Booking;

use FourStreet\Admin\AdminModule;
use FourStreet\Application;
use FourStreet\Booking\BookingCancellation;
use FourStreet\Booking\BookingModule;
use FourStreet\Booking\PdoBookingRepository;
use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Booking\Schedule\ScheduleEditor;
use FourStreet\Booking\SlotBooking;
use FourStreet\Booking\Staff\GymCancellations;
use FourStreet\Booking\Staff\StaffBooking;
use FourStreet\Booking\Staff\StaffCancellation;
use FourStreet\Tests\Support\Simulation\RandomSequences;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Le sequenze casuali di richieste vere (BookingSimulation), poche e corte, nella suite normale: sempre gli stessi semi,
 * così una sequenza che fallisce si rifà uguale. Sul database dei test (SQLite in memoria, MariaDB in CI con il gruppo
 * "database"). La versione pesante, con centinaia di semi, è tests/Stress/RandomSequencesStressTest.php.
 */
#[Group('database')]
#[CoversClass(Application::class)]
#[CoversClass(BookingModule::class)]
#[CoversClass(AdminModule::class)]
#[CoversClass(SlotBooking::class)]
#[CoversClass(BookingCancellation::class)]
#[CoversClass(StaffBooking::class)]
#[CoversClass(StaffCancellation::class)]
#[CoversClass(ScheduleEditor::class)]
#[CoversClass(GymCancellations::class)]
#[CoversClass(PdoBookingRepository::class)]
#[CoversClass(PdoSchedule::class)]
final class RandomSequencesTest extends RandomSequences
{
    protected static function seedList(): array
    {
        return [20261206, 4, 11];
    }

    protected static function defaultSteps(): int
    {
        return 60;
    }
}
