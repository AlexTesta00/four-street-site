<?php

declare(strict_types=1);

use FourStreet\Tests\Support\Concurrency\RaceWorker;

// Un processo PHP separato per le gare fra richieste: legge i lavori da STDIN e risponde su STDOUT, una riga per
// messaggio (il protocollo è in RaceWorker). Lo avvia tests/Support/Concurrency/Workers.php.
require dirname(__DIR__, 3) . '/vendor/autoload.php';

exit((new RaceWorker(STDIN, STDOUT))->run());
