# quineworks/taxlane

[![Latest Stable Version](https://img.shields.io/packagist/v/quineworks/taxlane.svg)](https://packagist.org/packages/quineworks/taxlane)
[![Total Downloads](https://img.shields.io/packagist/dt/quineworks/taxlane.svg)](https://packagist.org/packages/quineworks/taxlane)
[![PHP Version Require](https://img.shields.io/packagist/php-v/quineworks/taxlane.svg)](composer.json)
[![License](https://img.shields.io/packagist/l/quineworks/taxlane.svg)](LICENSE)

Nigeria PAYE, VAT, WHT, CIT, CGT & 9 more tax calculators, as static PHP
method calls — no API key, no Guzzle, no account.

```php
use TaxLane\TaxLane;

TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000])['data'];
// ['taxableIncome' => 6000000, 'payeTax' => 870000, 'monthlyTax' => 72500, ...]
```

- **Zero Composer dependencies** — only the `ext-curl` PHP extension, which
  ships with essentially every PHP install (shared hosting, Laravel
  Forge/Vapor, Docker's official `php` images). No Guzzle.
- **A single static facade**, `TaxLane\TaxLane` — one `camelCase` method per
  endpoint, each taking the request body as a plain associative array (the
  real camelCase JSON keys, no translation layer) so a call can never drift
  from the live API's request shape.
- **No API key, no account, no rate-limit tiers to configure** — the API
  itself has none.

**Typed constants.** Six methods take request fields with a fixed set of
valid string values (e.g. `calculateVat`'s `mode`). Each of those fields
now also accepts a case from the matching `TaxLane\Enums\*` backed enum,
for IDE autocomplete and typo-proofing — the raw string this SDK has
always accepted still works unchanged, so this is purely additive:

Requires PHP 8.1+ (backed enums are a PHP 8.1 language feature) — this
package's own floor stays PHP 8.0, so if you're on 8.0 keep using the raw
string form shown below the example; everything else in this SDK works
unchanged on 8.0.

```php
use TaxLane\TaxLane;
use TaxLane\Enums\VatMode;

// New: IDE-autocompleted, typo-proof.
TaxLane::calculateVat(['amount' => 100_000, 'mode' => VatMode::Inclusive]);

// Still works, unchanged: the raw string this SDK has always accepted.
TaxLane::calculateVat(['amount' => 100_000, 'mode' => 'inclusive']);
```

See [`src/Enums/`](src/Enums/) for the full enum list.

Every method returns `['data' => ..., 'rateLimit' => ..., 'requestId' => ...]`
— `data` is the parsed JSON response as a plain associative array, not a
generated class/DTO (see [Response shape](#response-shape) below for why),
`rateLimit` is the ceiling that request was measured against (see
[Rate limits](#rate-limits)), and `requestId` is a handle you can give
TaxLane support for this exact request (see [Request ID](#request-id)).

<details>
<summary>Contents</summary>

- [Install](#install)
- [Quickstart](#quickstart)
- [Base URL](#base-url)
- [Endpoints](#endpoints)
- [Response shape](#response-shape)
- [Errors](#errors)
- [Timeouts](#timeouts)
- [User-Agent](#user-agent)
- [Rate limits](#rate-limits)
- [Request ID](#request-id)
- [Limits](#limits)
- [Batching with calculateMany](#batching-with-calculatemany)
- [Testing](#testing)
- [Distribution](#distribution)
- [License](#license)

</details>

## Install

```sh
composer require quineworks/taxlane
```

## Quickstart

```php
use TaxLane\TaxLane;

$response = TaxLane::calculatePaye([
    'grossAnnualIncome' => 6_000_000,
    'annualRentPaid' => 1_200_000,
]);
$response['data'];
// ['taxableIncome' => 5760000, 'payeTax' => 826800, 'annualTax' => 826800, 'monthlyTax' => 68900,
//  'reliefs' => [...], 'bandBreakdown' => [...]]
$response['rateLimit'];
// ['limit' => 50, 'remaining' => 49, 'reset' => 1757750400]
$response['requestId'];
// 'IB1uHjZEoAMEJjw=' -- give this to TaxLane support if something looks wrong
```

Every method throws `TaxLane\TaxLaneApiException` (a `\RuntimeException` --
`getMessage()`/`getCode()` carry the API's error string/HTTP status) on a
non-200 response, and accepts an optional trailing `$baseUrl` argument to
point at a local/staging API instead of the production default:

```php
use TaxLane\TaxLane;
use TaxLane\TaxLaneApiException;

try {
    TaxLane::calculatePaye(['grossAnnualIncome' => 'not a number'], 'http://localhost:3000');
} catch (TaxLaneApiException $e) {
    echo $e->getCode() . ' ' . $e->getMessage(); // 400 "grossAnnualIncome is required and must be a number"
    echo $e->getRetryAfter(); // seconds to wait before retrying, only non-null on a 429
}
```

## Base URL

Every method's optional trailing `$baseUrl` argument always wins when
passed. Without it, this SDK checks, in order: `TaxLane::setBaseUrl()`
(if called), then the `TAXLANE_BASE_URL` environment variable, then
`https://api.taxlane.ng`. Set `TAXLANE_BASE_URL` in your `.env` (Laravel,
Docker, or any 12-factor-style setup) to point every call at a
local/staging API without touching a single call site:

```php
use TaxLane\TaxLane;

TaxLane::setBaseUrl('http://localhost:3000'); // e.g. in a test's setUp()
TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]); // hits localhost
TaxLane::setBaseUrl(null); // back to TAXLANE_BASE_URL / production default
```

## Endpoints

| Method | Calculates |
|---|---|
| [`calculatePaye`](#calculatepaye) | PAYE on an employee's gross annual income |
| [`solveGrossFromNetPaye`](#solvegrossfromnetpaye) | The gross annual income that nets a target take-home after PAYE |
| [`calculatePayrollBatch`](#calculatepayrollbatch) | PAYE for up to 1,000 employees in one call |
| [`calculateVat`](#calculatevat) | VAT on an amount, inclusive or exclusive |
| [`calculatePresumptive`](#calculatepresumptive) | Presumptive tax on turnover |
| [`calculateDirectAssessment`](#calculatedirectassessment) | Direct Assessment tax on turnover + expenses |
| [`calculateCit`](#calculatecit) | Companies Income Tax eligibility + liability |
| [`calculateWht`](#calculatewht) | Withholding tax on a transaction |
| [`calculateEmployerCost`](#calculateemployercost) | Full employer cost of a salary package |
| [`calculateCgt`](#calculatecgt) | Capital Gains Tax on a disposal |
| [`calculateStampDuty`](#calculatestampduty) | Stamp duty on an instrument |
| [`calculateImportDuty`](#calculateimportduty) | Import duty + landed cost on a shipment |
| [`calculateNhfContribution`](#calculatenhfcontribution) | NHF contribution on basic salary |
| [`calculatePensionContribution`](#calculatepensioncontribution) | Pension contribution + balance projection |
| [`calculateCapitalAllowances`](#calculatecapitalallowances) | Taxable profit from assessable profit, capital allowances & loss relief |

### `calculatePaye`

```php
use TaxLane\TaxLane;

TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000, 'annualRentPaid' => 1_200_000])['data'];
// [
//   'taxableIncome' => 5760000,
//   'payeTax' => 826800,
//   'annualTax' => 826800,
//   'monthlyTax' => 68900,
//   'reliefs' => ['rentRelief' => 240000, 'pensionRelief' => 0, 'nhfRelief' => 0, 'nhisRelief' => 0, 'lifeAssurancePremiumRelief' => 0, 'minimumWageExempt' => false, 'taxableTerminationBenefit' => 0],
//   'bandBreakdown' => [
//     ['from' => 800000, 'to' => 3000000, 'rate' => 0.15, 'taxInBand' => 330000],
//     ['from' => 3000000, 'to' => 5760000, 'rate' => 0.18, 'taxInBand' => 496800],
//   ],
// ]
```

Only `grossAnnualIncome` is required — every other field defaults to `0`.

### `solveGrossFromNetPaye`

**Know the take-home figure, not the gross?** `solveGrossFromNetPaye()`
finds the `grossAnnualIncome` that nets exactly your target after PAYE,
by bisecting against `calculatePaye()` itself:

```php
use TaxLane\TaxLane;

TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 5_000_000])['data'];
// ['grossAnnualIncome' => 6027344.0, 'result' => [...same shape calculatePaye() returns...]]
```

Takes every field `calculatePaye()` accepts except `grossAnnualIncome`
(the value being solved for), plus the required `targetAnnualNet`.
`secondaryAnnualIncome`, if set, is held fixed and added on top of the
solved primary gross at every trial. A missing, non-numeric, or negative
`targetAnnualNet` throws `\InvalidArgumentException` before any network
call.

Each call makes several real requests to arrive at an answer (a
sequential bisection search, typically a few dozen round-trips) — fine
for a one-off lookup, but don't call this in a loop over many employees
at once; see [Rate limits](#rate-limits).

### `calculatePayrollBatch`

```php
use TaxLane\TaxLane;

TaxLane::calculatePayrollBatch([
    'employees' => [
        ['grossAnnualIncome' => 6_000_000],
        ['grossAnnualIncome' => 900_000, 'annualRentPaid' => 400_000],
    ],
])['data'];
// ['results' => [['taxableIncome' => 6000000, ...], ['taxableIncome' => 820000, ...]]]
```

Calculates PAYE for up to 1,000 employees in one request — `results[i]` is
exactly what `calculatePaye($employees[i])` would return, in the same
order. An invalid item throws with an `employees[i].`-prefixed message;
there's no partial-success mode.

**More than 1,000 employees?** Pass as many as you have — this SDK
transparently splits anything over 1,000 into multiple sequential
requests and stitches the results back into one `results` array in the
original order. An invalid item's `employees[i].`-prefixed error index
always refers to its position in your original array, not its position
within whichever chunk this SDK sent it in.

### `calculateVat`

```php
TaxLane::calculateVat(['amount' => 100_000, 'mode' => 'exclusive'])['data'];
// ['net' => 100000, 'vat' => 7500, 'gross' => 107500]
```

### `calculatePresumptive`

```php
TaxLane::calculatePresumptive(['turnover' => 20_000_000])['data'];
// ['turnover' => 20000000, 'taxOwed' => 200000, 'belowFloor' => false, 'monthlySetAside' => 16666.666666666668, 'turnoverToFloor' => 0]
```

### `calculateDirectAssessment`

```php
TaxLane::calculateDirectAssessment([
    'turnover' => 10_000_000,
    'allowableExpenses' => 3_000_000,
    'qualifyingCapitalExpenditure' => 1_000_000,
    'capitalAllowanceAssetClass' => 'plantAgriculturalEquipmentFurniture',
])['data'];
// ['turnover' => 10000000, 'allowableExpenses' => 3000000, 'capitalAllowance' => 200000, 'taxableProfit' => 6800000, 'taxOwed' => 1014000, 'effectiveRate' => 0.14911764705882352]
```

### `calculateCit`

```php
TaxLane::calculateCit([
    'turnover' => 30_000_000,
    'fixedAssets' => 100_000_000,
    'isProfessionalServices' => false,
    'taxableProfit' => 5_000_000,
    'assessableProfit' => 8_000_000,
])['data'];
// [
//   'eligibility' => ['turnover' => 30000000, 'fixedAssets' => 100000000, 'isProfessionalServices' => false, 'turnoverEligible' => true, 'fixedAssetsEligible' => true, 'eligible' => true, 'rate' => 0],
//   'standardRate' => ['taxableProfit' => 5000000, 'annualTax' => 1500000],
//   'developmentLevy' => ['assessableProfit' => 8000000, 'developmentLevy' => 320000],
// ]
```

`eligibility` is always returned. `standardRate` is included only when
`taxableProfit` is sent; `developmentLevy` is included only when
`assessableProfit` is sent — the three are independently computed.

### `calculateWht`

```php
TaxLane::calculateWht(['transactionType' => 'professionalFees', 'amount' => 1_000_000, 'mode' => 'gross'])['data'];
// ['transactionType' => 'professionalFees', 'mode' => 'gross', 'amount' => 1000000, 'rate' => 0.05, 'gross' => 1000000, 'withheld' => 50000, 'net' => 950000]
```

### `calculateEmployerCost`

```php
TaxLane::calculateEmployerCost([
    'annualBasicSalary' => 6_000_000,
    'annualHousingAllowance' => 1_000_000,
    'annualTransportAllowance' => 500_000,
])['data'];
// ['annualGrossPay' => 7500000, 'pensionablePay' => 7500000, 'employerPensionContribution' => 750000, ..., 'employeePaye' => [...]]
```

### `calculateCgt`

```php
TaxLane::calculateCgt([
    'taxpayerType' => 'individual',
    'assetType' => 'property',
    'disposalProceeds' => 50_000_000,
    'costBase' => 30_000_000,
])['data'];
// ['chargeableGain' => 20000000, 'exempt' => false, 'cgtLiability' => 3630000]
```

`digitalAssetCategory` is required when `assetType` is `'digital-asset'`,
ignored otherwise.

### `calculateStampDuty`

```php
TaxLane::calculateStampDuty(['instrumentType' => 'tenancy', 'amount' => 12_000_000])['data'];
// ['instrumentType' => 'tenancy', 'amount' => 12000000, 'rate' => 0.0078, 'duty' => 93600, 'exempt' => false]
```

### `calculateImportDuty`

```php
TaxLane::calculateImportDuty(['fob' => 5_000_000, 'freight' => 300_000, 'insurance' => 100_000, 'band' => '20'])['data'];
// ['fob' => 5000000, 'freight' => 300000, 'insurance' => 100000, 'cif' => 5400000, 'band' => '20', 'dutyRate' => 0.2, 'duty' => 1080000, 'surcharge' => 75600, 'etls' => 27000, 'fcs' => 200000, 'vat' => 508695, 'totalLandedCost' => 7291295]
```

### `calculateNhfContribution`

```php
TaxLane::calculateNhfContribution(['annualBasicSalary' => 3_000_000])['data'];
// ['annualBasicSalary' => 3000000, 'annualNhfContribution' => 75000, 'monthlyNhfContribution' => 6250]
```

### `calculatePensionContribution`

```php
TaxLane::calculatePensionContribution(['annualBasicSalary' => 3_000_000, 'yearsToProject' => 10])['data'];
// [
//   'pensionablePay' => 3000000,
//   'employeeContribution' => 240000,
//   'employerContribution' => 300000,
//   'voluntaryContribution' => 0,
//   'totalAnnualContribution' => 540000,
//   'projection' => [['year' => 0, 'balance' => 0], ['year' => 1, 'balance' => 578000], ...],
// ]
```

Only `annualBasicSalary` is required — `yearsToProject` defaults to `10`
(clamped to 50) and every other field defaults to `0`/`0.07`.

### `calculateCapitalAllowances`

```php
TaxLane::calculateCapitalAllowances([
    'assessableProfit' => 20_000_000,
    'broughtForwardLossRelief' => 3_000_000,
    'capitalAllowances' => [
        'rate10' => ['qualifyingExpenditure' => 10_000_000],
        'rate25' => ['qualifyingExpenditure' => 6_000_000],
    ],
])['data'];
// [
//   'assessableProfit' => 20000000,
//   'lossReliefApplied' => 3000000,
//   'lossReliefCarriedForward' => 0,
//   'capitalAllowanceApplied' => 2500000,
//   'capitalAllowanceCarriedForward' => 0,
//   'taxableProfit' => 14500000,
// ]
```

Only `assessableProfit` is required. Unlike every other method above, this
one takes a nested `capitalAllowances` array (keyed `rate10`/`rate20`/
`rate25`) and flattens it to the API's nine flat wire fields internally,
since `POST /v1/capital-allowances` has never accepted a nested body.

## Response shape

Every method returns `['data' => ..., 'rateLimit' => ..., 'requestId' => ...]`.
`data` is the parsed JSON response body as a plain associative array, *not* a generated
readonly class/DTO. PHP has no structural-typing import across a package
boundary the way the JS/TS SDK's cross-package TS type import does, and
hand-duplicating every response shape in a third, PHP-only schema would be
exactly the kind of extra place to maintain and drift from that SDK avoided
in the first place. A plain array is also the common pattern lightweight
PHP API-wrapper packages use for response bodies when they don't need
strict typing for a stateless, no-auth JSON POST. Each method's PHPDoc
block documents `data`'s top-level keys so an IDE isn't left guessing
without a shape entirely.

## Errors

A missing or non-numeric/non-boolean required field, or an invalid enum
value, throws `TaxLane\TaxLaneApiException` with `getCode()` of `400` and
a `getMessage()` describing the offending field. See the full
field-by-field reference at [taxlane.ng/developers](https://taxlane.ng/developers)
or the [OpenAPI spec](https://taxlane.ng/openapi.json).

Every exception this SDK throws implements the `TaxLane\TaxLaneException`
marker interface, so a single `catch (TaxLaneException $e)` catches
anything the SDK itself threw, API or network:

- `TaxLane\TaxLaneApiException` — any non-200 API response. `getCode()` is
  the HTTP status, `getMessage()` is the API's `error` string.
- `TaxLane\TaxLaneRateLimitException` — a `TaxLaneApiException` subtype,
  thrown specifically on a `429`. A `429` is retried once automatically
  before this exception is thrown — see [Limits](#limits). Catch this
  instead of checking `getCode() === 429` when you want to special-case
  rate limiting:

  ```php
  use TaxLane\TaxLane;
  use TaxLane\TaxLaneApiException;
  use TaxLane\TaxLaneRateLimitException;

  try {
      TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
  } catch (TaxLaneRateLimitException $e) {
      $e->getRateLimit(); // ['limit' => 50, 'remaining' => 0, 'reset' => 1757750400]
      sleep($e->getRetryAfter() ?? 1);
  } catch (TaxLaneApiException $e) {
      echo $e->getCode() . ' ' . $e->getMessage();
  }
  ```

  Every `TaxLaneApiException` (including the 429 subtype) exposes
  `getRateLimit()`, the same `{limit, remaining, reset}` shape a
  successful call's `rateLimit` key carries, parsed off that same error
  response — not just `getRetryAfter()`.

- `TaxLane\TaxLaneConnectionException` — a `\RuntimeException` subtype,
  thrown instead of the API exceptions above when the request never got a
  response at all (DNS/TLS/connection failure, or the request timed out —
  see [Timeouts](#timeouts)). A `5xx` or connection failure is retried up
  to twice automatically before this exception is thrown — see
  [Limits](#limits).

Existing code that catches `TaxLaneApiException` or the bare
`\RuntimeException` keeps working unchanged — both new types are subtypes
of what was already thrown, not a replacement for it.

## Timeouts

Every request has a 5-second connect timeout and a 30-second total
timeout, hardcoded — generous enough that a slow but healthy response
never trips it, tight enough that a stalled connection fails fast instead
of hanging the calling process forever. Not configurable; this SDK has no
constructor/config surface (see [Install](#install)), and curl's own
default is no timeout at all.

## User-Agent

Every request sends `User-Agent: quineworks-taxlane-php/<version>
PHP/<php-version>` (e.g. `quineworks-taxlane-php/0.1.11 PHP/8.3.1`) — not
configurable.

## Rate limits

Every response's `rateLimit` key (`['limit' => int, 'remaining' => int,
'reset' => int]`) is parsed from that response's `X-RateLimit-Limit`/
`X-RateLimit-Remaining`/`X-RateLimit-Reset` headers — present on every
successful and `4xx` response. On an error, that same shape is available
via `TaxLaneApiException::getRateLimit()` — not just on a successful
call's `rateLimit` key. On a `429`, `TaxLaneApiException::
getRetryAfter()` additionally returns the number of seconds to wait
before retrying, parsed from the `Retry-After` header — see the
`TaxLaneRateLimitException` example in [Errors](#errors) above for the
recommended way to catch it. [`solveGrossFromNetPaye`](#solvegrossfromnetpaye)
makes several requests per call (a bisection search), not one — avoid
calling it in a tight loop over many employees at once.

## Request ID

Every response also carries a `requestId` (parsed from the API Gateway's
`apigw-requestid` header) — on success, as a third top-level key next to
`data`/`rateLimit`; on an error, via `TaxLaneApiException::getRequestId()`.
Include it when reporting an issue to TaxLane support so we can find your
exact request in our logs:

```php
use TaxLane\TaxLane;
use TaxLane\TaxLaneApiException;

try {
    $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
    $response['requestId']; // e.g. "IB1uHjZEoAMEJjw="
} catch (TaxLaneApiException $e) {
    $e->getRequestId(); // same shape, parsed off the error response
}
```

`TaxLaneConnectionException` has no `getRequestId()` — a connection failure
means no response (and therefore no headers) was ever received, same
reasoning as that exception not having `getRateLimit()` either.

## Limits

No API key required, no daily cap. The underlying API is limited to 50
requests/second (100 burst) at the shared Gateway level to keep the service
available for everyone. Every calculator endpoint is a pure, side-effect-free
calculation, so this SDK automatically retries once on a `429`, waiting
however long the response's `Retry-After` header says (capped at 5 seconds)
before retrying — if the second attempt is also rate-limited,
`TaxLaneRateLimitException` is thrown as before. A `5xx` response or a
dropped connection (DNS/TLS/timeout failure) is retried up to twice more,
with a short capped-random backoff between attempts — if every attempt
fails, `TaxLaneApiException` or `TaxLaneConnectionException` is thrown as
before. A plain `4xx` other than `429` still throws on the first attempt,
unchanged — a request-shape error produces the identical result on every
retry.

Need to call one of these calculators for many records at once? See
[Batching with `calculateMany`](#batching-with-calculatemany) below for a
bounded-concurrency alternative to a one-at-a-time loop.

## Batching with `calculateMany`

```php
use TaxLane\TaxLane;

$results = TaxLane::calculateMany('calculateVat', [
    ['amount' => 100_000, 'mode' => 'exclusive'],
    ['amount' => -5, 'mode' => 'exclusive'], // invalid -- isolated, doesn't abort the batch
    ['amount' => 250_000, 'mode' => 'inclusive'],
]);

$results[0]['data']['vat'];                   // 7500
$results[1] instanceof \TaxLane\TaxLaneApiException; // true -- getCode() === 400
$results[2]['data']['vat'];                   // 32608.69...
```

`calculateMany(string $method, array $inputs, ?string $baseUrl = null): array`
runs any of this SDK's 13 single-item `calculate*()` methods (everything
except `calculatePayrollBatch`, which already has its own server-side
batch endpoint and keeps its own all-or-nothing failure model) over a list
of inputs with bounded, `curl_multi`-based concurrency instead of a
blocking one-at-a-time loop. `$method` is the method name as a string
(`'calculateVat'`, not `'/v1/vat'`) — passing `'calculatePayrollBatch'` or
an unrecognized name throws `\InvalidArgumentException` immediately,
before any network call.

`$results` is always the same length as `$inputs`, in the same order:
`$results[$i]` is either that item's success shape (exactly what calling
the single-item method standalone would have returned) or the actual
`TaxLaneApiException`/`TaxLaneConnectionException` it would have thrown —
**never thrown out of `calculateMany()` itself**. Each input is treated as
an independent record (think 500 separate invoices), so one bad row never
aborts the other 499 — unlike `calculatePayrollBatch()`'s one logical
payroll run, where an all-or-nothing failure is what you actually want. If
you do want all-or-nothing here, it's one line away:
`foreach ($results as $r) { if ($r instanceof \Throwable) throw $r; }`.

Concurrency is fixed at 5 in-flight requests at a time and isn't
configurable — the API's 50 req/sec limit (see [Limits](#limits) above) is
shared across every caller, not just yours, so a batching helper here
stays a conservative, fixed-ceiling citizen of that shared limit rather
than a knob you could accidentally turn into a bad one. The existing 429/
5xx/connection retry behavior described in [Limits](#limits) still
applies, just computed once per wave of up to 5 instead of once per
request.

`TaxLane::fake()` (see [Testing](#testing) below) works with
`calculateMany()` the same way it works with every other method — no new
concepts needed.

## Testing

Every endpoint here is a real network call with no way to point it at
anything but a live server — `TaxLane::fake()` lets your own test suite
exercise code that calls this SDK without hitting the network, the
network's rate limit, or production itself.

```php
use TaxLane\TaxLane;

TaxLane::fake([
    'calculatePaye' => ['taxableIncome' => 5_760_000, 'payeTax' => 826_800, 'annualTax' => 826_800, 'monthlyTax' => 68_900],
    'calculateVat' => TaxLane::fakeError(400, 'amount is required'),
]);

TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000])['data'];
// ['taxableIncome' => 5760000, 'payeTax' => 826800, 'annualTax' => 826800, 'monthlyTax' => 68900]
// -- no network call made.
```

`fake(array $responses = [])` turns on fake mode, keyed by the public
method name you call (`calculatePaye`, not `/v1/paye`) — a plain array
value becomes that call's `data`, with `rateLimit` synthesized as
`['limit' => 50, 'remaining' => 49, 'reset' => time() + 60]` and
`requestId` defaulted to `null` (a faked response has no real HTTP
response to parse one from), unless the array already has both a `data`
and a `rateLimit` key, in which case that shape is used as given —
`requestId` still defaults to `null` there too unless you supply it
explicitly. `TaxLane::fakeError(int $status, string
$message, ?int $retryAfter = null)` is a small factory you use as a map
value in place of a plain array to make that method throw instead of
return — `$status === 429` throws `TaxLaneRateLimitException`; anything
else throws the base `TaxLaneApiException`, exactly the exception type
your code would see from the real API. A method call with no matching key
in `$responses` throws `TaxLane\TaxLaneFakeNotConfiguredException` (a
`TaxLaneException`) naming the missing method, rather than silently
falling through to a real network call.

`resetFake()` turns fake mode back off (every subsequent call hits the
real network again) and clears recorded calls — call this in your test
suite's `tearDown()`/`afterEach`. `recorded()` returns every call made
since the last `fake()`/`resetFake()`, in order, as `['method' => string,
'input' => array]`, letting you assert what your own code sent without a
mock framework:

```php
TaxLane::fake(['calculatePaye' => ['payeTax' => 826_800]]);
$payslip->generate(); // calls TaxLane::calculatePaye() internally
$calls = TaxLane::recorded();
$calls[0]['method']; // 'calculatePaye'
$calls[0]['input']['grossAnnualIncome']; // 6000000
```

## Distribution

Published to [Packagist](https://packagist.org/packages/quineworks/taxlane)
as `quineworks/taxlane`. This README's source of truth is
`quineworks/tax-lane`'s `sdk-php/` directory — the code here in
[`quineworks/taxlane-php`](https://github.com/quineworks/taxlane-php) is a
public mirror, kept in sync by that repo's `sdk-php-publish` CI workflow on
every tagged release, so that Packagist (which needs anonymous access to a
public VCS repo, and can't index a subdirectory of a larger repo) has
something to actually publish. Don't edit this copy directly — the next
sync will overwrite it. See [`CHANGELOG.md`](CHANGELOG.md) for
release-by-release history.

## License

MIT — see [`LICENSE`](LICENSE).
