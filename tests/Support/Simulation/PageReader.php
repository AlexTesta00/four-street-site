<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Simulation;

/**
 * I numeri che le pagine mostrano, letti dall'HTML come li vede chi le guarda: i posti presi di ogni fascia (i quadrati
 * pieni), le prenotazioni dell'account, le persone di ogni giorno del mese. La simulazione li confronta con le righe
 * del database: una pagina che mostra un numero diverso da quello vero è un errore anche se il database è giusto.
 */
final class PageReader
{
    /**
     * La pagina /prenota/: il giorno scelto e, per ogni sua fascia, i posti presi (anche quello del visitatore).
     *
     * @return array{day: string|null, slots: array<string, int>, mine: list<string>}
     */
    public static function bookingDay(string $html): array
    {
        $day = preg_match('#<a href="/prenota/\?giorno=(\d{4}-\d{2}-\d{2})" class="fs-day[^"]*" aria-current="page">#', $html, $match) === 1 ? $match[1] : null;
        $slots = [];
        $mine = [];
        $list = self::between($html, '<ul class="fs-slots"', '</ul>');
        foreach (self::blocks($list, '<li>', '</li>') as $block) {
            if (preg_match('#Fascia delle </span>(\d{2}:\d{2})#', $block, $time) !== 1) {
                continue;
            }
            $slots[$time[1]] = substr_count($block, 'fs-seat--taken') + substr_count($block, 'fs-seat--mine');
            if (str_contains($block, 'fs-seat--mine')) {
                $mine[] = $time[1];
            }
        }

        return ['day' => $day, 'slots' => $slots, 'mine' => $mine];
    }

    /**
     * La landing con le fasce vere: il giorno mostrato e i posti presi di ogni sua fascia; giorno null se mostra altro.
     *
     * @return array{day: string|null, slots: array<string, int>}
     */
    public static function landing(string $html): array
    {
        $day = preg_match('#<input type="hidden" name="giorno" value="(\d{4}-\d{2}-\d{2})">#', $html, $match) === 1 ? $match[1] : null;
        $slots = [];
        foreach (self::blocks($html, '<label class="fs-slot">', '</label>') as $block) {
            if (preg_match('#name="fascia" value="(\d{2}:\d{2})"#', $block, $time) === 1) {
                $slots[$time[1]] = substr_count($block, 'fs-seat--taken');
            }
        }

        return ['day' => $day, 'slots' => $slots];
    }

    /**
     * Le prenotazioni dell'account, dalla prima: "Lunedì 7 dicembre, dalle 18:30 alle 19:30 · posto 1".
     *
     * @return list<string>
     */
    public static function agenda(string $html): array
    {
        $entries = [];
        foreach (self::blocks($html, '<li class="fs-agenda__item', '</li>') as $block) {
            if (preg_match('#<p class="fs-agenda__when"><span class="sr-only">([^<]+)</span>#', $block, $when) === 1
                && preg_match('#<p class="fs-agenda__meta">Posto (\d+) di \d+</p>#', $block, $seat) === 1) {
                $entries[] = html_entity_decode($when[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' · posto ' . $seat[1];
            }
        }

        return $entries;
    }

    /**
     * Il giorno del pannello: per ogni fascia mostrata (anche fuori dall'orario) le persone prenotate ("3/5").
     *
     * @return array<string, int>
     */
    public static function roster(string $html): array
    {
        $slots = [];
        foreach (self::blocks($html, '<section class="fs-roster', '</section>') as $block) {
            if (preg_match('#Fascia delle </span>(\d{2}:\d{2})#', $block, $time) === 1
                && preg_match('#<span class="fs-roster__count">(\d+)/\d+</span>#', $block, $count) === 1) {
                $slots[$time[1]] = (int) $count[1];
            }
        }

        return $slots;
    }

    /**
     * Il calendario del mese: per ogni giorno le persone prenotate che mostra, e se è chiuso.
     *
     * @return array<string, array{closed: bool, booked: int|null, outside: int}>
     */
    public static function month(string $html): array
    {
        $days = [];
        preg_match_all('#<a href="/gestione/\?giorno=(\d{4}-\d{2}-\d{2})"[^>]*>\s*<span class="sr-only">([^<]+)</span>#', $html, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $day, $spoken]) {
            $text = html_entity_decode($spoken, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $booked = match (true) {
                str_contains($text, 'nessuno prenotato') => 0,
                preg_match('#(\d+) prenotat[oi]\b#', $text, $people) === 1 => (int) $people[1],
                default => null,
            };
            $outside = match (true) {
                str_contains($text, 'una prenotazione fuori dall\'orario') => 1,
                preg_match('#(\d+) prenotazioni fuori dall\'orario#', $text, $out) === 1 => (int) $out[1],
                default => 0,
            };
            $days[$day] = ['closed' => $booked === null, 'booked' => $booked, 'outside' => $outside];
        }

        return $days;
    }

    /** Il pezzo di HTML fra due segni, il primo dopo l'altro; vuoto se non c'è. */
    private static function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        if ($from === false) {
            return '';
        }
        $to = strpos($html, $end, $from);

        return $to === false ? substr($html, $from) : substr($html, $from, $to - $from);
    }

    /**
     * I pezzi di HTML che cominciano con $start e finiscono al primo $end dopo.
     *
     * @return list<string>
     */
    private static function blocks(string $html, string $start, string $end): array
    {
        $blocks = [];
        $offset = 0;
        while (($from = strpos($html, $start, $offset)) !== false) {
            $to = strpos($html, $end, $from);
            if ($to === false) {
                break;
            }
            $blocks[] = substr($html, $from, $to - $from);
            $offset = $to + strlen($end);
        }

        return $blocks;
    }
}
