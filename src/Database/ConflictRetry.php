<?php

declare(strict_types=1);

namespace FourStreet\Database;

use Closure;
use FourStreet\Clock\Pause;
use FourStreet\Clock\SystemPause;
use PDOException;
use Random\Randomizer;

/**
 * Rifà da capo una transazione che ha perso una gara con un'altra: l'unico posto del sito per questa regola (le
 * prenotazioni, le modifiche dell'orario, le regole del pannello). Una gara persa è
 *
 * - uno stallo (SQLSTATE 40001): MySQL e MariaDB annullano per intero una delle due transazioni;
 * - su MariaDB 11.6.2+ con innodb_snapshot_isolation (attivo di serie) la riga cambiata dopo la lettura (codice 1020);
 * - un'eccezione del sito che dice lo stesso (LostRace).
 *
 * Chi perde così non ha fatto nessun passo avanti, e se ricomincia subito ritrova le stesse transazioni nello stesso
 * punto: su MariaDB venti prenotazioni dello stesso posto vanno in stallo a coppie, un giro dopo l'altro. Allora prima
 * di ogni nuovo tentativo si aspetta un poco, a caso fra metà e tutto un tetto che raddoppia a ogni gara persa
 * (FIRST_WAIT_MS, il doppio, e così via fino a MAX_WAIT_MS): le transazioni si sfasano e passano. Al più ATTEMPTS
 * tentativi, poi l'ultimo errore esce com'è; ogni altro errore esce subito, al primo.
 *
 * Nelle prove (venti processi insieme, MariaDB 12.3) una prenotazione è passata al più al settimo tentativo, dopo
 * 0,2 secondi di attese; dieci tentativi ne aspettano, in tutto, da 0,32 a 0,64.
 *
 * L'attesa e il caso si passano da fuori: nei test non si dorme davvero.
 */
final readonly class ConflictRetry
{
    /** Quante volte al più si fa la stessa transazione. */
    public const int ATTEMPTS = 10;

    /** Il tetto della prima attesa, in millisecondi: raddoppia a ogni gara persa. */
    public const int FIRST_WAIT_MS = 4;

    /** Il tetto più alto di un'attesa, in millisecondi. */
    public const int MAX_WAIT_MS = 128;

    /** Stallo fra due transazioni (MySQL, MariaDB). */
    private const string SERIALIZATION_FAILURE = '40001';

    /** MariaDB 11.6.2+ con innodb_snapshot_isolation: "la riga è cambiata dopo la tua lettura". */
    private const int RECORD_CHANGED_SINCE_READ = 1020;

    public function __construct(
        private Pause $pause = new SystemPause(),
        private Randomizer $random = new Randomizer(),
    ) {}

    /**
     * @template T
     *
     * @param Closure(): T $transaction tutta la transazione, che si rifà da capo
     *
     * @return T
     */
    public function run(Closure $transaction): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $transaction();
            } catch (PDOException|LostRace $error) {
                if ($attempt >= self::ATTEMPTS || ($error instanceof PDOException && !self::isConflict($error))) {
                    throw $error;
                }
            }
            $this->pause->wait($this->waitAfter($attempt));
        }
    }

    /** L'attesa dopo la gara persa numero $attempt, in microsecondi: fra metà e tutto il suo tetto. */
    private function waitAfter(int $attempt): int
    {
        $ceiling = min(self::MAX_WAIT_MS, self::FIRST_WAIT_MS << ($attempt - 1)) * 1000;
        $half = intdiv($ceiling, 2);

        return $half + $this->random->getInt(0, $ceiling - $half);
    }

    private static function isConflict(PDOException $error): bool
    {
        $info = $error->errorInfo ?? [];

        return ($info[0] ?? null) === self::SERIALIZATION_FAILURE || ($info[1] ?? null) === self::RECORD_CHANGED_SINCE_READ;
    }
}
