<?php

declare(strict_types=1);

namespace App\Tests\Loteria;

use App\Loteria\PrizeChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrizeCheckerTest extends TestCase
{
    private PrizeChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new PrizeChecker();
    }

    #[DataProvider('normalizeProvider')]
    public function testNormalizeNumber(string $input, string $expected): void
    {
        self::assertSame($expected, $this->checker->normalizeNumber($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalizeProvider(): iterable
    {
        yield 'five digits' => ['12714', '012714'];
        yield 'short number is padded' => ['12', '000012'];
        yield 'zero' => ['0', '000000'];
        yield 'leading zeros are accepted' => ['00012', '000012'];
        yield 'six digits with leading zero' => ['012714', '012714'];
        yield 'spaces are trimmed' => [' 72451 ', '072451'];
    }

    #[DataProvider('invalidProvider')]
    public function testRejectsInvalidNumber(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->checker->normalizeNumber($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'too long' => ['123456'];
        yield 'empty' => [''];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['12.5'];
    }

    public function testDisplayNumberUsesFiveDigits(): void
    {
        self::assertSame('00012', $this->checker->displayNumber('000012'));
        self::assertSame('12714', $this->checker->displayNumber('012714'));
    }

    public function testPrizeScalesToTwentyEuros(): void
    {
        $entry = ['prize' => 3000000, 'types' => ['G']];

        self::assertSame(200000.0, $this->checker->prizeInEuros($entry, 300, 20.0));
    }

    public function testNavidadPrizeWithDefaultTwentyEuros(): void
    {
        $entry = ['prize' => 40000000, 'types' => ['G']];

        self::assertSame(400000.0, $this->checker->prizeInEuros($entry, 2000, 20.0));
    }

    public function testZeroPrize(): void
    {
        self::assertSame(0.0, $this->checker->prizeInEuros(['prize' => 0, 'types' => []], 300, 20.0));
    }

    public function testCalculatesProvisionalExactAndAssociatedPrizes(): void
    {
        $entries = [
            '011076' => ['prize' => 40000000, 'types' => ['G']],
            '041078' => ['prize' => 12500000, 'types' => ['Z']],
            '038726' => ['prize' => 10000, 'types' => ['P5']],
        ];
        $associated = [
            'aproximacion1' => ['prize' => 200000],
            'centena1' => ['prize' => 10000],
            'centena2' => ['prize' => 10000],
            'terminacion2_2cifras' => ['prize' => 10000],
            'reintegro_gordo' => ['prize' => 2000],
        ];

        $centena = $this->checker->calculateProvisional($entries, $associated, '011070');
        self::assertSame(10000, $centena['prize']);
        self::assertSame(['Centena 1er premio'], $centena['types']);

        $terminacion = $this->checker->calculateProvisional($entries, $associated, '054578');
        self::assertSame(10000, $terminacion['prize']);
        self::assertSame(['Terminación 2 cifras 2º premio'], $terminacion['types']);

        $reintegro = $this->checker->calculateProvisional($entries, $associated, '061826');
        self::assertSame(2000, $reintegro['prize']);
        self::assertSame(['Reintegro'], $reintegro['types']);

        $pedrea = $this->checker->calculateProvisional($entries, $associated, '038726');
        self::assertSame(12000, $pedrea['prize']);
        self::assertSame(['Pedrea', 'Reintegro'], $pedrea['types']);

        $primero = $this->checker->calculateProvisional($entries, $associated, '011076');
        self::assertSame(40000000, $primero['prize']);
        self::assertSame(['1er premio'], $primero['types']);

        $combinado = $this->checker->calculateProvisional($entries, $associated, '011077');
        self::assertSame(210000, $combinado['prize']);
        self::assertSame(['Aproximación 1er premio', 'Centena 1er premio'], $combinado['types']);

        $sinPremio = $this->checker->calculateProvisional($entries, $associated, '099999');
        self::assertSame(0, $sinPremio['prize']);
        self::assertSame([], $sinPremio['types']);
    }
}
