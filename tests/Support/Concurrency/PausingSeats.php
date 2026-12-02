<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use FourStreet\Booking\FirstFreeSeat;
use FourStreet\Booking\SeatChooser;

/**
 * Il primo posto libero, con una sosta la prima volta: PdoBookingRepository sceglie il posto dentro la transazione della
 * prenotazione, dopo i blocchi e i controlli e prima di scrivere la riga. È il momento in cui un'altra richiesta (il
 * titolare che cambia l'orario) deve aspettare, o vedere la prenotazione.
 */
final class PausingSeats implements SeatChooser
{
    private bool $paused = false;

    public function __construct(
        private readonly RaceWorker $worker,
    ) {}

    public function choose(array $taken, int $capacity): ?int
    {
        if (!$this->paused) {
            $this->paused = true;
            $this->worker->pause('in-transaction');
        }

        return FirstFreeSeat::among($taken, $capacity);
    }
}
