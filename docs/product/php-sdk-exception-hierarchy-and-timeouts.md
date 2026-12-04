# PHP SDK: distinguishable exception types + a default connect/read timeout

Status: spec, self-initiated (2026-12-04 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` was empty for
`quineworks/taxlane-php` at the start of this run (`gh issue list --label
agent-product --state open` → `[]`). Grounding: current
`quineworks/taxlane-php` `main` (2026-12-04) — `src/TaxLane.php`,
`src/TaxLaneApiException.php`, `tests/TaxLaneTest.php`,
`tests/CurlStub.php` — plus `quineworks/tax-lane`'s
`docs/product/developer-api-php-sdk.md` (the SDK's original spec; read for
grounding only, not edited by this run — this repo is a generated mirror
of `tax-lane`'s `sdk-php/`, so any accepted code change here must actually
land there, same convention as taxlane-php#7/#13/#15).

## The gap (fresh competitive research, 2026-12-04)

Two small, independently-shippable robustness/ergonomics gaps, found by
reading `TaxLane::post()` against how comparable PHP API-client SDKs
behave today:

- **No connect/read timeout is set on the curl handle.** `post()` calls
  `curl_setopt_array()` with `CURLOPT_POST`/`CURLOPT_POSTFIELDS`/
  `CURLOPT_HTTPHEADER`/`CURLOPT_RETURNTRANSFER`/`CURLOPT_HEADERFUNCTION`
  only — no `CURLOPT_CONNECTTIMEOUT`/`CURLOPT_TIMEOUT`. curl's own default
  is **no timeout at all**, so a stalled TCP handshake or a server that
  accepts a connection and never responds hangs the calling PHP process
  indefinitely. A CLI script or long-running worker (the exact deployment
  shape this zero-dependency SDK targets — "shared hosting, Laravel Forge/
  Vapor, Docker's official `php` images" per the original spec) has no
  `max_execution_time` backstop to kill that hang the way a typical
  web-request PHP-FPM process would.
- **Every non-200 failure mode throws the same shape of exception**, so a
  caller who wants to treat "the API said my input is invalid" (400),
  "I'm being rate-limited" (429), and "the network/DNS/TLS layer failed
  before any response arrived" (a bare `\RuntimeException` from
  `curl_error()`) differently has to inspect `getCode()`/catch two
  unrelated exception types rather than catch a specific, named type.
  `TaxLaneApiException::getRetryAfter()` already singles out 429 as a
  distinct case internally (`tax-lane#1889`) but doesn't expose it as a
  distinct *type* — a caller must call `getRetryAfter() !== null` instead
  of `catch (TaxLaneRateLimitException $e)`.

**Competitive grounding** (fresh search this run, "PHP SDK API client
exception hierarchy retries timeout best practices 2026" and "Paystack PHP
SDK features 2026"):

- Stripe's PHP SDK (`stripe-php`) throws a dedicated exception subtype per
  failure class under one common `ApiErrorException` base —
  `RateLimitException`, `InvalidRequestException`, and
  `ApiConnectionException` are all distinct, catchable types, not one flat
  exception the caller has to inspect `getCode()` on.
- Current-generation PHP API SDKs researched this run (Bird, Brevo, a
  Postman-generated-SDK survey) all treat a connect/read timeout as the
  transport's job and set one by default, even when (like Bird) they
  otherwise avoid a hard dependency by discovering whatever PSR-18 client
  is already installed.
- Several actively-maintained community Paystack PHP packages (e.g.
  `starfolksoftware/paystack-php`) advertise full PHP 8+ typed exceptions
  as a selling point alongside PSR-18 support.

**What this spec deliberately does *not* re-litigate**: `tax-lane#1889`'s
"no retries/backoff/timeout **configuration surface**, no auth" non-goal
was reasoned specifically against *rate-limit* backoff and a *public
config knob* — this API has no per-caller rate-limit tier to work around,
so retry-on-429 logic would have nothing real to accomplish, and the
original spec's zero-Composer-dependency, zero-config-surface bar still
holds. A **hardcoded internal default** timeout is a different thing: it
adds no public parameter, no dependency, and no retry logic — it only
stops an indefinite hang on a network failure that has nothing to do with
the API's rate limiting at all. This spec's exception-hierarchy change is
equally orthogonal: it's a pure additive type refinement of an existing
thrown value, not a retry.

## What ships

### 1. A default connect/read timeout, hardcoded, no new config surface

`post()` adds two fixed options to the existing `curl_setopt_array()` call:

```php
\CURLOPT_CONNECTTIMEOUT => 5,  // seconds to establish the TCP connection
\CURLOPT_TIMEOUT => 30,        // seconds for the whole request/response
```

Values are picked the same way the JS/Python SDKs picked their own
implicit `fetch`/`urllib` defaults — generous enough that a slow but
healthy API response never trips it (this API's calculators are pure,
synchronous, sub-second server-side work), tight enough that a stalled
connection fails fast instead of hanging forever. Not exposed as a
constructor/parameter option — same "no configuration surface" posture
`tax-lane#1889` already set, just applied to a sane hardcoded value
instead of "no timeout at all."

### 2. Two new exception subtypes, both purely additive/backward-compatible

```php
namespace TaxLane;

interface TaxLaneException extends \Throwable
{
    // Marker only -- lets a caller write one catch(TaxLaneException) for
    // "any failure this SDK itself threw", network or API, without
    // catching unrelated \RuntimeExceptions from their own code.
}

final class TaxLaneConnectionException extends \RuntimeException implements TaxLaneException
{
    // Thrown by post() in place of the current bare `new \RuntimeException(...)`
    // when curl_exec() returns false -- same message format
    // ("TaxLane request failed: {$error}"), just a named type instead of
    // PHP's own generic RuntimeException.
}
```

```php
final class TaxLaneRateLimitException extends TaxLaneApiException
{
    // Thrown instead of the base TaxLaneApiException only when $status === 429.
    // getRetryAfter() is inherited unchanged.
}
```

`TaxLaneApiException` itself gains `implements TaxLaneException` **and
must drop its current `final` keyword** — `final class TaxLaneApiException
extends \RuntimeException` becomes `class TaxLaneApiException extends
\RuntimeException implements TaxLaneException`. Dropping `final` is
required, not optional: `TaxLaneRateLimitException extends
TaxLaneApiException` above is a fatal error otherwise (PHP does not allow
extending a `final` class). No other change to `TaxLaneApiException`.

**Backward compatibility is exact**: every existing `catch
(TaxLaneApiException $e)` still catches a 429 (it's a subclass); every
existing `catch (\RuntimeException $e)` still catches a connection failure
(it's a subclass). No existing call site breaks. A caller who wants the
new, more specific behavior opts in by adding a narrower `catch` block;
nobody is forced to change anything.

### Updated `post()` logic (status dispatch only — everything else unchanged)

```php
if ($status !== 200) {
    $message = /* unchanged */;
    $retryAfter = isset($responseHeaders['retry-after']) ? (int) $responseHeaders['retry-after'] : null;
    throw $status === 429
        ? new TaxLaneRateLimitException($message, $status, $retryAfter)
        : new TaxLaneApiException($message, $status, $retryAfter);
}
```

### README

Add one short subsection under "Errors" showing the new `catch
(TaxLaneRateLimitException)` pattern as the recommended way to special-
case 429s (replacing the existing `$e->getCode() === 429` snippet, which
keeps working but is no longer the documented idiom).

## Explicit non-goals (MVP cut line)

- **No retry/backoff logic of any kind.** Still correctly out of scope per
  `tax-lane#1889` — nothing above adds a retry loop, only a hardcoded
  timeout and a named exception type for a failure mode that already
  exists today.
- **No configurable timeout parameter.** A fixed internal default, not a
  new public knob — matches the "no configuration surface" bar.
- **No sub-exception taxonomy for 400s.** Every validation failure is
  still one `TaxLaneApiException` with a field-specific `getMessage()`
  (already descriptive, e.g. `"grossAnnualIncome is required and must be
  a number"`) — there's no equivalent competitive signal for splitting
  400s further the way there is for 429 (`getRetryAfter()` already
  special-cases exactly that one status today).
- **No Guzzle/PSR-18/PSR-3 dependency.** Unchanged from `tax-lane#1889` —
  nothing here needs one.

## Where the implementation lands

This repo (`quineworks/taxlane-php`) is a generated mirror of
`quineworks/tax-lane`'s `sdk-php/` directory, overwritten on every tagged
release by that repo's `sdk-php-publish` CI (confirmed via this repo's own
README: "Don't edit this copy directly — the next sync will overwrite
it."). Same convention as taxlane-php#7 ("fix must land in tax-lane's
sdk-php/, not here") — the actual code change belongs in
`tax-lane:sdk-php/src/TaxLane.php` and
`tax-lane:sdk-php/src/TaxLaneApiException.php` (or their `sdk-php/`
equivalents), tagged and synced down to this repo afterward. This doc is
filed here because `taxlane-php` is where this product's issues are
triaged (matching #6/#7/#13/#15's own precedent), not because the code
changes here directly.

## Test cases (for whichever repo actually implements this)

- `calculatePaye` against a `CurlStub` configured to return HTTP 429 with
  a `Retry-After` header → caller catches `TaxLaneRateLimitException`
  specifically (not just the base type) and `getRetryAfter()` returns the
  parsed value.
- Same 429 case, caught via the existing `catch (TaxLaneApiException $e)`
  — still works unchanged (backward-compat regression check).
- `CurlStub` configured so `curl_exec()` returns `false` with a stub error
  string → caller catches `TaxLaneConnectionException` specifically, and
  via the existing bare `catch (\RuntimeException $e)` — both must work.
- A single `catch (TaxLaneException $e)` block catches both the 429 case
  and the connection-failure case in one test, proving the marker
  interface actually unifies them.
- Assert `CURLOPT_CONNECTTIMEOUT` and `CURLOPT_TIMEOUT` are present with
  the documented values in whatever options `CurlStub` records from
  `curl_setopt_array()` — regression guard against a future edit quietly
  dropping them.
- A 400 case still throws plain `TaxLaneApiException` (not the rate-limit
  subtype) — guards the `$status === 429` dispatch from drifting to "any
  non-200."
