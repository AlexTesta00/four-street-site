<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Simulation;

use FourStreet\Booking\BookingEmails;
use FourStreet\Booking\LocalDate;
use FourStreet\Database\Database;
use FourStreet\Mail\Message;
use FourStreet\Text\ItalianDateFormatter;
use LogicException;

/**
 * Le email che un passo della simulazione doveva mandare, dedotte da come sono cambiate le righe delle prenotazioni:
 *
 * - una prenotazione nuova di un cliente registrato: la conferma, con l'evento della sua prenotazione;
 * - una prenotazione disdetta dal cliente: l'email della disdetta;
 * - un'email della palestra diventata "partita": l'email della disdetta della palestra, con il perché e mai la nota
 *   interna del titolare.
 *
 * Una per ciascuna, al cliente giusto, con giorno e ora della fascia nel fuso del sito; nessuna se la posta era giù
 * (allora la conferma e la disdetta non partono, e l'email della palestra resta da mandare); nessun'altra, mai.
 */
final readonly class MailLedger
{
    /**
     * @param array<int, array{user: int|null, email: string|null, date: string, time: string, active: bool, by: string|null, gym: string|null}> $rows
     */
    private function __construct(
        private array $rows,
    ) {}

    /** Le prenotazioni adesso, con l'email del loro cliente. */
    public static function of(Database $database): self
    {
        $rows = [];
        foreach ($database->fetchAll(
            'SELECT b.id AS id, b.user_id AS user_id, u.email AS email, b.slot_date AS slot_date, b.slot_time AS slot_time,'
            . ' b.active AS active, b.cancelled_by AS cancelled_by, b.gym_email AS gym_email'
            . ' FROM bookings b LEFT JOIN users u ON u.id = b.user_id ORDER BY b.id',
        ) as $row) {
            $rows[$row->int('id')] = [
                'user' => $row->nullableInt('user_id'),
                'email' => $row->nullableString('email'),
                'date' => $row->string('slot_date'),
                'time' => $row->string('slot_time'),
                'active' => $row->nullableInt('active') !== null,
                'by' => $row->nullableString('cancelled_by'),
                'gym' => $row->nullableString('gym_email'),
            ];
        }

        return new self($rows);
    }

    /**
     * Le email che il passo, da $before a $this, doveva mandare: "indirizzo|oggetto", in ordine.
     *
     * @return list<string>
     */
    public function expectedSince(self $before, bool $mailUp, ItalianDateFormatter $dates): array
    {
        $expected = [];
        foreach ($this->rows as $id => $row) {
            $old = $before->rows[$id] ?? null;
            $email = $row['email'];
            if ($email === null) {
                continue;
            }
            if ($old === null && $row['active'] && $mailUp) {
                $expected[] = $email . '|' . self::subject('Prenotazione confermata', $row, $dates);
            }
            if (($old === null || $old['active']) && !$row['active'] && $row['by'] === 'customer' && $mailUp) {
                $expected[] = $email . '|' . self::subject('Prenotazione disdetta', $row, $dates);
            }
            if ($row['gym'] === 'sent' && ($old === null || $old['gym'] !== 'sent')) {
                $expected[] = $email . '|' . self::subject('Prenotazione disdetta dalla palestra', $row, $dates);
            }
        }
        sort($expected);

        return $expected;
    }

    /**
     * Le email davvero mandate, come expectedSince(): "indirizzo|oggetto", in ordine.
     *
     * @param list<Message> $messages
     *
     * @return list<string>
     */
    public static function actual(array $messages): array
    {
        $actual = array_map(static fn(Message $message): string => $message->to->email . '|' . $message->subject, $messages);
        sort($actual);

        return $actual;
    }

    /**
     * Gli errori nelle email di un passo: la conferma porta l'evento della sua prenotazione, nessuna porta una nota
     * interna del titolare, quella della palestra dice il perché solo come lo dice il sito.
     *
     * @param list<Message> $messages
     *
     * @return list<string>
     */
    public function problems(array $messages): array
    {
        $problems = [];
        foreach ($messages as $message) {
            $text = $message->text . ' ' . $message->html;
            if (str_contains($text, 'nota-segreta')) {
                $problems[] = sprintf('L\'email "%s" contiene la nota interna del titolare.', $message->subject);
            }
            if (str_starts_with($message->subject, 'Prenotazione confermata:')) {
                $ids = [];
                foreach ($message->attachments as $attachment) {
                    if (preg_match('/UID:prenotazione-(\d+)@/', $attachment->content, $match) === 1) {
                        $ids[] = (int) $match[1];
                    }
                }
                $row = $ids === [] ? null : ($this->rows[$ids[0]] ?? null);
                if ($row === null || $row['email'] !== $message->to->email) {
                    $problems[] = sprintf('La conferma "%s" non porta l\'evento di una prenotazione di %s.', $message->subject, $message->to->email);
                }
            }
            if (str_starts_with($message->subject, 'Prenotazione disdetta dalla palestra:')
                && preg_match('/Quel giorno (la palestra resta chiusa|la fascia delle \d{2}:\d{2} non c\'è più)\./', $message->text) !== 1
                && str_contains($message->text, 'Quel giorno')) {
                $problems[] = sprintf('L\'email "%s" dice un perché che il sito non scrive.', $message->subject);
            }
            if (str_contains($message->text, BookingEmails::DAY_CLOSED) && !str_starts_with($message->subject, 'Prenotazione disdetta dalla palestra:')) {
                $problems[] = sprintf('L\'email "%s" parla di una chiusura.', $message->subject);
            }
        }

        return $problems;
    }

    /**
     * @param array{date: string, time: string} $row
     */
    private static function subject(string $lead, array $row, ItalianDateFormatter $dates): string
    {
        $day = LocalDate::tryFrom($row['date']) ?? throw new LogicException($row['date']);

        return sprintf('%s: %s, ore %s', $lead, $dates->format($day->calendarDay(), withYear: false, capitalize: false), $row['time']);
    }
}
