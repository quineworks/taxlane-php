# PHP SDK: a global/env-based base-URL default, instead of per-call only

Status: spec, self-initiated (2026-12-07 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` was empty for
`quineworks/taxlane-php` at the start of this run (`gh issue list --label
agent-product --state open` → `[]`; this repo's own open issue/PR lists were
also both `[]`). Grounding: current `quineworks/taxlane-php` `main`
(2026-12-07, HEAD `d6f6d68`) — `src/TaxLane.php`'s `attempt()` and every
public `calculate*()` method's signature — plus `quineworks/tax-lane`'s
`sdk/src/client.ts` and `sdk-python/src/taxlane/_client.py` (read for
grounding only, not edited by this run — this repo is a generated mirror of
`tax-lane`'s `sdk-php/`, so any accepted code change here must actually land
there, same convention as `taxlane-php#7`/`#13`/`#15`/`#32`/`#34`/`#37`/
`#41`/`#49`/`#53`/`#55`).

## The gap (fresh research, 2026-12-07)

Every one of this SDK's 14 public methods takes an optional trailing
`?string $baseUrl = null` argument, resolved in `attempt()` as:

```php
$url = ($baseUrl ?? self::API_BASE_URL) . $path;
```

This is the *only* customization point this SDK exposes anywhere (see
`README.md`'s own "no config surface" posture, repeated across the
Timeouts/User-Agent sections) — and it's genuinely useful for pointing a
local/staging/CI environment at something other than production, exactly
as the README's own `calculatePaye(['grossAnnualIncome' => 'not a
number'], 'http://localhost:3000')` example shows.

But it only works **per call**. A consumer who wants every call in their
app/test suite to hit a staging URL instead of `https://api.taxlane.ng`
has no way to set that once — they have to thread `$baseUrl` through
every single call site, including ones buried inside their own library
code that has no reason to know about environments at all. Confirmed by
reading every `calculate*()` signature in `src/TaxLane.php`: there is no
class-level mutable state for this today (the only existing mutable
static state is `fake()`'s `$fakeResponses`/`$recorded`, added by
`taxlane-php#43`/`#44` for an unrelated purpose).

**Competitive grounding** (fresh search this run):

- Stripe's PHP SDK (and its Java sibling explicitly) exposes a **global
  static setter** pattern for exactly this class of SDK-wide default —
  `Stripe::setApiVersion()` configures API-wide behavior once, instead of
  threading a parameter through every call. The PHP SDK's own
  `BaseStripeClient` additionally accepts an `api_base` key in its client
  config for the equivalent of this SDK's `$baseUrl`. Either way, the
  pattern is "set once, apply everywhere" — never "pass per call only."
- The Nigerian-market comparators closest to this SDK's own audience —
  community Laravel wrappers around Paystack's API, which (like this SDK)
  target the same PHP/Laravel hosting story the README already cites
  (shared hosting, Forge, Vapor) — standardize on reading the base URL
  from a **`.env` variable**, not a per-call argument: `maxiviper117/
  laravel-paystack-sdk` uses `PAYSTACK_BASE_URL`, `binkode/laravel-paystack`
  uses `PAYSTACK_URL`. Every one of them defaults sensibly and only needs
  overriding for a non-default host — the same shape this spec proposes.
- Checked both sibling SDKs in `quineworks/tax-lane` to confirm this isn't
  already solved elsewhere and silently just missing here: `sdk/src/
  client.ts` (`options?.baseUrl ?? API_BASE_URL`) and `sdk-python/src/
  taxlane/_client.py` (`base_url or API_BASE_URL`) are **both per-call
  only too** — identical gap, not a PHP-specific oversight. Out of scope
  to fix in this PHP-only run (see Explicit non-goals), but worth a future
  `tax-lane`-filed spec once this pattern is proven out here.

This is a real friction point for exactly the integration pattern this
SDK's own README highlights as a feature (Laravel apps running multiple
environments off one `.env` file, Docker images driven by env vars, CI
pointing at a local/staging API) — the SDK's only customization knob
currently can't be set at the environment/bootstrap level at all, only at
each individual call site.

## What ships

A new, minimal global override, resolved with this precedence (highest to
lowest) in `attempt()`:

1. **The existing per-call `$baseUrl` argument**, unchanged — still wins
   over everything else. No existing call site's behavior changes.
2. **`TaxLane::setBaseUrl(?string $baseUrl)`** — a new static setter.
   Passing a non-null string sets the override; passing `null` clears it
   back to following (3)/(4). Exists for application bootstrap code
   (a Laravel `AppServiceProvider::boot()`, a test suite's `setUp()`) that
   wants to set this once in code, not via an env var.
3. **The `TAXLANE_BASE_URL` environment variable**, read via `getenv()`
   fresh on every request (not cached at class-load) — so a test using
   `putenv()`/`$_ENV` in `setUp()`/`tearDown()` takes effect immediately,
   and so this works identically whether the env var comes from a real
   process environment, a Docker `ENV`, or Laravel's `.env` (which
   ultimately populates the process environment too — no `.env`-file
   parsing is added by this SDK itself, see non-goals).
4. **`self::API_BASE_URL`** (`https://api.taxlane.ng`) — unchanged
   default, reached only when none of the above apply.

```php
// New private static state, alongside the existing $fakeResponses/$recorded:
private static ?string $configuredBaseUrl = null;

public static function setBaseUrl(?string $baseUrl): void
{
    self::$configuredBaseUrl = $baseUrl;
}

private static function resolveBaseUrl(?string $explicit): string
{
    if ($explicit !== null) {
        return $explicit;
    }
    if (self::$configuredBaseUrl !== null) {
        return self::$configuredBaseUrl;
    }
    $env = getenv('TAXLANE_BASE_URL');
    if ($env !== false && $env !== '') {
        return $env;
    }
    return self::API_BASE_URL;
}
```

`attempt()`'s existing line changes from:

```php
$url = ($baseUrl ?? self::API_BASE_URL) . $path;
```

to:

```php
$url = self::resolveBaseUrl($baseUrl) . $path;
```

No other call site changes — `post()`, `calculateMany()`'s wave loop, and
`calculatePayrollBatch()`'s chunking loop all already thread `$baseUrl`
through to `attempt()` unchanged, so they inherit the new precedence for
free with zero code changes of their own.

### README

Add a new short "Base URL" subsection (placement: right after
"Quickstart", before "Endpoints" — it's a bootstrap-time concern a reader
hits immediately after the per-call `$baseUrl` example already shown
there):

> Every method's optional trailing `$baseUrl` argument always wins when
> passed. Without it, this SDK checks, in order: `TaxLane::setBaseUrl()`
> (if called), then the `TAXLANE_BASE_URL` environment variable, then
> `https://api.taxlane.ng`. Set `TAXLANE_BASE_URL` in your `.env` (Laravel,
> Docker, or any 12-factor-style setup) to point every call at a
> local/staging API without touching a single call site:
>
> ```php
> use TaxLane\TaxLane;
>
> TaxLane::setBaseUrl('http://localhost:3000'); // e.g. in a test's setUp()
> TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]); // hits localhost
> TaxLane::setBaseUrl(null); // back to TAXLANE_BASE_URL / production default
> ```

## Explicit non-goals (MVP cut line)

- **No options array / config object.** One scalar setter for one
  setting, matching this SDK's existing single-scalar-argument style
  everywhere else (`fake(array $responses)` is an array because it's
  genuinely a map of many methods → responses, not a general config bag —
  not a precedent to generalize from for a single string value).
- **No `.env`-file parsing.** This SDK stays zero-Composer-dependency; it
  reads the process environment via `getenv()` only. Loading an actual
  `.env` file into the process environment (`vlucas/phpdotenv`, Laravel's
  own bootstrap) is the calling application's job, same as it already is
  for every other env var that application reads.
- **No other setting gains the same treatment in this pass** — not
  timeouts, not retry counts, not concurrency. Every one of those already
  has an explicit "not configurable" non-goal recorded in prior specs
  (`php-sdk-retry-5xx-connection-errors.md`, `php-sdk-calculate-many-
  concurrent-batch.md`); this spec doesn't reopen any of them. Base URL is
  the one setting that already varies per call today — this just adds a
  way to set that existing variation once instead of per call.
- **No change to the JS/Python SDKs.** Confirmed above both have the
  identical per-call-only gap, but fixing it there is a separate spec
  filed against `tax-lane` directly, out of scope for this PHP-only run.
- **No validation of the URL's shape** (scheme, trailing slash, etc.) —
  matches the existing per-call `$baseUrl` argument's own total lack of
  validation; a malformed value fails the same way a malformed explicit
  `$baseUrl` argument already does today (a connection error from curl).

## Where the implementation lands

Same convention as every prior spec in this repo: `quineworks/taxlane-php`
is a generated mirror of `quineworks/tax-lane`'s `sdk-php/` directory,
overwritten on every tagged release by that repo's `sdk-php-publish` CI.
The actual code change belongs in `tax-lane:sdk-php/src/TaxLane.php` (plus
the mirrored `README.md`'s new "Base URL" subsection), tagged and synced
down to this repo afterward. This doc is filed here because `taxlane-php`
is where this product's issues are triaged, not because the code change
happens here directly.

## Test cases (for whichever repo actually implements this)

- No `setBaseUrl()` call, no `TAXLANE_BASE_URL` env var set, no explicit
  `$baseUrl` argument → `CurlStub::request()['url']` starts with
  `https://api.taxlane.ng` (regression: today's existing default,
  unchanged).
- Explicit `$baseUrl` argument passed, with `setBaseUrl()` *also* called
  to something different → the explicit argument wins (precedence #1 over
  #2).
- `setBaseUrl('http://staging.example')` called, no explicit argument →
  resolves to `http://staging.example`.
- `setBaseUrl()` called to something, with `TAXLANE_BASE_URL` *also* set
  via `putenv()` to something different, no explicit argument →
  `setBaseUrl()`'s value wins (precedence #2 over #3).
- `putenv('TAXLANE_BASE_URL=http://ci.internal')`, no `setBaseUrl()` call,
  no explicit argument → resolves to `http://ci.internal`.
- `setBaseUrl('http://staging.example')` then `setBaseUrl(null)` called,
  no explicit argument, no env var → falls through to
  `https://api.taxlane.ng` (regression: `null` actually clears it, doesn't
  leave the prior value stuck).
- `calculateMany()` and `calculatePayrollBatch()`'s chunked path both
  honor a `setBaseUrl()`/env override with zero method-specific code
  changes (confirms they inherit `resolveBaseUrl()` for free via
  `post()`/`attempt()`).
- `TaxLane::fake()` mode is entirely unaffected — `resolveFake()` never
  calls `attempt()`/`resolveBaseUrl()`, so fake mode's behavior is
  byte-for-byte unchanged regardless of any `setBaseUrl()`/env state.
- Each PHPUnit test's `tearDown()` calls `TaxLane::setBaseUrl(null)` (and
  `putenv('TAXLANE_BASE_URL')` where set) so no override leaks between
  tests — same isolation discipline `CurlStub::reset()` and `resetFake()`
  already enforce.
