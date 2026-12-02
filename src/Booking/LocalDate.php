<?php

declare(strict_types=1);

namespace FourStreet\Booking;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Stringable;

/**
 * Un giorno del calendario, senza ora né fuso: "2026-12-07". Le fasce sono giorni locali del sito
 * (Europe/Rome): il giorno di un istante si chiede con of(), l'istante di una fascia con at().
 * I conti sui giorni si fanno sul calendario, mai sommando 24 ore: il cambio dell'ora non li sposta.
 * Si legge solo un anno di quattro cifre (tryFrom()), ma i conti possono uscirne: il lunedì prima del 0000-01-01 è
 * "-0001-12-27", due mesi dopo il 9999-12-31 è "10000-03-01". Restano giorni veri, che si spostano e si confrontano
 * come gli altri (un parametro ai bordi del calendario non diventa mai un errore): nessuna portata li accetta.
 */
final readonly class LocalDate implements Stringable
{
    private const string FORMAT = 'Y-m-d';

    private const string PATTERN = '/\A\d{4}-\d{2}-\d{2}\z/';

    /** Anche gli anni nati dai conti: negativi, o di più di quattro cifre. */
    private const string ANY_YEAR = '/\A(-?\d{4,})-(\d{2})-(\d{2})\z/';

    private function __construct(
        public string $value,
    ) {}

    /** Il giorno scritto come AAAA-MM-GG, oppure null se il formato è diverso o il giorno non esiste (31 aprile). */
    public static function tryFrom(string $value): ?self
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, self::utc());

        return $date !== false && $date->format(self::FORMAT) === $value ? new self($value) : null;
    }

    /** Il giorno in cui cade un istante, nel fuso indicato (quello del sito). */
    public static function of(DateTimeImmutable $moment, DateTimeZone $timezone): self
    {
        return new self($moment->setTimezone($timezone)->format(self::FORMAT));
    }

    /** Lo stesso giorno spostato di $days giorni sul calendario (anche all'indietro). */
    public function addDays(int $days): self
    {
        return new self($this->calendarDay()->modify(sprintf('%+d days', $days))->format(self::FORMAT));
    }

    public function weekday(): Weekday
    {
        return Weekday::from((int) $this->calendarDay()->format('N'));
    }

    /**
     * L'istante in cui comincia quell'ora in questo giorno, nel fuso indicato, oppure null se quel giorno
     * l'ora non esiste: le 02:30 del giorno in cui si passa all'ora legale. Nel giorno del ritorno all'ora
     * solare un'ora doppia vale una volta sola, quella che sceglie PHP (la seconda).
     */
    public function at(SlotTime $time, DateTimeZone $timezone): ?DateTimeImmutable
    {
        $text = $this->value . ' ' . $time->value;
        $moment = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $text, $timezone);

        return $moment !== false && $moment->format('Y-m-d H:i') === $text ? $moment : null;
    }

    /**
     * Il giorno come data a mezzanotte UTC: solo per leggerne giorno, mese, anno e giorno della settimana
     * (per esempio con ItalianDateFormatter), mai come istante.
     */
    public function calendarDay(): DateTimeImmutable
    {
        [$year, $month, $day] = self::parts($this->value);

        // setDate() vale per ogni anno, anche quelli che createFromFormat() non legge ("-0001", "10000").
        return (new DateTimeImmutable('@0'))->setTimezone(self::utc())->setDate($year, $month, $day);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function isBefore(self $other): bool
    {
        return $this->compare($other) < 0;
    }

    public function isAfter(self $other): bool
    {
        return $this->compare($other) > 0;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /** Prima (negativo), lo stesso giorno (zero) o dopo (positivo). */
    private function compare(self $other): int
    {
        // Fra due anni di quattro cifre (AAAA-MM-GG, dieci caratteri) l'ordine del testo è quello del calendario;
        // un anno nato dai conti ("-0001", "10000") si confronta per numeri.
        if (strlen($this->value) === 10 && strlen($other->value) === 10) {
            return strcmp($this->value, $other->value);
        }

        return self::parts($this->value) <=> self::parts($other->value);
    }

    /**
     * Anno, mese e giorno di un valore scritto da tryFrom(), of() o addDays().
     *
     * @return array{int, int, int}
     */
    private static function parts(string $value): array
    {
        if (preg_match(self::ANY_YEAR, $value, $parts) !== 1) {
            // tryFrom(), of() e addDays() scrivono solo giorni così: qui non si arriva.
            throw new LogicException(sprintf('Giorno non valido: "%s".', $value));
        }

        return [(int) $parts[1], (int) $parts[2], (int) $parts[3]];
    }

    private static function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }
}
