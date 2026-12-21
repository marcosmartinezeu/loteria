<?php

declare(strict_types=1);

namespace App\Loteria;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PrizeCache
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadDraw(int $drawId): ?array
    {
        $data = $this->readJson((string) $drawId);
        if ($data === null || !isset($data['numbers']) || !is_array($data['numbers'])) {
            return null;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $draw
     */
    public function saveDraw(array $draw): void
    {
        $this->writeJson((string) $draw['drawId'], $draw);
    }

    /**
     * @return array{inProgress: bool, currentDrawId: int, christmasDrawId: int, childDrawId: int}|null
     */
    public function loadState(int $maxAgeSeconds): ?array
    {
        $data = $this->readJson('state');
        if ($data === null || !isset($data['fetchedAt'], $data['state']) || !is_int($data['fetchedAt']) || !is_array($data['state'])) {
            return null;
        }

        if (time() - $data['fetchedAt'] > $maxAgeSeconds) {
            return null;
        }

        $state = $data['state'];

        return [
            'inProgress' => (bool) ($state['inProgress'] ?? false),
            'currentDrawId' => (int) ($state['currentDrawId'] ?? 0),
            'christmasDrawId' => (int) ($state['christmasDrawId'] ?? 0),
            'childDrawId' => (int) ($state['childDrawId'] ?? 0),
        ];
    }

    /**
     * @param array{inProgress: bool, currentDrawId: int, christmasDrawId: int, childDrawId: int} $state
     */
    public function saveState(array $state): void
    {
        $this->writeJson('state', [
            'fetchedAt' => time(),
            'state' => $state,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJson(string $name): ?array
    {
        $path = $this->path($name);
        if (!is_file($path)) {
            return null;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJson(string $name, array $data): void
    {
        $directory = $this->directory();
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create cache directory "%s".', $directory));
        }

        $path = $this->path($name);
        $temporaryPath = tempnam($directory, 'loteria-');
        if ($temporaryPath === false) {
            throw new \RuntimeException(sprintf('Cannot create a temporary file in "%s".', $directory));
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        if (file_put_contents($temporaryPath, $json, LOCK_EX) === false || !rename($temporaryPath, $path)) {
            @unlink($temporaryPath);
            throw new \RuntimeException(sprintf('Cannot write cache file "%s".', $path));
        }
    }

    private function path(string $name): string
    {
        return $this->directory().'/'.$name.'.json';
    }

    private function directory(): string
    {
        return $this->projectDir.'/var/loterias';
    }
}
