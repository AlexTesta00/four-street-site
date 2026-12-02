<?php

declare(strict_types=1);

namespace FourStreet\Tests\Stress;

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
 * Le sequenze casuali di richieste vere (BookingSimulation), tante: 100 semi da 80 passi, per FOURSTREET_STRESS_SCALE.
 * Solo nella suite "stress" (composer test:stress), sul database di FOURSTREET_TEST_DATABASE_* se c'è, altrimenti su
 * SQLite. I semi sono sempre gli stessi: una sequenza fallita si rifà con FOURSTREET_SEED.
 */
#[Group('stress')]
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
final class RandomSequencesStressTest extends RandomSequences
{
    protected static function seedList(): array
    {
        return range(1000, 1000 + 100 * Stress::scale() - 1);
    }

    protected static function defaultSteps(): int
    {
        return 80;
    }
}
