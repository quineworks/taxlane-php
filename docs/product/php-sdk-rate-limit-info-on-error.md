# PHP SDK: expose rate-limit info on thrown exceptions, not just on success

Status: spec, self-initiated (2026-12-05 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` was empty for
`quineworks/taxlane-php` at the start of this run (`gh issue list --label
agent-product --state open` → `[]`). Grounding: current
`quineworks/taxlane-php` `main` (2026-12-05) — `src/TaxLane.php`'s `post()`,
`src/TaxLaneApiException.php`, `tests/CurlStub.php`,
`tests/TaxLaneTest.php` — plus `quineworks/tax-lane`'s `sdk/src/error.ts`
and `sdk-python/src/taxlane/_error.py`/`_rate_limit.py` (read for grounding
only, not edited by this run — this repo is a generated mirror of
`tax-lane`'s `sdk-php/`, same convention as taxlane-php#7/#13/#15/#32/#34).

## The gap (fresh research, 2026-12-05)

`post()` already parses the three `X-RateLimit-*` response headers into
`$responseHeaders` for **every** response, success or failure — the
README's own "Rate limits" section states they're "present on every
successful and `4xx` response." On the success path, `post()` returns all
three (`limit`/`remaining`/`reset`) to the caller as the `rateLimit` key.
On the **error** path, every one of those three headers is parsed and then
discarded — only `Retry-After` is extracted (and only matters when
`$status === 429`); `TaxLaneApiException`'s constructor has no parameter
for `limit`/`remaining`/`reset` at all, so a caller catching any exception
this SDK throws — a plain 400, a 404, or a 429 — has no way to learn how
close they were to the limit, even though the API sent that information on
the very response the SDK is currently discarding it from.

This is a real, not just cosmetic, gap, and it's inconsistent with this
SDK's own documented behavior:

- **The 429 case is the one where this matters most, and it's the one
  most clearly broken.** A caller who hits `TaxLaneRateLimitException`
  already knows they're rate-limited; what they actually need to decide
  *how long to back off and how aggressively to throttle going forward* is
  `limit`/`remaining` alongside `retryAfter` — but today they get only
  `retryAfter`, and have to re-derive the rest by making another request.
- **Even a plain 400/404 silently throws away a free signal.** A caller
  building their own client-side rate-limit telemetry (e.g. logging
  `remaining` on every call, success or failure, to alert before they run
  dry) has to special-case "catch the exception and somehow also get the
  headers" today — there's no path to that at all, success or failure,
  from inside a `catch` block.
- **The success path already proves the shape is right.** `post()`'s
  return value already carries exactly
  `['limit' => int, 'remaining' => int, 'reset' => int]` — this spec
  doesn't invent a new shape, it just stops throwing the same information
  away on the other branch of the same `if ($status !== 200)` check.

**Competitive grounding** (fresh search this run, "PHP SDK API client
exception expose rate limit headers on error best practice" and "Stripe
PHP SDK rate limit exception"):

- Rate-limit headers being present on **every** response, not just 429s,
  is itself the documented norm elsewhere too — Brevo's and Apple Ads
  Platform's API docs both describe rate-limit headers as present on every
  response regardless of status, matching this SDK's own README claim
  exactly.
- Attaching the full set of response headers (not just a single
  derived field) to the thrown exception is an established PHP SDK
  pattern — the MT5 Manager API PHP SDK's exception type carries the
  response headers and body alongside the HTTP status, specifically so a
  `catch` block doesn't need a second round-trip to see what the server
  actually sent back.
- Several PHP API SDKs surveyed this run (e.g. the Law4Devs PHP SDK's
  exception hierarchy) consistently expose the triggering response's
  metadata on the exception object itself rather than only on the
  successful-response return value — the asymmetry this SDK currently has
  (full `rateLimit` on success, none on failure) is the outlier against
  that norm, not the baseline.

**What this spec deliberately does not re-litigate**: this is not a retry/
backoff feature — `tax-lane#1889`'s "no retry/backoff, no configuration
surface" non-goal is untouched; nothing here adds a loop, a delay, or a
public config knob. It's a pure information-exposure fix: the exact same
three integers `post()` already parses and already knows for every error
response, now reaching the caller instead of being dropped.

## What ships

### 1. `TaxLaneApiException` gains an optional `rateLimit` constructor
   parameter and a `getRateLimit()` getter

```php
class TaxLaneApiException extends \RuntimeException implements TaxLaneException
{
    private ?int $retryAfter;
    /** @var array{limit: int, remaining: int, reset: int}|null */
    private ?array $rateLimit;

    public function __construct(
        string $message,
        int $code,
        ?int $retryAfter = null,
        ?array $rateLimit = null
    ) {
        parent::__construct($message, $code);
        $this->retryAfter = $retryAfter;
        $this->rateLimit = $rateLimit;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    /**
     * The same {limit, remaining, reset} shape a successful call's
     * `rateLimit` key carries, parsed off this same error response's
     * X-RateLimit-* headers -- null only if the API ever sends a non-200
     * response without them (hasn't happened per tax-lane#1884, kept
     * nullable defensively rather than asserting it can't).
     *
     * @return array{limit: int, remaining: int, reset: int}|null
     */
    public function getRateLimit(): ?array
    {
        return $this->rateLimit;
    }
}
```

`$rateLimit` defaults to `null` so this is a strictly additive,
backward-compatible constructor change — every existing
`new TaxLaneApiException($message, $status, $retryAfter)` call elsewhere
(there are none outside `post()` today, but the default guards any future
one too) keeps compiling unchanged. `TaxLaneRateLimitException` inherits
`getRateLimit()` unchanged, same as it already inherits `getRetryAfter()`.

### 2. `post()` builds the same `rateLimit` array on both branches

```php
if ($status !== 200) {
    $message = /* unchanged */;
    $retryAfter = isset($responseHeaders['retry-after']) ? (int) $responseHeaders['retry-after'] : null;
    $rateLimit = isset($responseHeaders['x-ratelimit-limit'])
        ? [
            'limit' => (int) $responseHeaders['x-ratelimit-limit'],
            'remaining' => (int) $responseHeaders['x-ratelimit-remaining'],
            'reset' => (int) $responseHeaders['x-ratelimit-reset'],
        ]
        : null;
    throw $status === 429
        ? new TaxLaneRateLimitException($message, $status, $retryAfter, $rateLimit)
        : new TaxLaneApiException($message, $status, $retryAfter, $rateLimit);
}
```

Guarded on `isset($responseHeaders['x-ratelimit-limit'])` (rather than
asserting it's always present) so a hypothetical future non-200 response
missing the header — e.g. a raw Gateway-level error that never reaches the
Lambda, bypassing the code path that sets `X-RateLimit-*` — degrades to
`getRateLimit() === null` instead of throwing a spurious type error on a
missing array key.

### README

Add one short paragraph to the existing "Errors" section, right after the
`TaxLaneRateLimitException` example, and a cross-reference from "Rate
limits":

```php
use TaxLane\TaxLane;
use TaxLane\TaxLaneRateLimitException;

try {
    TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
} catch (TaxLaneRateLimitException $e) {
    $e->getRateLimit(); // ['limit' => 50, 'remaining' => 0, 'reset' => 1757750400]
    sleep($e->getRetryAfter() ?? 1);
}
```

One sentence: "Every `TaxLaneApiException` (including the 429 subtype)
exposes `getRateLimit()`, the same `{limit, remaining, reset}` shape a
successful call's `rateLimit` key carries, parsed off that same error
response — not just `getRetryAfter()`."

## Explicit non-goals (MVP cut line)

- **No retry/backoff logic.** Unchanged from `tax-lane#1889` — this is a
  read-only accessor on information already parsed, not a loop.
- **No full raw-headers accessor (`getHttpHeaders()`-style grab-bag).**
  Several SDKs researched this run (MT5 Manager API) expose the entire raw
  header set on the exception; this SDK exposes only the one struct it
  already has a documented shape and parsing path for
  (`X-RateLimit-*` → `rateLimit`), matching this package's existing
  "no new config/accessor surface beyond what's already documented"
  posture rather than opening a new general-purpose debugging API.
- **No change to the JS/Python SDKs.** Both `TaxLaneApiError`/
  `TaxLaneApiError` (JS/Python respectively) have the exact same
  asymmetry today (`retryAfter`/`retry_after` only, no rate-limit struct
  on the thrown error) — out of scope for this run regardless (scoped to
  `taxlane-php` only, per this run's #314/#317 directive). If a future
  audit wants parity there too, that's a separate spec filed against
  `tax-lane`, not this one.

## Where the implementation lands

Same convention as `taxlane-php#32`/`#34`/`#7`/`#13`/`#15`: this repo
(`quineworks/taxlane-php`) is a generated mirror of `quineworks/tax-lane`'s
`sdk-php/` directory, overwritten on every tagged release by that repo's
`sdk-php-publish` CI. The actual code change belongs in
`tax-lane:sdk-php/src/TaxLaneApiException.php` and
`tax-lane:sdk-php/src/TaxLane.php`, tagged and synced down to this repo
afterward. This doc is filed here because `taxlane-php` is where this
product's issues are triaged, not because the code change happens here
directly.

## Test cases (for whichever repo actually implements this)

- A 429 response via `CurlStub` (default headers: limit 50/remaining
  12/reset a fixed timestamp, plus `Retry-After`) → caught
  `TaxLaneRateLimitException`'s `getRateLimit()` returns
  `['limit' => 50, 'remaining' => 12, 'reset' => <timestamp>]`, and
  `getRetryAfter()` still returns the parsed `Retry-After` value
  (regression check — the two getters are independent, not a swap).
- A 400 response via `CurlStub` with the default rate-limit headers →
  caught base `TaxLaneApiException`'s `getRateLimit()` returns the same
  shape (proves this isn't 429-only, matching the README's "every
  successful and 4xx response" claim).
- A 400 response with the `X-RateLimit-*` headers explicitly omitted from
  `CurlStub::respond()`'s `$headers` override → `getRateLimit()` returns
  `null`, not a type error or a bogus zero-filled array.
- Existing `getRetryAfter()`-only tests (`testPopulatesRetryAfterFromThe
  HeaderOnA429Response`, `testA400ResponseThrowsTheBaseApiExceptionNotThe
  RateLimitSubtype`, etc.) still pass unchanged — confirms this is
  additive and doesn't disturb the existing constructor-argument order
  (new parameter appended last, not inserted).
- A successful `calculatePaye` call's returned `rateLimit` key still
  matches exactly what a *failed* call on the same stubbed headers would
  report via `getRateLimit()` — same values, same shape, proving the two
  paths are now symmetric.
