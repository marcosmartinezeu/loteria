<?php

declare(strict_types=1);

namespace App\Tests\Loteria;

use App\Loteria\DrawState;
use App\Loteria\SelaeClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SelaeClientTest extends TestCase
{
    public function testParsesDrawStateAndSendsSessionCookies(): void
    {
        $requests = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['url' => $url, 'options' => $options];

            if (str_contains($url, '/es/loteria-nacional')) {
                return new MockResponse('<html></html>', [
                    'response_headers' => [
                        'set-cookie' => ['cms=token123; Path=/; HttpOnly', 'usr-lang=es; Path=/'],
                    ],
                ]);
            }

            if (str_contains($url, 'estadoCelebracionLNAC.json')) {
                return MockResponse::fromFile(__DIR__.'/../Fixtures/estado_celebracion.json');
            }

            self::fail('Unexpected request: '.$url);
        });

        $client = new SelaeClient($httpClient);
        $state = $client->getDrawState();

        self::assertFalse($state->inProgress);
        self::assertSame(1331909101, $state->currentDrawId);
        self::assertSame(1332409102, $state->christmasDrawId);
        self::assertSame(1333909001, $state->childDrawId);
        self::assertCount(2, $requests);

        $stateHeaders = implode("\n", $requests[1]['options']['headers']);
        self::assertStringContainsString('Cookie: cms=token123; usr-lang=es', $stateHeaders);
        self::assertStringContainsString('User-Agent: Mozilla/5.0', $stateHeaders);
    }

    public function testFetchesFinishedDrawAndAggregatesDuplicateNumbers(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            if (str_contains($url, '/es/loteria-nacional')) {
                return new MockResponse('<html></html>');
            }

            if (str_contains($url, 'premioDecimoWeb?idsorteo=1331909101')) {
                return MockResponse::fromFile(__DIR__.'/../Fixtures/premio_jueves.json');
            }

            self::fail('Unexpected request: '.$url);
        });

        $client = new SelaeClient($httpClient);
        $result = $client->fetchDraw(1331909101, new DrawState(false, 1, 2, 3));

        self::assertNotNull($result);
        self::assertFalse($result->provisional);
        self::assertSame(1331909101, $result->drawId);
        self::assertSame(300, $result->defaultAmount);
        self::assertSame(['prize' => 3000000, 'types' => ['G']], $result->numbers['012714']);
        self::assertSame(['prize' => 300, 'types' => ['R']], $result->numbers['000012']);
        self::assertSame(['prize' => 900, 'types' => ['P', 'P C']], $result->numbers['005444']);
    }

    public function testUsesProvisionalEndpointWhileDrawIsInProgress(): void
    {
        $requestedUrls = [];
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$requestedUrls): MockResponse {
            $requestedUrls[] = $url;

            if (str_contains($url, '/es/loteria-nacional')) {
                return new MockResponse('<html></html>');
            }

            if (str_contains($url, 'premioDecimoProvisionalWeb')) {
                return MockResponse::fromFile(__DIR__.'/../Fixtures/premio_navidad_provisional.json');
            }

            self::fail('Unexpected request: '.$url);
        });

        $client = new SelaeClient($httpClient);
        $result = $client->fetchDraw(1332409102, new DrawState(true, 1332409102, 1332409102, 1333909001));

        self::assertNotNull($result);
        self::assertTrue($result->provisional);
        self::assertSame(2000, $result->defaultAmount);
        self::assertArrayHasKey('072451', $result->numbers);
        self::assertCount(1, array_filter($requestedUrls, static fn (string $url): bool => str_contains($url, 'premioDecimoProvisionalWeb')));
    }

    public function testReadsAssociatedPrizesFromProvisionalPayload(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            if (str_contains($url, '/es/loteria-nacional')) {
                return new MockResponse('<html></html>');
            }

            if (str_contains($url, 'premioDecimoProvisionalWeb')) {
                return MockResponse::fromFile(__DIR__.'/../Fixtures/premio_navidad_extracciones.json');
            }

            self::fail('Unexpected request: '.$url);
        });

        $client = new SelaeClient($httpClient);
        $result = $client->fetchDraw(1332409102, new DrawState(true, 1332409102, 1332409102, 1333909001));

        self::assertNotNull($result);
        self::assertSame(10000, $result->associatedPrizes['centena1']['prize']);
        self::assertSame(2000, $result->associatedPrizes['reintegro_gordo']['prize']);
        self::assertSame(['prize' => 12500000, 'types' => ['Z']], $result->numbers['041078']);
    }

    public function testReturnsNullWhenDrawHasNoExtractionsYet(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            if (str_contains($url, '/es/loteria-nacional')) {
                return new MockResponse('<html></html>');
            }

            if (str_contains($url, 'premioDecimoProvisionalWeb')) {
                return MockResponse::fromFile(__DIR__.'/../Fixtures/premio_sin_extracciones.json');
            }

            self::fail('Unexpected request: '.$url);
        });

        $client = new SelaeClient($httpClient);

        self::assertNull($client->fetchDraw(1332409102, new DrawState(true, 1332409102, 1332409102, 1333909001)));
    }

    public function testReturnsNullWhenResultsAreNotAvailable(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            if (str_contains($url, '/es/loteria-nacional')) {
                return new MockResponse('<html></html>');
            }

            if (str_contains($url, 'premioDecimoWeb?idsorteo=1332409102')) {
                return MockResponse::fromFile(__DIR__.'/../Fixtures/premio_no_disponible.json');
            }

            self::fail('Unexpected request: '.$url);
        });

        $client = new SelaeClient($httpClient);

        self::assertNull($client->fetchDraw(1332409102, new DrawState(false, 1, 2, 3)));
    }
}
