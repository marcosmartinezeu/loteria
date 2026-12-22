<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ComprobarLoteriaCommand;
use App\Loteria\PrizeCache;
use App\Loteria\PrizeChecker;
use App\Loteria\SelaeClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ComprobarLoteriaCommandTest extends TestCase
{
    private string $projectDir;
    private int $requestCount = 0;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/loteria-command-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    public function testCachesWinningNumbersAndConsultsSourceForMissingNumbers(): void
    {
        $command = $this->createCommand();
        $tester = new CommandTester($command);

        $status = $tester->execute(['numeros' => ['72451', '99999'], '--sorteo' => 'navidad']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('400.000,00 €', $tester->getDisplay());
        self::assertStringContainsString('fuente', $tester->getDisplay());
        self::assertSame(3, $this->requestCount);

        $cacheFile = $this->projectDir.'/var/loterias/1332409102.json';
        self::assertFileExists($cacheFile);
        $cachedDraw = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('072451', $cachedDraw['numbers']);
        self::assertArrayHasKey('000012', $cachedDraw['numbers']);
        self::assertArrayNotHasKey('099999', $cachedDraw['numbers']);

        $this->requestCount = 0;
        $status = $tester->execute(['numeros' => ['72451', '00012'], '--sorteo' => 'navidad']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('cache', $tester->getDisplay());
        self::assertStringContainsString('20,00 €', $tester->getDisplay());
        self::assertSame(0, $this->requestCount);

        $this->requestCount = 0;
        $status = $tester->execute(['numeros' => ['99999'], '--sorteo' => 'navidad']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('fuente', $tester->getDisplay());
        self::assertSame(1, $this->requestCount);

        $this->requestCount = 0;
        $status = $tester->execute(['numeros' => ['72451'], '--sorteo' => 'navidad', '--fresh' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('fuente', $tester->getDisplay());
        self::assertSame(2, $this->requestCount);
    }

    public function testCalculatesProvisionalAssociatedPrizesAndCachesWinners(): void
    {
        $command = $this->createCommand(live: true);
        $tester = new CommandTester($command);

        $status = $tester->execute([
            'numeros' => ['11070', '54578', '61826', '99999'],
            '--sorteo' => 'navidad',
            '--json' => true,
        ]);

        self::assertSame(Command::SUCCESS, $status);
        $payload = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($payload['provisional']);
        self::assertSame('100', (string) $payload['results'][0]['premio']);
        self::assertSame('11070', $payload['results'][0]['numero']);
        self::assertSame(['Centena 1er premio'], $payload['results'][0]['tipos']);
        self::assertSame('100', (string) $payload['results'][1]['premio']);
        self::assertSame(['Terminación 2 cifras 2º premio'], $payload['results'][1]['tipos']);
        self::assertSame('20', (string) $payload['results'][2]['premio']);
        self::assertSame(['Reintegro'], $payload['results'][2]['tipos']);
        self::assertSame('0', (string) $payload['results'][3]['premio']);
        self::assertSame('sin_premio', $payload['results'][3]['estado']);
        self::assertSame(220, $payload['total']);

        $cachedDraw = json_decode((string) file_get_contents($this->projectDir.'/var/loterias/1332409102.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('011070', $cachedDraw['numbers']);
        self::assertArrayHasKey('054578', $cachedDraw['numbers']);
        self::assertArrayHasKey('061826', $cachedDraw['numbers']);
        self::assertArrayNotHasKey('099999', $cachedDraw['numbers']);
        self::assertArrayHasKey('associatedPrizes', $cachedDraw);
        self::assertSame(10000, $cachedDraw['associatedPrizes']['centena1']['prize']);

        $this->requestCount = 0;
        $status = $tester->execute([
            'numeros' => ['11070', '54578', '61826'],
            '--sorteo' => 'navidad',
            '--json' => true,
        ]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(0, $this->requestCount);
        $payload = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('cache', $payload['results'][0]['origen']);
        self::assertSame(220, $payload['total']);
    }

    public function testReportsNotAvailableWithoutTouchingDrawCache(): void
    {
        $command = $this->createCommand(static fn (string $url): MockResponse => MockResponse::fromFile(__DIR__.'/../Fixtures/premio_no_disponible.json'));
        $tester = new CommandTester($command);

        $status = $tester->execute(['numeros' => ['12345'], '--sorteo' => 'navidad']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Aún no hay resultados disponibles', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir.'/var/loterias/1332409102.json');
    }

    public function testReadsNumbersFromJsonFileAndOutputsJson(): void
    {
        $file = $this->projectDir.'/numeros.json';
        mkdir($this->projectDir, 0777, true);
        file_put_contents($file, json_encode(['72451', 12], JSON_THROW_ON_ERROR));

        $command = $this->createCommand();
        $tester = new CommandTester($command);
        $status = $tester->execute(['--file' => $file, '--sorteo' => 'navidad', '--json' => true]);

        self::assertSame(Command::SUCCESS, $status);
        $payload = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1332409102, $payload['drawId']);
        self::assertSame(20, $payload['amount']);
        self::assertCount(2, $payload['results']);
        self::assertSame('72451', $payload['results'][0]['numero']);
        self::assertSame(400000, $payload['results'][0]['premio']);
        self::assertSame('00012', $payload['results'][1]['numero']);
        self::assertSame(20, $payload['results'][1]['premio']);
        self::assertSame(400020, $payload['total']);
    }

    public function testRejectsInvalidInputWithoutHttpRequests(): void
    {
        $command = $this->createCommand();
        $tester = new CommandTester($command);

        $status = $tester->execute(['numeros' => ['abc', '123456']]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Números inválidos', $tester->getDisplay());
        self::assertSame(0, $this->requestCount);
    }

    public function testWarnsAboutDuplicateNumbers(): void
    {
        $command = $this->createCommand();
        $tester = new CommandTester($command);
        $status = $tester->execute(['numeros' => ['72451', '072451'], '--sorteo' => 'navidad', '--json' => true]);

        self::assertSame(Command::SUCCESS, $status);
        $payload = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload['results']);
        self::assertSame(['Números duplicados ignorados: 72451.'], $payload['warnings']);
    }

    private function createCommand(?\Closure $premiosResponse = null, bool $live = false): ComprobarLoteriaCommand
    {
        $this->requestCount = 0;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($premiosResponse, $live): MockResponse {
            ++$this->requestCount;

            if (str_contains($url, '/es/loteria-nacional')) {
                return new MockResponse('<html></html>', [
                    'response_headers' => ['set-cookie' => ['cms=test-token; Path=/']],
                ]);
            }

            if (str_contains($url, 'estadoCelebracionLNAC.json')) {
                return MockResponse::fromFile(__DIR__.'/../Fixtures/'.($live ? 'estado_celebracion_en_curso.json' : 'estado_celebracion.json'));
            }

            if (str_contains($url, 'premioDecimo')) {
                if ($premiosResponse !== null) {
                    return $premiosResponse($url);
                }

                return MockResponse::fromFile(__DIR__.'/../Fixtures/'.($live ? 'premio_navidad_extracciones.json' : 'premio_navidad_provisional.json'));
            }

            self::fail('Unexpected request: '.$url);
        });

        return new ComprobarLoteriaCommand(
            new SelaeClient($httpClient),
            new PrizeCache($this->projectDir),
            new PrizeChecker(),
        );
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
