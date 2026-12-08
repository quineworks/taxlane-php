# PHP SDK: a `TaxLane::fake()` test double so consumers don't hit the live API in CI

Status: spec, self-initiated (2026-12-06 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` is empty for
`quineworks/taxlane-php` at the start of this run (`gh issue list --label
agent-product --state open` → `[]`; the only open issue, `#10`, is
CEO-only/unrelated).
Grounding: current `quineworks/taxlane-php` `main` (2026-12-06, HEAD
`6c0690c`) — `src/TaxLane.php`'s `post()`/`attempt()`, the full exception
hierarchy (`TaxLaneException`/`TaxLaneApiException`/
`TaxLaneRateLimitException`/`TaxLaneConnectionException`), `tests/
CurlStub.php`, and this repo's own README. This repo is a generated mirror
of `quineworks/tax-lane`'s `sdk-php/` directory (same convention as
`taxlane-php#7`/`#13`/`#15`/`#32`/`#34`/`#37`/`#41`) — not edited by this
run, see "Where the implementation lands" below.

## The gap (fresh research, 2026-12-06)

Every one of this SDK's 14 methods makes a real HTTPS call to
`api.taxlane.ng` (or a caller-supplied `$baseUrl`) with **no way to swap
that out**. Today, any consumer application that wants to unit-test code
that calls `TaxLane::calculatePaye(...)` etc. has exactly two options:

1. Let the test hit the real production API over the network, or
2. Re-implement this SDK's own `curl_*`-shadowing trick (`tests/
   CurlStub.php`'s technique) themselves, inside their own test suite,
   against a class they don't own.

Neither is acceptable at the scale a real consumer's CI runs at: this
SDK's own typical caller is a payroll/accounting app (the README's worked
examples are PAYE/VAT/CIT — exactly payroll and bookkeeping software
territory) whose test suite plausibly calls these methods hundreds of
times across unit tests for payslip generation, invoice VAT math, etc.
Option 1 means every one of those test runs is network-dependent (fails
on a flaky connection or a CI runner with restricted egress), shares the
50 req/s/100-burst Gateway ceiling (`docs/product/
php-sdk-auto-retry-429.md`) with every other real caller instead of being
isolated, and can't deterministically exercise error paths (a 400, a 429,
a dropped connection) without actually breaking something. Option 2 is
real work this SDK should be doing once, not pushing onto every consumer.

**Competitive grounding** (fresh search this run, "Laravel Http::fake test
without network" and "PHP SDK fake mode testing without network stripe
paystack"): Laravel's own HTTP client ships `Http::fake()` specifically
to solve this — stub per-URL responses, assert what was sent, and
guarantee zero real network calls inside a test, a pattern Laravel's docs
describe as essential because "while testing, you may wish to... avoid
actually sending a request." The same shape (register canned
responses, intercept the real transport, expose what was captured for
assertions) is the standard answer to "how do I test code that calls an
HTTP API" across the PHP ecosystem — this spec adapts it to a static
facade with no HTTP-client object to swap, since `TaxLane` deliberately
has none (see README's "no Guzzle" design choice, which this spec does
not revisit).

This SDK is unusually well-suited to a *simple* version of this pattern
precisely because of the same property the retry spec leaned on: every
endpoint is a pure, side-effect-free calculation with a small, fixed set
of request paths (14, enumerated below) — there's no session/auth state,
no webhook, no multi-call workflow to simulate, just "given this method
call, return this canned shape instead of calling the network."

## What ships

### Three new public static methods on `TaxLane`

```php
TaxLane::fake(array $responses = []): void
TaxLane::resetFake(): void
TaxLane::recorded(): array // list<array{method: string, input: array<string, mixed>}>
```

**`fake(array $responses = [])`** turns on fake mode. `$responses` is
keyed by the **public method name** the consumer actually calls (not the
internal REST path — a consumer calling `TaxLane::calculatePaye(...)`
should never need to know it maps to `POST /v1/paye`):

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

- A plain array value becomes that call's `data`; `rateLimit` is
  synthesized as `['limit' => 50, 'remaining' => 49, 'reset' => time() + 60]`
  (matching the production default a caller would see on a healthy
  account) unless the array itself has both a `data` and a `rateLimit` key,
  in which case that full shape is used verbatim (for the rare test that
  cares about a specific `remaining`/`reset` value).
- **`TaxLane::fakeError(int $status, string $message, ?int $retryAfter = null): object`**
  is a small factory returning an opaque value object — used as a map
  value in place of a plain array to make that method throw instead of
  return. `$status === 429` throws `TaxLaneRateLimitException`; anything
  else throws the base `TaxLaneApiException` — exactly the exception type
  a consumer's own code would see from the real API, so a test asserting
  `catch (TaxLaneRateLimitException $e)` works identically against a fake
  as it would against production.
- **A method call with no matching key in `$responses` throws** a new
  `TaxLane\TaxLaneFakeNotConfiguredException` (implements
  `TaxLaneException`, so it's still catchable by any existing
  `catch (TaxLaneException $e)`) naming the missing method — fails loud
  instead of silently falling through to a real network call. This is the
  one design choice this spec is most deliberate about: a half-configured
  fake that quietly lets *some* calls reach production is a worse footgun
  than a hard failure, since it would look like a passing test today and
  an intermittent real-network dependency the next time someone adds a
  new call site inside the same test.

**`resetFake()`** turns fake mode back off (every subsequent call hits the
real network again, today's unchanged behavior) and clears recorded
calls. Consumers call this in their test suite's `tearDown()`/`afterEach`
— same convention this repo's own `tests/CurlStub::reset()` already
documents for itself ("Call `CurlStub::reset()` in each test's
`tearDown`").

**`recorded()`** returns every call made since the last `fake()`/
`resetFake()`, in order, as `['method' => string, 'input' => array]` —
lets a consumer assert *what* their own code sent without needing a mock
framework:

```php
TaxLane::fake(['calculatePaye' => ['payeTax' => 826_800]]);
$payslip->generate(); // calls TaxLane::calculatePaye() internally
$calls = TaxLane::recorded();
assert($calls[0]['method'] === 'calculatePaye');
assert($calls[0]['input']['grossAnnualIncome'] === 6_000_000);
```

`recorded()` is populated in fake mode only — it does not also log real
network calls, keeping it a pure testing aid rather than request logging.

### Implementation shape

Three new private statics (`$fakeResponses`, `$recording` — null when
faking is off — and a `METHOD_BY_PATH` map built once from the 14
existing `self::post($path, ...)` call sites) plus one early-return
branch inserted at the top of `post()`:

```php
private const METHOD_BY_PATH = [
    '/v1/paye' => 'calculatePaye',
    '/v1/payroll/batch' => 'calculatePayrollBatch',
    '/v1/vat' => 'calculateVat',
    '/v1/presumptive' => 'calculatePresumptive',
    '/v1/direct-assessment' => 'calculateDirectAssessment',
    '/v1/cit' => 'calculateCit',
    '/v1/wht' => 'calculateWht',
    '/v1/employer-cost' => 'calculateEmployerCost',
    '/v1/cgt' => 'calculateCgt',
    '/v1/stamp-duty' => 'calculateStampDuty',
    '/v1/import-duty' => 'calculateImportDuty',
    '/v1/nhf-contribution' => 'calculateNhfContribution',
    '/v1/pension-contribution' => 'calculatePensionContribution',
    '/v1/capital-allowances' => 'calculateCapitalAllowances',
];

private static ?array $fakeResponses = null; // null = faking off
private static array $recorded = [];

private static function post(string $path, array $body, ?string $baseUrl): array
{
    if (self::$fakeResponses !== null) {
        return self::resolveFake($path, $body);
    }
    // ...today's retry loop, unchanged...
}
```

`resolveFake()` looks up `self::METHOD_BY_PATH[$path]`, records
`['method' => ..., 'input' => $body]` into `$recorded`, then returns the
canned success shape or throws per the mapped value — `$baseUrl` is
ignored in fake mode (a faked call never touches any URL, local or
production, so there's nothing for it to do).

This touches zero existing call sites (`self::post('/v1/paye', ...)`
etc. keep their current two-argument-plus-`$baseUrl` signature unchanged)
— the lookup happens by path inside `post()` itself, not by threading a
method name through every one of the 14 call sites.

### README

New "Testing" section (placed after "Limits", before "Distribution"),
covering the three methods above with the `calculatePaye`/`fakeError`
example shown above, plus one sentence on why this exists: *"Every
endpoint here is a real network call with no way to point it at anything
but a live server — `TaxLane::fake()` lets your own test suite exercise
code that calls this SDK without hitting the network, the network's rate
limit, or production itself."*

## Explicit non-goals (MVP cut line)

- **No response queue per method.** Each `fake()` call maps one method to
  one canned response/error for every call to it during that fake
  session — same "single response repeats" simplicity `CurlStub` itself
  had before the retry spec's queue extension. A test needing a different
  result on a second call to the *same* method must call `fake()` again
  (which replaces the whole map and clears `recorded()`); a true
  per-call sequence is a plausible fast-follow if a real test suite hits
  this limit, not pre-built speculatively here.
- **No request-body matching/assertions beyond `recorded()`.** No
  built-in `assertSent(callable $callback)` helper the way Laravel's
  `Http` facade has one — `recorded()` gives a consumer everything needed
  to write that assertion themselves with whatever assertion
  style/framework (PHPUnit, Pest, plain `assert()`) their own test suite
  already uses, without this SDK taking an opinion on it.
- **No path-pattern/wildcard matching.** `fake()`'s keys are exact method
  names only; there's no regex or `*` support, because the whole surface
  is 14 fixed methods, not an open set of URLs the way a general HTTP
  client fake needs to handle.
- **Does not touch the JS/Python SDKs.** A parallel `TaxLane.fake()` for
  the JS SDK and the Python SDK's test ergonomics are plausible, equally
  valid fast-follows, but both live in `tax-lane` (the JS SDK) or a
  different repo, out of scope for a run restricted to `taxlane-php` only
  (#314/#317).
- **`TaxLaneFakeNotConfiguredException` is new, additive, narrow.** It
  only ever throws when fake mode is on and a call wasn't configured for
  it — it cannot fire against the real API, so no existing `catch`
  block's behavior changes.

## Where the implementation lands

Same convention as `taxlane-php#7`/`#13`/`#15`/`#32`/`#34`/`#37`/`#41`:
this repo is a generated mirror of `quineworks/tax-lane`'s `sdk-php/`
directory, overwritten on every tagged release by that repo's
`sdk-php-publish` CI. The actual code change belongs in
`tax-lane:sdk-php/src/TaxLane.php` (new `TaxLaneFakeNotConfiguredException`
class alongside the existing exception files, plus the mirrored
`README.md`), tagged and synced down to this repo afterward. This doc is
filed here because `taxlane-php` is where this product's issues are
triaged, not because the code change happens here directly.

## Test cases (for whichever repo actually implements this)

- `TaxLane::fake(['calculatePaye' => ['payeTax' => 1]])` then
  `TaxLane::calculatePaye([...])` → returns
  `['data' => ['payeTax' => 1], 'rateLimit' => ['limit' => 50, 'remaining' => 49, 'reset' => <a recent timestamp>]]`,
  **and `CurlStub::request()` stays `null`** (regression proof that no
  network call — real or stubbed-curl — happened at all).
- `TaxLane::fake(['calculatePaye' => ['data' => ['payeTax' => 1], 'rateLimit' => ['limit' => 10, 'remaining' => 0, 'reset' => 1_000]]])`
  → the full shape is returned verbatim, proving the "already has
  `data`+`rateLimit` keys" escape hatch.
- `TaxLane::fake(['calculateVat' => TaxLane::fakeError(400, 'amount is required')])`
  then `TaxLane::calculateVat([...])` → throws `TaxLaneApiException` with
  `getCode() === 400` and `getMessage() === 'amount is required'`.
- `TaxLane::fake(['calculateWht' => TaxLane::fakeError(429, 'Too Many Requests', retryAfter: 2)])`
  then `TaxLane::calculateWht([...])` → throws
  `TaxLaneRateLimitException` (not the base class) with
  `getRetryAfter() === 2`, and critically **does not retry** — fake mode
  bypasses `post()`'s retry loop entirely, so this is a single throw, not
  two attempts.
- `TaxLane::fake(['calculatePaye' => [...]])` then calling
  `TaxLane::calculateVat([...])` (a method *not* in the map) → throws
  `TaxLaneFakeNotConfiguredException` naming `calculateVat`.
- Two calls to `TaxLane::calculatePaye(...)` while faked → `recorded()`
  returns two entries in call order, each with that call's exact `$input`.
- `TaxLane::resetFake()` after a `fake()` session → the next
  `TaxLane::calculatePaye(...)` call reaches the real `post()`/`attempt()`
  path again (provable in a test via `CurlStub::respond(...)` + asserting
  `CurlStub::request()` is no longer `null`), and `recorded()` is empty.
- `TaxLane::fake()` with an empty array, then any method call → throws
  `TaxLaneFakeNotConfiguredException` (proves "fake mode with nothing
  configured" fails loud rather than silently passing through).
