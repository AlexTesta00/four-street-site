<?php

declare(strict_types=1);

namespace FourStreet\Tests\Support\Concurrency;

use FourStreet\Tests\Support\TemporaryDirectory;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * I processi PHP separati delle gare fra richieste, visti dal processo dei test: SIZE processi (tests/Support/Concurrency/
 * worker.php) che colpiscono insieme lo stesso database, come richieste vere arrivate nello stesso istante.
 *
 * Una gara: ogni processo riceve il suo lavoro, costruisce i servizi, apre la connessione e dice "pronto"; quando lo sono
 * tutti, ricevono "via" uno dopo l'altro (pochi microsecondi), e ognuno risponde con il suo esito. Fra la preparazione e
 * la partenza non c'è nessuna attesa a tempo: la linea di partenza è il "pronto" di tutti. Per mettere in fila due
 * richieste in un ordine preciso un lavoro si ferma in un punto (Operations), e il test decide quando riparte.
 *
 * I processi sono gli stessi per tutta l'esecuzione dei test (shared()): partono alla prima gara, finiscono con il
 * processo dei test, e servono un lavoro alla volta ciascuno, ogni volta con servizi e connessione nuovi. Se una gara
 * si interrompe a metà (un test fallito), alla prossima i processi rimasti a metà si fermano e ripartono.
 */
final class Workers
{
    /** Quanti processi: venti clienti sull'ultimo posto, o il titolare e diciannove clienti. */
    public const int SIZE = 20;

    private static ?self $shared = null;

    private bool $broken = false;

    /**
     * @param list<WorkerProcess> $processes
     */
    private function __construct(
        private array $processes,
        private readonly TemporaryDirectory $logs,
    ) {}

    /** I processi delle gare di questa esecuzione dei test, avviati alla prima richiesta. */
    public static function shared(): self
    {
        if (self::$shared !== null && self::$shared->broken) {
            self::$shared->kill();
            self::$shared = null;
        }
        if (self::$shared === null) {
            $logs = new TemporaryDirectory('4street-gare');
            $processes = [];
            for ($index = 0; $index < self::SIZE; ++$index) {
                $processes[] = WorkerProcess::start($index, __DIR__ . '/worker.php', sprintf('%s/errori-%02d.txt', $logs->path, $index));
            }
            self::$shared = new self($processes, $logs);
            register_shutdown_function(static function (): void {
                self::$shared?->stop();
            });
        }

        return self::$shared;
    }

    /**
     * Una gara: i lavori (al processo con lo stesso indice) partono insieme; gli esiti, nello stesso ordine.
     *
     * @param array<int, Payload> $jobs
     *
     * @return array<int, Payload>
     */
    public function race(array $jobs): array
    {
        $this->prepare($jobs);
        $this->go(array_keys($jobs));

        $results = [];
        foreach (array_keys($jobs) as $index) {
            $results[$index] = $this->result($index);
        }

        return $results;
    }

    /** Un lavoro solo, su un processo: per una richiesta in mezzo a una gara già cominciata (un'altra ferma in un punto). */
    public function run(int $index, Payload $job): Payload
    {
        $this->prepare([$index => $job]);
        $this->go([$index]);

        return $this->result($index);
    }

    /**
     * Manda i lavori e aspetta che ogni processo sia pronto sulla linea di partenza.
     *
     * @param array<int, Payload> $jobs indice del processo => lavoro
     */
    public function prepare(array $jobs): void
    {
        $failures = $this->guard(function () use ($jobs): array {
            foreach ($jobs as $index => $job) {
                $this->process($index)->send($job->toJson());
            }
            $ready = [];
            $failures = [];
            foreach (array_keys($jobs) as $index) {
                $line = $this->process($index)->receive();
                if ($line === 'ready') {
                    $ready[] = $index;
                } elseif (str_starts_with($line, '{')) {
                    // Un lavoro scritto male: il processo l'ha detto e aspetta il prossimo.
                    $failures[] = sprintf('Il processo %d non è pronto: %s', $index, $line);
                } else {
                    throw new RuntimeException(sprintf('Il processo %d non è pronto: %s', $index, $line));
                }
            }
            if ($failures !== []) {
                // Gli altri non partono: "abort" invece del via, e il loro esito (un errore) li riporta in attesa.
                foreach ($ready as $index) {
                    $this->process($index)->send('abort');
                    $this->process($index)->receive();
                }
            }

            return $failures;
        });
        if ($failures !== []) {
            throw new RuntimeException(implode("\n", $failures));
        }
    }

    /**
     * Il via, uno dopo l'altro, ai processi pronti.
     *
     * @param list<int> $indexes
     */
    public function go(array $indexes): void
    {
        $this->guard(function () use ($indexes): void {
            foreach ($indexes as $index) {
                $this->process($index)->send('go');
            }
        });
    }

    /** Aspetta che il processo si fermi nel punto chiesto dal suo lavoro. */
    public function awaitPause(int $index, string $point): void
    {
        $this->guard(function () use ($index, $point): void {
            $line = $this->process($index)->receive();
            if ($line !== 'paused ' . $point) {
                throw new RuntimeException(sprintf('Il processo %d doveva fermarsi in "%s": %s', $index, $point, $line));
            }
        });
    }

    /** Fa ripartire un processo fermo. */
    public function resume(int $index): void
    {
        $this->guard(function () use ($index): void {
            $this->process($index)->send('continue');
        });
    }

    /** L'esito del lavoro di un processo, quando arriva. */
    public function result(int $index, float $timeout = WorkerProcess::TIMEOUT_SECONDS): Payload
    {
        return $this->guard(function () use ($index, $timeout): Payload {
            $line = $this->process($index)->receive($timeout);
            if (!str_starts_with($line, '{')) {
                throw new RuntimeException(sprintf('Il processo %d doveva dare il suo esito: %s', $index, $line));
            }

            return Payload::fromJson($line);
        });
    }

    /**
     * L'esito del lavoro di un processo se arriva entro $timeout secondi, altrimenti null: per vedere che una richiesta
     * aspetta (un blocco del database) senza fermare la gara. Il processo resta com'è, e l'esito arriva più tardi.
     */
    public function tryResult(int $index, float $timeout): ?Payload
    {
        return $this->guard(function () use ($index, $timeout): ?Payload {
            $line = $this->process($index)->poll($timeout);
            if ($line === null) {
                return null;
            }
            if (!str_starts_with($line, '{')) {
                throw new RuntimeException(sprintf('Il processo %d doveva dare il suo esito: %s', $index, $line));
            }

            return Payload::fromJson($line);
        });
    }

    /** Ferma i processi alla fine dei test. */
    public function stop(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }
        $this->processes = [];
        $this->logs->remove();
    }

    private function kill(): void
    {
        foreach ($this->processes as $process) {
            $process->kill();
        }
        $this->processes = [];
        $this->logs->remove();
    }

    private function process(int $index): WorkerProcess
    {
        return $this->processes[$index] ?? throw new InvalidArgumentException(sprintf('Ci sono %d processi: nessuno con indice %d.', count($this->processes), $index));
    }

    /**
     * Un passo della gara: se fallisce, i processi possono essere rimasti a metà, e la prossima gara li riavvia.
     *
     * @template T
     *
     * @param callable(): T $step
     *
     * @return T
     */
    private function guard(callable $step): mixed
    {
        try {
            return $step();
        } catch (Throwable $error) {
            $this->broken = true;

            throw $error;
        }
    }
}
