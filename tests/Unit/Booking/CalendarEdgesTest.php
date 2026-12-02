<?php

declare(strict_types=1);

namespace FourStreet\Tests\Unit\Booking;

use FourStreet\Admin\Form\ClosureForm;
use FourStreet\Booking\BookingCalendar;
use FourStreet\Booking\LocalDate;
use FourStreet\Booking\Schedule\ScheduleChange;
use FourStreet\Booking\Staff\Month;
use FourStreet\Booking\Weekday;
use FourStreet\Http\Request;
use FourStreet\Tests\Support\FrozenClock;
use FourStreet\Tests\Support\SiteFixture;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * I conti sui giorni ai bordi del calendario: si legge solo un anno di quattro cifre, ma i conti ne escono (il lunedì
 * prima del 0000-01-01, due mesi dopo il 9999-12-31). Quei giorni restano giorni veri: si spostano, si confrontano e
 * hanno il loro giorno della settimana, e nessuna portata li accetta. Così un parametro ai bordi del calendario non
 * diventa mai un errore (prima: "Giorno non valido: -0001-12-27" e "Intervallo non valido" fino al 9999).
 */
#[CoversClass(LocalDate::class)]
#[CoversClass(BookingCalendar::class)]
#[CoversClass(ScheduleChange::class)]
#[CoversClass(ClosureForm::class)]
#[CoversClass(Month::class)]
final class CalendarEdgesTest extends TestCase
{
    public function testTheDaysBeforeYearZeroAreRealDays(): void
    {
        $first = self::day('0000-01-01');
        $monday = $first->addDays(-5);

        self::assertSame('-0001-12-27', $monday->value);
        self::assertSame(Weekday::Monday, $monday->weekday());
        self::assertSame(Weekday::Saturday, $first->weekday());
        self::assertSame('0000-01-02', $monday->addDays(6)->value);
        self::assertTrue($monday->isBefore($first));
        self::assertFalse($monday->isAfter($first));
        self::assertTrue($first->isAfter($monday));
        self::assertFalse($monday->equals($first));
        self::assertSame('-0001-12-31', $first->addDays(-1)->value);
        self::assertTrue($first->addDays(-1)->isAfter($monday), 'Dentro l\'anno -1 l\'ordine è quello del calendario.');
        self::assertTrue($first->addDays(-400)->isBefore($monday), 'Anche fra l\'anno -2 e l\'anno -1.');
        self::assertTrue($monday->isAfter($first->addDays(-400)));
        self::assertSame('-0001', $monday->calendarDay()->format('Y'));
        self::assertSame('0000-01-01', $monday->addDays(5)->value);
    }

    public function testTheDaysAfterYear9999AreRealDays(): void
    {
        $last = self::day('9999-12-31');
        $next = $last->addDays(1);

        self::assertSame('10000-01-01', $next->value);
        self::assertTrue($next->isAfter($last));
        self::assertFalse($next->isBefore($last));
        self::assertTrue($last->isBefore($next));
        self::assertSame('10000-03-01', $last->addDays(ScheduleChange::MAX_DAYS - 1)->value);
        self::assertTrue($last->addDays(ScheduleChange::MAX_DAYS - 1)->isAfter($next));
        self::assertSame('9999-12-31', $next->addDays(-1)->value);
        self::assertSame(Weekday::Saturday, $next->weekday());
        self::assertTrue($next->isAfter(self::day('2026-12-07')));
        self::assertTrue(self::day('2026-12-07')->isBefore($next));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'il giorno dopo il 9999-12-31' => ['10000-01-01'];
        yield 'un anno negativo' => ['-0001-12-27'];
        yield 'il giorno zero' => ['0000-00-00'];
    }

    #[DataProvider('unreadable')]
    public function testOnlyFourDigitYearsAreRead(string $value): void
    {
        self::assertNull(LocalDate::tryFrom($value));
    }

    public function testNoDayOutsideTheFourDigitYearsIsWithinReach(): void
    {
        $calendar = BookingCalendar::forSite(SiteFixture::config());
        $now = FrozenClock::at('2026-11-25 08:00:00')->now();

        foreach (['-0001-12-27' => self::day('0000-01-01')->addDays(-5), '10000-01-01' => self::day('9999-12-31')->addDays(1)] as $value => $day) {
            self::assertSame($value, $day->value);
            self::assertFalse($calendar->isWithinReach($day, $now), $value);
            self::assertFalse($calendar->isBookableDay($day, $now), $value);
        }
        self::assertTrue($calendar->isBeyondBookableDays(self::day('9999-12-31')->addDays(1), $now));
        self::assertFalse($calendar->isBeyondBookableDays(self::day('0000-01-01')->addDays(-5), $now));
    }

    public function testTheLastDaysOf9999MakeARangeLikeAnyOther(): void
    {
        $close = ScheduleChange::close(self::day('9999-12-31'), self::day('9999-12-31'), null);
        self::assertSame(['9999-12-31'], array_map(static fn(LocalDate $day): string => $day->value, $close->days()));

        $reopen = ScheduleChange::reopen(self::day('9999-11-01'), self::day('9999-12-31'));
        self::assertCount(61, $reopen->days());
        self::assertSame('9999-12-31', $reopen->to()->value);

        $this->expectException(InvalidArgumentException::class);
        ScheduleChange::reopen(self::day('9999-10-01'), self::day('9999-12-31'));
    }

    public function testTheClosureFormCountsTheDaysAtTheEndOfTheCalendarToo(): void
    {
        $single = ClosureForm::fromRequest(self::closure('9999-12-31', ''));
        self::assertTrue($single->isValid());
        self::assertSame('9999-12-31', $single->change()->to()->value);

        $twoMonths = ClosureForm::fromRequest(self::closure('9999-11-01', '9999-12-31'));
        self::assertTrue($twoMonths->isValid(), '61 giorni: entro i 62.');

        $tooLong = ClosureForm::fromRequest(self::closure('9999-10-01', '9999-12-31'));
        self::assertFalse($tooLong->isValid());
    }

    public function testTheMonthsAtTheEdges(): void
    {
        self::assertNull(Month::tryFrom('0000-00'));
        self::assertNull(Month::tryFrom('10000-01'));
        self::assertSame('9999-12-31', Month::tryFrom('9999-12')?->last()->value);
        self::assertSame('0000-01-01', Month::tryFrom('0000-01')?->first()->value);
    }

    private static function closure(string $from, string $to): Request
    {
        return Request::create('POST', '/gestione/chiusure/', [], ['azione' => 'chiudi', 'da' => $from, 'a' => $to, 'nota' => '']);
    }

    private static function day(string $value): LocalDate
    {
        return LocalDate::tryFrom($value) ?? self::fail(sprintf('Giorno non valido: %s.', $value));
    }
}
