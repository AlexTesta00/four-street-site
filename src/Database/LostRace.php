<?php

declare(strict_types=1);

namespace FourStreet\Database;

use Throwable;

/**
 * Un'eccezione che vuol dire: la transazione ha perso una gara con un'altra, e va rifatta da capo. ConflictRetry la
 * riprova come uno stallo del database.
 */
interface LostRace extends Throwable {}
