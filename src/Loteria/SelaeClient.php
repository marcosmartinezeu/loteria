<?php

declare(strict_types=1);

namespace App\Loteria;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class SelaeClient
{
    private const ORIGIN = 'https://www.loteriasyapuestas.es';
    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const ACCEPT_LANGUAGE = 'es-ES,es;q=0.9,en;q=0.8';

    private ?string $cookieHeader = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function getDrawState(): DrawState
    {
        $data = $this->requestJson(self::ORIGIN.'/f/loterias/estaticos/json/estadoCelebracionLNAC.json?cantCatchMe='.rawurlencode((string) microtime(true)));
        $draw = $data['sorteoEnCelebracionLNAC'] ?? [];

        return new DrawState(
            inProgress: (bool) ($data['estadoCelebracionLNAC'] ?? false),
            currentDrawId: (int) ($draw['drawId'] ?? 0),
            christmasDrawId: (int) ($draw['drawIdNavidad'] ?? 0),
            childDrawId: (int) ($draw['drawIdNinyo'] ?? 0),
        );
    }

    public function fetchDraw(int $drawId, ?DrawState $state = null): ?DrawResult
    {
        $state ??= $this->getDrawState();
        $provisional = $state->inProgress && $state->currentDrawId === $drawId;

        $url = $provisional
            ? self::ORIGIN.'/servicios/premioDecimoProvisionalWeb'
            : self::ORIGIN.'/servicios/premioDecimoWeb?idsorteo='.$drawId;

        $data = $this->requestJson($url);

        if (is_string($data)) {
            $code = trim($data);
            if (in_array($code, ['E019', 'E020'], true)) {
                return null;
            }

            throw new \RuntimeException(sprintf('SELAE returned an unexpected response code: %s', $code));
        }

        $numbers = [];
        foreach ($data['compruebe'] ?? [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $number = (string) ($entry['decimo'] ?? '');
            $prize = (int) ($entry['prize'] ?? 0);
            if ($number === '' || $prize <= 0) {
                continue;
            }

            $number = str_pad($number, 6, '0', STR_PAD_LEFT);
            $type = trim((string) ($entry['prizeType'] ?? ''));

            $numbers[$number] ??= ['prize' => 0, 'types' => []];
            $numbers[$number]['prize'] += $prize;
            if ($type !== '' && !in_array($type, $numbers[$number]['types'], true)) {
                $numbers[$number]['types'][] = $type;
            }
        }

        $associatedPrizes = [];
        foreach ($data['listadoPremiosAsociados'] ?? [] as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            $prize = (int) ($value['prize'] ?? 0);
            if ($prize > 0) {
                $associatedPrizes[(string) $key] = ['prize' => $prize];
            }
        }

        return new DrawResult(
            drawId: (int) ($data['drawIdSorteo'] ?? $drawId),
            drawDate: isset($data['fechaSorteo']) ? (string) $data['fechaSorteo'] : null,
            drawType: (string) ($data['tipoSorteo'] ?? ''),
            defaultAmount: (int) ($data['importePorDefecto'] ?? 0),
            provisional: $provisional,
            numbers: $numbers,
            associatedPrizes: $associatedPrizes,
        );
    }

    /**
     * @return array<mixed>|string
     */
    private function requestJson(string $url): array|string
    {
        $this->ensureSession();

        $headers = [
            'User-Agent' => self::USER_AGENT,
            'Accept' => 'application/json, text/javascript, */*; q=0.01',
            'Accept-Language' => self::ACCEPT_LANGUAGE,
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Site' => 'same-origin',
            'Referer' => self::ORIGIN.'/es/loteria-nacional',
            'X-Requested-With' => 'XMLHttpRequest',
        ];

        if ($this->cookieHeader !== null && $this->cookieHeader !== '') {
            $headers['Cookie'] = $this->cookieHeader;
        }

        $response = $this->httpClient->request('GET', $url, [
            'headers' => $headers,
            'timeout' => 20,
        ]);

        $status = $response->getStatusCode();
        $content = $response->getContent(false);

        if ($status >= 400) {
            throw new \RuntimeException(sprintf('SELAE request failed with HTTP %d for %s', $status, $url));
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException(sprintf('SELAE returned invalid JSON for %s', $url), 0, $exception);
        }

        if (!is_array($decoded) && !is_string($decoded)) {
            throw new \RuntimeException(sprintf('SELAE returned an unexpected payload for %s', $url));
        }

        return $decoded;
    }

    private function ensureSession(): void
    {
        if ($this->cookieHeader !== null) {
            return;
        }

        $response = $this->httpClient->request('GET', self::ORIGIN.'/es/loteria-nacional', [
            'headers' => [
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'Accept-Language' => self::ACCEPT_LANGUAGE,
                'Sec-Fetch-Dest' => 'document',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Site' => 'none',
                'Sec-Fetch-User' => '?1',
                'Upgrade-Insecure-Requests' => '1',
            ],
            'timeout' => 20,
        ]);

        $status = $response->getStatusCode();
        $response->getContent(false);

        if ($status >= 400) {
            throw new \RuntimeException(sprintf('SELAE session request failed with HTTP %d', $status));
        }

        $cookies = [];
        foreach ($response->getHeaders(false) as $name => $values) {
            if (strtolower($name) !== 'set-cookie') {
                continue;
            }

            foreach ($values as $value) {
                $pair = explode(';', $value, 2)[0];
                if (!str_contains($pair, '=')) {
                    continue;
                }

                [$cookieName, $cookieValue] = explode('=', $pair, 2);
                $cookieName = trim($cookieName);
                if ($cookieName !== '') {
                    $cookies[$cookieName] = trim($cookieValue);
                }
            }
        }

        $this->cookieHeader = implode('; ', array_map(
            static fn (string $name, string $value): string => $name.'='.$value,
            array_keys($cookies),
            array_values($cookies),
        ));
    }
}
