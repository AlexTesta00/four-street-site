<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use RuntimeException;

/**
 * Un processo delle gare visto dal processo dei test: lo avvia, gli scrive una riga, ne legge una con un tempo massimo.
 * Ingresso e uscita sono socket (anche su Windows, dove stream_select() non funziona sulle pipe): così ogni attesa
 * ha un limite, e un processo bloccato fa fallire il test con il suo errore invece di fermarlo per sempre.
 * Il messaggio di un fallimento dice quale processo, se è ancora vivo, uscito (con quale codice) o fermato da un
 * segnale (quale: un SIGKILL senza errori è quasi sempre la memoria finita), e quello che ha scritto sugli errori,
 * che finisce in un file.
 */
final class WorkerProcess
{
    /** Quanto si aspetta al più una riga: una gara dura millisecondi, un blocco del database al più qualche secondo. */
    public const float TIMEOUT_SECONDS = 60.0;

    /** Quanto si aspetta, dopo un fallimento, che un processo che ha chiuso il socket finisca di uscire. */
    private const float EXIT_SECONDS = 2.0;

    /** I segnali che fermano più spesso un processo, per nome. */
    private const array SIGNALS = [1 => 'SIGHUP', 2 => 'SIGINT', 6 => 'SIGABRT', 7 => 'SIGBUS', 9 => 'SIGKILL', 11 => 'SIGSEGV', 13 => 'SIGPIPE', 15 => 'SIGTERM'];

    private string $buffer = '';

    /**
     * @param resource $process
     * @param resource $input
     * @param resource $output
     */
    private function __construct(
        private readonly int $index,
        private $process,
        private $input,
        private $output,
        private readonly string $errors,
    ) {}

    /**
     * @param array<string, string> $settings impostazioni di PHP in più per il processo (-d nome=valore)
     */
    public static function start(int $index, string $script, string $errors, array $settings = []): self
    {
        // Lo stesso fuso predefinito del processo dei test (phpunit.xml: Pacific/Kiritimati), e ogni errore visibile.
        $command = [PHP_BINARY, '-d', 'date.timezone=' . date_default_timezone_get(), '-d', 'error_reporting=-1', '-d', 'display_errors=stderr'];
        foreach ($settings as $name => $value) {
            array_push($command, '-d', $name . '=' . $value);
        }
        $command[] = $script;
        $pipes = [];
        $process = proc_open($command, [0 => ['socket'], 1 => ['socket'], 2 => ['file', $errors, 'w']], $pipes);
        if (!is_resource($process) || !isset($pipes[0], $pipes[1])) {
            throw new RuntimeException(sprintf('Il processo delle gare %d non parte: %s.', $index, error_get_last()['message'] ?? 'motivo sconosciuto'));
        }

        return new self($index, $process, $pipes[0], $pipes[1], $errors);
    }

    public function send(string $line): void
    {
        if (fwrite($this->input, $line . "\n") === false) {
            throw new RuntimeException($this->failure('non riceve più'));
        }
        fflush($this->input);
    }

    /** La prossima riga del processo, senza il fine riga; un errore se non arriva entro $timeout secondi. */
    public function receive(float $timeout = self::TIMEOUT_SECONDS): string
    {
        return $this->poll($timeout) ?? throw new RuntimeException($this->failure(sprintf('non risponde da %.0f secondi', $timeout)));
    }

    /** La prossima riga del processo, oppure null se non arriva entro $timeout secondi (il processo resta com'è). */
    public function poll(float $timeout): ?string
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $end = strpos($this->buffer, "\n");
            if ($end !== false) {
                $line = substr($this->buffer, 0, $end);
                $this->buffer = substr($this->buffer, $end + 1);

                return rtrim($line, "\r");
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $read = [$this->output];
            $write = null;
            $except = null;
            $ready = stream_select($read, $write, $except, (int) $left, (int) (($left - floor($left)) * 1_000_000));
            if ($ready === false) {
                throw new RuntimeException('Attesa del processo delle gare interrotta.');
            }
            if ($ready === 0) {
                continue;
            }
            $chunk = fread($this->output, 65536);
            if ($chunk === false || ($chunk === '' && feof($this->output))) {
                throw new RuntimeException($this->failure('ha chiuso l\'uscita'));
            }
            $this->buffer .= $chunk;
        }
    }

    /** Chiede al processo di finire, e aspetta che finisca. */
    public function stop(): void
    {
        @fwrite($this->input, "quit\n");
        @fclose($this->input);
        @fclose($this->output);
        proc_close($this->process);
    }

    /** Ferma il processo senza aspettarlo: è rimasto a metà di un lavoro. */
    public function kill(): void
    {
        proc_terminate($this->process);
        @fclose($this->input);
        @fclose($this->output);
        proc_close($this->process);
    }

    /** "Il processo delle gare 7 non riceve più (pid 123, fermato dal segnale 9, SIGKILL). Errori: (nessuno)". */
    private function failure(string $what): string
    {
        return sprintf('Il processo delle gare %d %s (%s). Errori: %s', $this->index, $what, $this->state(), $this->errorOutput());
    }

    /**
     * Vivo, uscito con un codice o fermato da un segnale. Un processo che ha appena chiuso i socket può non essere
     * ancora uscito del tutto: si guarda di nuovo per qualche istante, finché non lo è.
     */
    private function state(): string
    {
        $deadline = microtime(true) + self::EXIT_SECONDS;
        $status = proc_get_status($this->process);
        while ($status['running'] && microtime(true) < $deadline) {
            usleep(10_000);
            $status = proc_get_status($this->process);
        }

        return match (true) {
            $status['running'] => sprintf('pid %d, ancora vivo', $status['pid']),
            $status['signaled'] => sprintf('pid %d, fermato dal segnale %d, %s', $status['pid'], $status['termsig'], self::SIGNALS[$status['termsig']] ?? 'senza nome qui'),
            default => sprintf('pid %d, uscito con il codice %d', $status['pid'], $status['exitcode']),
        };
    }

    private function errorOutput(): string
    {
        $errors = is_file($this->errors) ? file_get_contents($this->errors) : false;

        return $errors === false || trim($errors) === '' ? '(nessuno)' : trim($errors);
    }
}
