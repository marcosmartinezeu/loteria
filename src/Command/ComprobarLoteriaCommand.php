<?php

declare(strict_types=1);

namespace App\Command;

use App\Loteria\DrawResult;
use App\Loteria\DrawState;
use App\Loteria\PrizeCache;
use App\Loteria\PrizeChecker;
use App\Loteria\SelaeClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'loteria:comprobar',
    description: 'Comprueba números de la Lotería Nacional contra los resultados de SELAE',
)]
final class ComprobarLoteriaCommand extends Command
{
    private const STATE_TTL_NAVIDAD = 86400;
    private const STATE_TTL_CURRENT = 60;

    public function __construct(
        private readonly SelaeClient $client,
        private readonly PrizeCache $cache,
        private readonly PrizeChecker $checker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('numeros', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Números a comprobar (hasta 5 cifras). Se pueden separar por espacios o comas.')
            ->addOption('sorteo', null, InputOption::VALUE_REQUIRED, 'Sorteo a consultar: navidad, nino o actual', 'navidad')
            ->addOption('idsorteo', null, InputOption::VALUE_REQUIRED, 'Id del sorteo de Lotería Nacional (tiene prioridad sobre --sorteo)')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Fichero con números: uno por línea, separados por comas o un array JSON')
            ->addOption('importe', null, InputOption::VALUE_REQUIRED, 'Importe jugado en euros', '20')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Muestra la salida en JSON')
            ->addOption('fresh', null, InputOption::VALUE_NONE, 'Ignora la caché local y consulta la fuente')
            ->setHelp(<<<'HELP'
Ejemplos:
  bin/console loteria:comprobar 12345 00012
  bin/console loteria:comprobar 12345,00012 --json
  bin/console loteria:comprobar 12345 --sorteo=actual --fresh
  bin/console loteria:comprobar 12345 --idsorteo=1331909101
  bin/console loteria:comprobar --file=numeros.txt --sorteo=navidad
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $jsonMode = (bool) $input->getOption('json');
        $fresh = (bool) $input->getOption('fresh');

        try {
            $rawTokens = $this->collectTokens($input);
            $amount = $this->parseAmount((string) $input->getOption('importe'));
            [$sorteo, $idSorteo] = $this->parseDrawSelector($input);
        } catch (\InvalidArgumentException $exception) {
            return $this->fail($io, $output, $jsonMode, $exception->getMessage());
        }

        if ($rawTokens === []) {
            return $this->fail($io, $output, $jsonMode, 'Debes indicar al menos un número (como argumento o con --file).');
        }

        $numbers = [];
        $seen = [];
        $invalid = [];
        $duplicates = [];

        foreach ($rawTokens as $token) {
            try {
                $normalized = $this->checker->normalizeNumber($token);
            } catch (\InvalidArgumentException) {
                $invalid[] = $token;
                continue;
            }

            if (isset($seen[$normalized])) {
                $duplicates[] = $this->checker->displayNumber($normalized);
                continue;
            }

            $seen[$normalized] = true;
            $numbers[] = $normalized;
        }

        if ($invalid !== []) {
            return $this->fail($io, $output, $jsonMode, sprintf('Números inválidos: %s. Usa entre 1 y 5 cifras.', implode(', ', $invalid)));
        }

        $warnings = [];
        if ($duplicates !== []) {
            $warnings[] = sprintf('Números duplicados ignorados: %s.', implode(', ', array_unique($duplicates)));
        }

        try {
            $state = null;
            $sorteoLabel = null;

            if ($idSorteo !== null) {
                $drawId = $idSorteo;
            } else {
                $state = $this->resolveState($fresh, $sorteo === 'actual' ? self::STATE_TTL_CURRENT : self::STATE_TTL_NAVIDAD);
                $drawId = match ($sorteo) {
                    'navidad' => $state->christmasDrawId,
                    'nino' => $state->childDrawId,
                    'actual' => $state->currentDrawId,
                };
                $sorteoLabel = match ($sorteo) {
                    'navidad' => 'Navidad',
                    'nino' => 'El Niño',
                    'actual' => 'Sorteo actual',
                };

                if ($drawId <= 0) {
                    throw new \RuntimeException(sprintf('No se ha podido resolver el id del sorteo para --sorteo=%s.', $sorteo));
                }
            }

            $cachedDraw = $fresh ? null : $this->cache->loadDraw($drawId);
            if (
                $cachedDraw !== null
                && ($cachedDraw['provisional'] ?? false)
                && !array_key_exists('associatedPrizes', $cachedDraw)
            ) {
                $cachedDraw = null;
            }

            $results = [];
            $missing = [];

            foreach ($numbers as $number) {
                if ($cachedDraw !== null && isset($cachedDraw['numbers'][$number]) && is_array($cachedDraw['numbers'][$number])) {
                    $entry = $cachedDraw['numbers'][$number];
                    $results[$number] = [
                        'numero' => $this->checker->displayNumber($number),
                        'premio' => $this->checker->prizeInEuros($entry, (int) ($cachedDraw['defaultAmount'] ?? 0), $amount),
                        'tipos' => array_values($entry['types'] ?? []),
                        'origen' => 'cache',
                        'estado' => 'premiado',
                    ];
                } else {
                    $missing[] = $number;
                }
            }

            $noDisponible = false;

            if ($missing !== []) {
                $fetchState = $this->resolveState($fresh && $state === null, self::STATE_TTL_CURRENT);
                $fetched = $this->client->fetchDraw($drawId, $fetchState);

                if ($fetched === null) {
                    $noDisponible = true;
                    foreach ($missing as $number) {
                        $results[$number] = [
                            'numero' => $this->checker->displayNumber($number),
                            'premio' => 0.0,
                            'tipos' => [],
                            'origen' => 'fuente',
                            'estado' => 'no_disponible',
                        ];
                    }
                } else {
                    $resolved = [];
                    foreach ($missing as $number) {
                        $entry = $this->resolveEntry($fetched, $number);
                        if ($entry !== null) {
                            $resolved[$number] = $entry;
                        }
                    }

                    $existingNumbers = is_array($cachedDraw['numbers'] ?? null) ? $cachedDraw['numbers'] : [];
                    $updatedDraw = [
                        'drawId' => $fetched->drawId,
                        'drawDate' => $fetched->drawDate,
                        'drawType' => $fetched->drawType,
                        'defaultAmount' => $fetched->defaultAmount,
                        'provisional' => $fetched->provisional,
                        'associatedPrizes' => $fetched->associatedPrizes,
                        'updatedAt' => (new \DateTimeImmutable())->format(DATE_ATOM),
                        'numbers' => array_replace($existingNumbers, $fetched->numbers, $resolved),
                    ];
                    $this->cache->saveDraw($updatedDraw);
                    $cachedDraw = $updatedDraw;

                    foreach ($missing as $number) {
                        if (isset($resolved[$number])) {
                            $entry = $resolved[$number];
                            $results[$number] = [
                                'numero' => $this->checker->displayNumber($number),
                                'premio' => $this->checker->prizeInEuros($entry, $fetched->defaultAmount, $amount),
                                'tipos' => $entry['types'],
                                'origen' => 'fuente',
                                'estado' => 'premiado',
                            ];
                        } else {
                            $results[$number] = [
                                'numero' => $this->checker->displayNumber($number),
                                'premio' => 0.0,
                                'tipos' => [],
                                'origen' => 'fuente',
                                'estado' => 'sin_premio',
                            ];
                        }
                    }
                }
            }

            $orderedResults = [];
            foreach ($numbers as $number) {
                $orderedResults[] = $results[$number];
            }

            $this->render($io, $output, $jsonMode, $sorteoLabel, $drawId, $cachedDraw, $amount, $orderedResults, $warnings, $noDisponible);

            return $noDisponible ? Command::FAILURE : Command::SUCCESS;
        } catch (\Throwable $exception) {
            return $this->fail($io, $output, $jsonMode, $exception->getMessage());
        }
    }

    /**
     * @return array{prize: int, types: list<string>}|null
     */
    private function resolveEntry(DrawResult $draw, string $number): ?array
    {
        if (!$draw->provisional) {
            return $draw->numbers[$number] ?? null;
        }

        $entry = $this->checker->calculateProvisional($draw->numbers, $draw->associatedPrizes, $number);

        return $entry['prize'] > 0 ? $entry : null;
    }

    /**
     * @return list<string>
     */
    private function collectTokens(InputInterface $input): array
    {
        $tokens = [];
        foreach ((array) $input->getArgument('numeros') as $value) {
            $tokens = array_merge($tokens, $this->splitTokens((string) $value));
        }

        $file = $input->getOption('file');
        if ($file === null) {
            return $tokens;
        }

        $path = (string) $file;
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException(sprintf('No se puede leer el fichero "%s".', $path));
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new \InvalidArgumentException(sprintf('No se puede leer el fichero "%s".', $path));
        }

        $trimmed = trim($content);
        if ($trimmed === '') {
            return $tokens;
        }

        if (str_starts_with($trimmed, '[')) {
            try {
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new \InvalidArgumentException(sprintf('El fichero "%s" no contiene un JSON válido.', $path));
            }

            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \InvalidArgumentException(sprintf('El fichero "%s" debe contener un array JSON de números.', $path));
            }

            foreach ($decoded as $item) {
                if (!is_string($item) && !is_int($item)) {
                    throw new \InvalidArgumentException(sprintf('El fichero "%s" contiene un elemento que no es un número.', $path));
                }

                $tokens = array_merge($tokens, $this->splitTokens((string) $item));
            }

            return $tokens;
        }

        return array_merge($tokens, $this->splitTokens($trimmed));
    }

    /**
     * @return list<string>
     */
    private function splitTokens(string $value): array
    {
        $parts = preg_split('/[\s,;]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : array_values($parts);
    }

    private function parseAmount(string $rawAmount): float
    {
        $value = str_replace(',', '.', trim($rawAmount));
        if (!is_numeric($value) || (float) $value <= 0) {
            throw new \InvalidArgumentException('El importe debe ser un número positivo en euros.');
        }

        return (float) $value;
    }

    /**
     * @return array{0: string|null, 1: int|null}
     */
    private function parseDrawSelector(InputInterface $input): array
    {
        $idSorteo = $input->getOption('idsorteo');
        if ($idSorteo !== null) {
            $idSorteo = trim((string) $idSorteo);
            if (!preg_match('/^\d+$/', $idSorteo) || (int) $idSorteo <= 0) {
                throw new \InvalidArgumentException('El valor de --idsorteo debe ser un número entero positivo.');
            }

            return [null, (int) $idSorteo];
        }

        $sorteo = strtolower(trim((string) $input->getOption('sorteo')));
        if (!in_array($sorteo, ['navidad', 'nino', 'actual'], true)) {
            throw new \InvalidArgumentException('El valor de --sorteo debe ser navidad, nino o actual.');
        }

        return [$sorteo, null];
    }

    private function resolveState(bool $fresh, int $ttl): DrawState
    {
        if (!$fresh) {
            $cached = $this->cache->loadState($ttl);
            if ($cached !== null) {
                return new DrawState(
                    $cached['inProgress'],
                    $cached['currentDrawId'],
                    $cached['christmasDrawId'],
                    $cached['childDrawId'],
                );
            }
        }

        $state = $this->client->getDrawState();
        $this->cache->saveState([
            'inProgress' => $state->inProgress,
            'currentDrawId' => $state->currentDrawId,
            'christmasDrawId' => $state->christmasDrawId,
            'childDrawId' => $state->childDrawId,
        ]);

        return $state;
    }

    /**
     * @param array<string, mixed>|null $draw
     * @param list<array{numero: string, premio: float, tipos: list<string>, origen: string, estado: string}> $results
     * @param list<string> $warnings
     */
    private function render(
        SymfonyStyle $io,
        OutputInterface $output,
        bool $jsonMode,
        ?string $sorteoLabel,
        int $drawId,
        ?array $draw,
        float $amount,
        array $results,
        array $warnings,
        bool $noDisponible,
    ): void {
        $provisional = (bool) ($draw['provisional'] ?? false);
        $drawDate = isset($draw['drawDate']) && is_string($draw['drawDate']) ? $draw['drawDate'] : null;
        $total = array_sum(array_column($results, 'premio'));

        if ($jsonMode) {
            $payload = [
                'drawId' => $drawId,
                'date' => $drawDate,
                'provisional' => $provisional,
                'amount' => $amount,
                'results' => $results,
                'total' => round($total, 2),
                'warnings' => $warnings,
            ];

            if ($noDisponible) {
                $payload['error'] = 'Aún no hay resultados disponibles para este sorteo.';
            }

            $output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return;
        }

        foreach ($warnings as $warning) {
            $io->warning($warning);
        }

        $header = sprintf('Sorteo: %s (%d)', $sorteoLabel ?? 'Lotería Nacional', $drawId);
        if ($drawDate !== null) {
            try {
                $header .= ' · Fecha: '.(new \DateTimeImmutable($drawDate))->format('d/m/Y');
            } catch (\Exception) {
                // Keep the draw id as the only identifier when the date is malformed.
            }
        }
        $status = $noDisponible ? 'no disponible' : ($provisional ? 'provisional' : 'oficial');
        $header .= sprintf(' · Importe: %s · Estado: %s', $this->formatEuro($amount), $status);
        $io->title($header);

        if ($provisional) {
            $io->warning('Los resultados son provisionales y pueden cambiar hasta que se publique la lista oficial.');
        }

        $rows = [];
        foreach ($results as $result) {
            $rows[] = [
                $result['numero'],
                $result['estado'] === 'no_disponible' ? '—' : $this->formatEuro($result['premio']),
                $result['tipos'] === [] ? '—' : implode(' / ', $result['tipos']),
                $result['estado'] === 'no_disponible' ? '—' : $result['origen'],
            ];
        }

        $io->table(['Número', 'Premio', 'Tipo', 'Origen'], $rows);

        if ($noDisponible) {
            $io->error('Aún no hay resultados disponibles para este sorteo. Prueba más tarde o usa --fresh.');
        } else {
            $io->writeln(sprintf('<info>Total: %s</info>', $this->formatEuro($total)));
        }
    }

    private function formatEuro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }

    private function fail(SymfonyStyle $io, OutputInterface $output, bool $jsonMode, string $message): int
    {
        if ($jsonMode) {
            $output->writeln(json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $io->error($message);
        }

        return Command::FAILURE;
    }
}
