<?php

declare(strict_types=1);

namespace FourStreet\Tests\Unit\Clock;

use FourStreet\Clock\SystemPause;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SystemPause::class)]
final class SystemPauseTest extends TestCase
{
    public function testWaitsAtLeastTheGivenMicroseconds(): void
    {
        $started = hrtime(true);
        (new SystemPause())->wait(2_000);

        self::assertGreaterThanOrEqual(2_000_000, hrtime(true) - $started, 'Almeno 2 ms, in nanosecondi.');
    }

    public function testNothingToWaitIsNotAnError(): void
    {
        // usleep() con un numero negativo lancia ValueError: zero o meno non aspetta, e basta.
        $this->expectNotToPerformAssertions();

        $pause = new SystemPause();
        $pause->wait(0);
        $pause->wait(-1);
    }
}
