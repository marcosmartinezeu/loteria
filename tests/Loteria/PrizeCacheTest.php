<?php

declare(strict_types=1);

namespace App\Tests\Loteria;

use App\Loteria\PrizeCache;
use PHPUnit\Framework\TestCase;

final class PrizeCacheTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/loteria-cache-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    public function testSavesAndLoadsDraw(): void
    {
        $cache = new PrizeCache($this->projectDir);
        $draw = [
            'drawId' => 1331909101,
            'drawDate' => '2026-12-17T21:00:00.000Z',
            'drawType' => 'J',
            'defaultAmount' => 300,
            'provisional' => false,
            'updatedAt' => '2026-12-21T10:00:00+00:00',
            'numbers' => [
                '012714' => ['prize' => 3000000, 'types' => ['G']],
            ],
        ];

        $cache->saveDraw($draw);

        self::assertSame($draw, $cache->loadDraw(1331909101));
        self::assertNull($cache->loadDraw(999));
    }

    public function testCorruptDrawCacheIsIgnored(): void
    {
        $cache = new PrizeCache($this->projectDir);
        $directory = $this->projectDir.'/var/loterias';
        mkdir($directory, 0777, true);
        file_put_contents($directory.'/123.json', '{not json');

        self::assertNull($cache->loadDraw(123));
    }

    public function testStateRespectsTtl(): void
    {
        $cache = new PrizeCache($this->projectDir);
        $state = [
            'inProgress' => false,
            'currentDrawId' => 1,
            'christmasDrawId' => 2,
            'childDrawId' => 3,
        ];

        $cache->saveState($state);

        self::assertSame($state, $cache->loadState(60));
        self::assertNull($cache->loadState(-1));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }

        rmdir($directory);
    }
}
