# Lotería Nacional checker

Symfony console command that checks numbers for Spain's Lotería Nacional draws using the public JSON endpoints of SELAE (`loteriasyapuestas.es`). By default it checks the Christmas draw. It runs locally on demand: there is no scheduler, database or HTTP API.

## Requirements

- PHP 8.4 or newer
- Composer
- Network access to `www.loteriasyapuestas.es`

## Installation

```bash
composer install
```

## Usage

Check numbers for the Christmas draw (default, 20 EUR per number):

```bash
php bin/console loteria:comprobar 12345 00012 72451
```

Other examples:

```bash
# Comma-separated numbers, JSON output
php bin/console loteria:comprobar 12345,00012 --json

# Current draw or El Niño draw
php bin/console loteria:comprobar 12345 --sorteo=actual
php bin/console loteria:comprobar 12345 --sorteo=nino

# Any Lotería Nacional draw by its draw id
php bin/console loteria:comprobar 12345 --idsorteo=1331909101

# Read numbers from a file: one per line, comma-separated or a JSON array
php bin/console loteria:comprobar --file=numeros.txt --sorteo=navidad

# Ignore the local cache and query the source
php bin/console loteria:comprobar 12345 --fresh
```

### Options

| Option | Description |
| --- | --- |
| `--sorteo=navidad\|nino\|actual` | Draw to check. Default: `navidad`. |
| `--idsorteo=ID` | Lotería Nacional draw id. Takes precedence over `--sorteo`. |
| `--file=PATH` | File with numbers, one per line, comma-separated, or a JSON array. |
| `--importe=AMOUNT` | Amount played in euros. Default: `20`. |
| `--json` | Print the result as JSON. |
| `--fresh` | Ignore local draw and state caches and query SELAE. |

## How it works

The command reads two SELAE services:

- `GET /servicios/premioDecimoWeb?idsorteo=<drawId>` for finished draws.
- `GET /servicios/premioDecimoProvisionalWeb` while a draw is in progress.
- `GET /f/loterias/estaticos/json/estadoCelebracionLNAC.json` to resolve the Christmas, El Niño and current draw ids.

Requests use browser-like headers and keep the cookies returned by the site. For finished draws, the source returns all winning entries in `compruebe[]` and the command matches the requested number against them.

For live draws, the provisional endpoint also returns `listadoPremiosAsociados` with the prizes for approximations, centenas, endings and the refund. The command applies the same matching rules as the official website: exact entries from `compruebe[]` plus those associated prizes. A number can accumulate more than one prize.

Prizes are returned by SELAE in cents for the draw's default stake. The command scales the prize to `--importe`, which defaults to 20 EUR. For the Christmas draw the default stake is already 20 EUR, so values are not changed.

### Local cache

- `var/loterias/{drawId}.json` stores the winning numbers returned by the source for each draw. For live draws it also stores the associated prizes and any requested numbers that win through those rules.
- If a requested number is already in the cache, the command answers from the cache without HTTP requests.
- If any requested number is missing, the command makes one request to the source, updates the cache with all returned winning numbers and answers all requested numbers.
- Numbers without a prize are not cached.
- If SELAE responds with `E019` or `E020` (results not available yet, including the start of a live draw), the cache is not modified.
- `var/loterias/state.json` caches the draw state briefly.

### Live draws

When a draw is in progress, the provisional endpoint is used and the output is marked as provisional. The command applies the exact entries and the associated prizes of the official website. Provisional winners calculated from associated prizes are saved in the draw cache after the first source query.

## Tests

```bash
php bin/phpunit
php bin/console lint:container
```

Tests use PHPUnit fixtures and a mocked HTTP client. They do not call SELAE.

## Project structure

- `src/Command/ComprobarLoteriaCommand.php`: CLI input, cache flow and output.
- `src/Loteria/SelaeClient.php`: SELAE HTTP client, headers, cookies and JSON parsing.
- `src/Loteria/PrizeChecker.php`: number normalization and prize scaling.
- `src/Loteria/PrizeCache.php`: local JSON cache for draws and draw state.
- `src/Loteria/DrawState.php`, `src/Loteria/DrawResult.php`: value objects.
- `tests/`: unit and command tests with fixtures.

## Disclaimer

This is an unofficial tool for personal use. It is not affiliated with SELAE. The only binding source for prize claims is the official prize list published by SELAE.
