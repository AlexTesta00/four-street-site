<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Simulation;

use DateTimeImmutable;

/**
 * I limiti dei tentativi come li conta il sito (RateLimiter): finestre fisse allineate all'epoca Unix, ogni invio conta,
 * anche quello rifiutato, e passa finché i tentativi della finestra non superano il massimo. Qui li conta la simulazione
 * per conto suo, per sapere prima di ogni invio se il sito deve rispondere "troppi tentativi".
 */
final class ThrottleModel
{
    /** @var array<string, int> "chiave finestra" => tentativi */
    private array $hits = [];

    /**
     * Conta un tentativo e dice se rientra nel limite.
     *
     * @param positive-int $max tentativi per finestra
     * @param positive-int $seconds durata della finestra
     */
    public function hit(string $key, int $max, int $seconds, DateTimeImmutable $now): bool
    {
        $window = $key . ' ' . intdiv($now->getTimestamp(), $seconds);
        $this->hits[$window] = ($this->hits[$window] ?? 0) + 1;

        return $this->hits[$window] <= $max;
    }
}
