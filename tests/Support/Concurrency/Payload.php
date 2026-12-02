<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use InvalidArgumentException;
use JsonException;

/**
 * Un messaggio fra il processo dei test e un processo delle gare, una riga JSON: il lavoro (l'operazione, "book",
 * "cancel", "change"…, con i suoi argomenti) oppure il suo esito. Qui si legge con il tipo giusto: un valore che manca
 * o è del tipo sbagliato è un errore del test, detto chiaramente.
 */
final readonly class Payload
{
    /**
     * @param array<string, mixed> $values
     */
    private function __construct(
        private array $values,
    ) {}

    /**
     * @param array<string, mixed> $values
     */
    public static function of(array $values): self
    {
        return new self($values);
    }

    /**
     * @throws JsonException
     */
    public static function fromJson(string $json): self
    {
        $values = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($values)) {
            throw new InvalidArgumentException('Un messaggio è un oggetto JSON.');
        }
        $named = [];
        foreach ($values as $key => $value) {
            $named[(string) $key] = $value;
        }

        return new self($named);
    }

    /**
     * @throws JsonException
     */
    public function toJson(): string
    {
        return json_encode($this->values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Lo stesso messaggio con un valore in più (o cambiato). */
    public function with(string $key, mixed $value): self
    {
        return new self([...$this->values, $key => $value]);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values) && $this->values[$key] !== null;
    }

    public function string(string $key): string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) ? $value : throw new InvalidArgumentException(sprintf('Valore "%s" mancante o non testuale.', $key));
    }

    public function optionalString(string $key): ?string
    {
        return $this->has($key) ? $this->string($key) : null;
    }

    public function int(string $key): int
    {
        $value = $this->values[$key] ?? null;

        return is_int($value) ? $value : throw new InvalidArgumentException(sprintf('Valore "%s" mancante o non intero.', $key));
    }

    /** Un valore che è a sua volta un oggetto: le regole da cambiare, la modifica dell'orario. */
    public function payload(string $key): self
    {
        $value = $this->values[$key] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('Valore "%s" non è un oggetto.', $key));
        }
        $named = [];
        foreach ($value as $name => $item) {
            $named[(string) $name] = $item;
        }

        return new self($named);
    }

    /**
     * Un valore che è un elenco di oggetti, come messaggi: le email di un esito. Vuoto se manca.
     *
     * @return list<self>
     */
    public function payloads(string $key): array
    {
        $value = $this->values[$key] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('Valore "%s" non è un elenco.', $key));
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException(sprintf('Valore "%s" non è un elenco di oggetti.', $key));
            }
            $named = [];
            foreach ($item as $name => $field) {
                $named[(string) $name] = $field;
            }
            $items[] = new self($named);
        }

        return $items;
    }

    /** Un valore vero o falso; falso se manca. */
    public function flag(string $key): bool
    {
        return ($this->values[$key] ?? false) === true;
    }

    /**
     * Tutti i valori, così come sono: per le regole di config/site.php da cambiare.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return $this->values;
    }
}
