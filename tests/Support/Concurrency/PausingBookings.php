<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use Closure;
use DateTimeImmutable;
use FourStreet\Account\FullName;
use FourStreet\Booking\BookingRepository;
use FourStreet\Booking\BookingResult;
use FourStreet\Booking\CreatedBy;
use FourStreet\Booking\ScheduledSlot;
use FourStreet\Tests\Support\ForwardingBookings;

/**
 * Le prenotazioni vere, con una sosta prima di prenotare: il servizio ha già letto l'orario e deciso che la fascia c'è,
 * la transazione non è ancora cominciata. È la finestra in cui un'altra richiesta (il titolare che chiude il giorno)
 * può passare tutta intera.
 */
final class PausingBookings extends ForwardingBookings
{
    public function __construct(
        BookingRepository $inner,
        private readonly RaceWorker $worker,
    ) {
        parent::__construct($inner);
    }

    public function place(int $userId, ScheduledSlot $slot, int $capacity, ?int $maxUpcoming, DateTimeImmutable $now, CreatedBy $createdBy, ?Closure $recheck = null): BookingResult
    {
        $this->worker->pause('before-place');

        return parent::place($userId, $slot, $capacity, $maxUpcoming, $now, $createdBy, $recheck);
    }

    public function placeGuest(FullName $guest, ScheduledSlot $slot, int $capacity, int $staffId, DateTimeImmutable $now, ?Closure $recheck = null): BookingResult
    {
        $this->worker->pause('before-place');

        return parent::placeGuest($guest, $slot, $capacity, $staffId, $now, $recheck);
    }
}
