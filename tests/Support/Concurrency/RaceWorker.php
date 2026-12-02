<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use Closure;
use ErrorException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Il lato del processo separato nelle gare fra richieste (tests/Support/Concurrency/worker.php): un ciclo che legge un
 * lavoro alla volta dal processo dei test, una riga per messaggio.
 *
 *   test → processo: il lavoro (una riga JSON)
 *   processo → test: "ready" quando ha costruito i servizi e aperto la connessione al database: è sulla linea di partenza
 *   test → processo: "go", a tutti i processi della gara uno dopo l'altro: partono insieme
 *   processo → test: "paused <punto>" se il lavoro chiede di fermarsi in un punto, e aspetta "continue"
 *   processo → test: l'esito (una riga JSON, con "ok": false e l'errore se qualcosa ha lanciato)
 *   test → processo: "quit" alla fine
 *
 * Ogni lavoro ha servizi e connessione suoi, come una richiesta vera (Operations): il processo serve tante richieste,
 * ma una alla volta e senza ricordare nulla dalla precedente. Ogni avviso o notice di PHP diventa un errore.
 */
final class RaceWorker
{
    /**
     * @param resource $input
     * @param resource $output
     */
    public function __construct(
        private $input,
        private $output,
    ) {}

    public function run(): int
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        while (true) {
            $line = $this->read();
            if ($line === null || $line === 'quit') {
                return 0;
            }
            $this->write($this->handle($line));
        }
    }

    /** Si ferma in un punto del lavoro: lo dice al processo dei test, e riparte quando quello risponde "continue". */
    public function pause(string $point): void
    {
        $this->write('paused ' . $point);
        $line = $this->read();
        if ($line !== 'continue') {
            throw new RuntimeException(sprintf('Fermo in "%s": aspettavo "continue", è arrivato "%s".', $point, $line ?? 'la fine'));
        }
    }

    private function handle(string $line): string
    {
        try {
            $operation = (new Operations(Payload::fromJson($line), $this))->prepare();
        } catch (Throwable $error) {
            return self::encode(['ok' => false, 'phase' => 'prepare', 'error' => self::describe($error)]);
        }

        $this->write('ready');
        $start = $this->read();
        if ($start !== 'go') {
            return self::encode(['ok' => false, 'phase' => 'start', 'error' => sprintf('Aspettavo "go", è arrivato "%s".', $start ?? 'la fine')]);
        }

        return self::execute($operation);
    }

    /**
     * @param Closure(): array<string, mixed> $operation
     */
    private static function execute(Closure $operation): string
    {
        $started = hrtime(true);
        try {
            $result = $operation();
        } catch (Throwable $error) {
            return self::encode(['ok' => false, 'phase' => 'run', 'error' => self::describe($error)]);
        }

        return self::encode(['ok' => true, 'ms' => round((hrtime(true) - $started) / 1e6, 1), ...$result]);
    }

    /**
     * La prossima riga del processo dei test, oppure null alla fine dell'ingresso (il processo dei test non c'è più).
     * L'ingresso è un socket, e PHP aspetta una riga da un socket al più default_socket_timeout secondi (60 di serie):
     * poi fgets() dà false anche se l'ingresso non è finito. Un processo resta fermo così a lungo fra due gare (quelli
     * dal quattordicesimo in poi servono solo ai venti clienti insieme): non è la fine, si aspetta ancora. I tempi
     * massimi li tiene il processo dei test (WorkerProcess).
     */
    private function read(): ?string
    {
        while (true) {
            $line = fgets($this->input);
            if ($line !== false) {
                return rtrim($line, "\r\n");
            }
            if (feof($this->input) || !stream_get_meta_data($this->input)['timed_out']) {
                return null;
            }
        }
    }

    private function write(string $line): void
    {
        fwrite($this->output, $line . "\n");
        fflush($this->output);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function encode(array $values): string
    {
        try {
            return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException $error) {
            return '{"ok":false,"phase":"encode","error":"' . addslashes($error->getMessage()) . '"}';
        }
    }

    private static function describe(Throwable $error): string
    {
        $text = sprintf('%s: %s (%s:%d)', $error::class, $error->getMessage(), basename($error->getFile()), $error->getLine());
        $previous = $error->getPrevious();

        return $previous === null ? $text : $text . ' ← ' . self::describe($previous);
    }
}
