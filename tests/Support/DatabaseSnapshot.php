<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support;

use FourStreet\Booking\Schedule\PdoSchedule;
use FourStreet\Database\Database;
use FourStreet\Database\Row;

/**
 * Le tabelle delle prenotazioni, dell'orario e delle regole, riga per riga, in un momento: per dire che una richiesta
 * rifiutata non ha scritto nulla. Restano fuori i contatori dei tentativi (rate_limits: ogni invio conta, anche quello
 * rifiutato), le sessioni (ogni richiesta tocca la sua) e la riga tecnica del blocco dell'orario (PdoSchedule::LOCK_KEY):
 * una modifica dell'orario la scrive la prima volta che blocca l'orario, anche se poi non cambia nulla.
 */
final readonly class DatabaseSnapshot
{
    /** Per ogni tabella le colonne con il loro tipo ("int" o "string"), nell'ordine in cui si confrontano le righe. */
    private const array TABLES = [
        'bookings' => [
            'id' => 'int',
            'user_id' => 'int',
            'guest_name' => 'string',
            'slot_date' => 'string',
            'slot_time' => 'string',
            'starts_at' => 'string',
            'seat' => 'int',
            'active' => 'int',
            'created_at' => 'string',
            'created_by' => 'string',
            'cancelled_at' => 'string',
            'cancelled_by' => 'string',
            'gym_email' => 'string',
        ],
        'booking_settings' => ['name' => 'string', 'value' => 'string', 'updated_by' => 'int', 'updated_at' => 'string'],
        'schedule_weekly_slots' => ['id' => 'int', 'weekday' => 'int', 'slot_time' => 'string', 'valid_from' => 'string', 'valid_until' => 'string'],
        'schedule_days' => ['slot_date' => 'string', 'closed' => 'int', 'note' => 'string', 'updated_by' => 'int', 'updated_at' => 'string'],
        'schedule_day_slots' => ['slot_date' => 'string', 'slot_time' => 'string'],
    ];

    /**
     * @param array<string, list<array<string, int|string|null>>> $tables tabella => righe
     */
    private function __construct(
        public array $tables,
    ) {}

    public static function of(Database $database): self
    {
        $tables = [];
        foreach (self::TABLES as $table => $columns) {
            $names = array_keys($columns);
            $where = $table === 'booking_settings' ? sprintf(" WHERE name <> '%s'", PdoSchedule::LOCK_KEY) : '';
            $rows = $database->fetchAll(sprintf('SELECT %s FROM %s%s ORDER BY %s', implode(', ', $names), $table, $where, implode(', ', $names)));
            $tables[$table] = array_map(
                static function (Row $row) use ($columns): array {
                    $values = [];
                    foreach ($columns as $column => $type) {
                        $values[$column] = $type === 'int' ? $row->nullableInt($column) : $row->nullableString($column);
                    }

                    return $values;
                },
                $rows,
            );
        }

        return new self($tables);
    }

    /** Quante righe ha una tabella della fotografia. */
    public function count(string $table): int
    {
        return count($this->tables[$table] ?? []);
    }
}
