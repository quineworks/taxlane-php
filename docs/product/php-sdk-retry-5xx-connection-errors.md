# PHP SDK: retry transient `5xx`/connection failures with capped exponential backoff + jitter

Status: spec, self-initiated (2026-12-06 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` and the
repo's open-issue/open-PR lists were both empty for `quineworks/
taxlane-php` at the start of this run (`gh issue list --state open` → `[]`,
`gh pr list --state open` → `[]`).
Grounding: current `quineworks/taxlane-php` `main` (2026-12-06, HEAD
`9c06d3d`) — `src/TaxLane.php`'s `post()`/`attempt()` (the 429-retry loop
already shipped, `MAX_RETRIES`/`MAX_RETRY_WAIT_SECONDS`), `src/
TaxLaneConnectionException.php`, `src/TaxLaneApiException.php`, `tests/
CurlStub.php` (already supports a queued-response sequence, `fail()`, and
`usleepCalls()` from the 429-retry work), and this repo's own
`docs/product/php-sdk-auto-retry-429.md` — plus `tax-lane:docs/product/
developer-api-php-sdk.md` (read for grounding only, not edited by this
run — this repo is a generated mirror of `tax-lane`'s `sdk-php/`, same
convention as taxlane-php#7/#13/#15/#32/#34/#37/#41/#47).

## The gap (fresh research, 2026-12-06)

`docs/product/php-sdk-auto-retry-429.md` (shipped, `taxlane-php#41`/`#42`)
gave `post()` a bounded retry loop for one specific failure: a `429` with
an authoritative `Retry-After` header. Its own "Explicit non-goals"
section named exactly the gap this spec closes and said so outright:

> No retry on `5xx` or `TaxLaneConnectionException` (network failure) in
> this pass. Both are plausibly also safe to retry given the same
> no-side-effects property... A real second occurrence of transient
> `5xx`/connection flakiness in the wild is the concrete signal to revisit
> that as a fast-follow, not pre-committed here.

This spec revisits it on the strength of the market-competitive bar
(#254/#318), not a reported incident — there's no filed finding of
flakiness to cite, and this doc says so plainly rather than inventing one.
What's changed is that every justification the 429 spec used to make
automatic retrying *safe* applies identically here, unexamined until now:

- **Every endpoint is still a pure, side-effect-free calculation** — the
  same property `php-sdk-auto-retry-429.md` leaned on to retry a 429
  automatically applies with zero modification to a `5xx` or a dropped
  connection. Retrying `calculatePaye` after a stalled TLS handshake is
  exactly as safe as retrying it after a 429; nothing about *which*
  failure occurred changes whether re-sending the same input is
  side-effect-free.
- **Today, `attempt()`'s `curl_exec() === false` branch and any `5xx`
  response both throw on the very first occurrence, unconditionally** —
  `post()`'s retry loop only ever catches `TaxLaneRateLimitException`
  (`src/TaxLane.php`, the `while (true)` loop around `self::attempt(...)`).
  A momentary DNS blip, a TLS handshake retry, or a Lambda cold-start
  `502`/`503` under load — all transient, all gone a few hundred
  milliseconds later on a real retry — currently surface to the caller as
  a hard failure on the very first attempt, with no SDK-level mitigation
  at all.
- **The test infrastructure the 429 spec built already generalizes.**
  `tests/CurlStub.php` already queues a *sequence* of responses
  (`respond()` pushes, consumed one-per-call) and already exposes
  `usleepCalls()` to assert backoff without actually sleeping, and
  `fail(string $error)` already exists specifically to simulate a
  `curl_exec() === false` connection failure. None of this needs new test
  scaffolding — the exact machinery this spec needs was already built for
  429 and has simply never been exercised for the connection/`5xx` path.

**Competitive grounding** (fresh search this run, "AWS SDK Stripe SDK
automatic retry connection timeout errors idempotent exponential backoff
jitter best practice"):

- AWS's own Builders' Library guide, *"Timeouts, retries, and backoff with
  jitter,"* is the canonical reference for this exact shape: retry
  transient failures (timeouts, connection resets, `5xx`) with
  *exponential* backoff, add *jitter* so a fleet of callers doesn't retry
  in lockstep against the same server, and always cap both the backoff
  ceiling and the retry count rather than retrying indefinitely.
- AWS SDKs' documented "standard" retry mode follows the same shape:
  exponential backoff with jitter, shorter delays specifically for
  transient/network-class errors, and a hard cap on attempts.
- This SDK has no token-bucket/retry-budget concept to borrow (that's a
  fleet-wide AWS SDK concern, not relevant to one caller making one
  request) — the applicable part of the pattern is purely "which failures
  to retry, and how to space the attempts," which is what this spec
  adopts.
- No dependency needed, same as the 429 spec's own conclusion: jitter is
  one `random_int()` call: `php` ships this in core.

## What ships

### `post()` also retries `TaxLaneConnectionException` and a `5xx` `TaxLaneApiException`, with its own small capped-backoff-with-jitter budget

```php
private const MAX_RETRIES = 1; // unchanged: 429 budget, Retry-After-driven
private const MAX_RETRY_WAIT_SECONDS = 5; // unchanged: 429 cap

private const MAX_TRANSIENT_RETRIES = 2; // connection/5xx budget: up to 3 attempts total
private const TRANSIENT_BACKOFF_BASE_SECONDS = 0.25; // doubles each attempt: 0.25s, 0.5s
private const TRANSIENT_BACKOFF_CAP_SECONDS = 2.0; // ceiling before jitter is added

private static function post(string $path, array $body, ?string $baseUrl): array
{
    $rateLimitAttempt = 0;
    $transientAttempt = 0;
    while (true) {
        try {
            return self::attempt($path, $body, $baseUrl);
        } catch (TaxLaneRateLimitException $e) {
            if ($rateLimitAttempt >= self::MAX_RETRIES) {
                throw $e;
            }
            $rateLimitAttempt++;
            $wait = min($e->getRetryAfter() ?? 1, self::MAX_RETRY_WAIT_SECONDS);
            usleep((int) ($wait * 1_000_000));
        } catch (TaxLaneConnectionException | TaxLaneApiException $e) {
            // A rate-limit 429 is already handled above (it's a
            // TaxLaneRateLimitException, a TaxLaneApiException subtype --
            // this branch only ever sees a TaxLaneConnectionException or a
            // *non*-429 TaxLaneApiException).
            $isTransient = $e instanceof TaxLaneConnectionException || $e->getCode() >= 500;
            if (!$isTransient || $transientAttempt >= self::MAX_TRANSIENT_RETRIES) {
                throw $e;
            }
            $transientAttempt++;
            $base = min(
                self::TRANSIENT_BACKOFF_BASE_SECONDS * (2 ** ($transientAttempt - 1)),
                self::TRANSIENT_BACKOFF_CAP_SECONDS
            );
            // Full jitter (AWS Builders' Library's recommended default):
            // a uniform random wait between 0 and $base, not a fixed delay
            // plus jitter -- avoids every caller hitting a flaky endpoint
            // at the same instant from retrying in lockstep.
            $wait = random_int(0, (int) ($base * 1_000_000)) / 1_000_000;
            usleep((int) ($wait * 1_000_000));
        }
    }
}
```

(Illustrative — the actual diff adds the second `catch` arm and the three
new constants to the existing loop; `attempt()` itself is unchanged, same
as the 429 spec's own framing.)

- **Only a `5xx` or a connection failure is treated as transient.** A
  `400`/`404`/any other `4xx` still throws immediately, unchanged — those
  are request-shape errors a retry can never fix (retrying a malformed
  `calculatePaye` call produces the identical 400 every time), the same
  reasoning the 429 spec used to scope itself to one status code.
- **A separate, smaller-grained backoff budget from the 429 path** — up
  to 2 retries (3 attempts total), not 1 — because unlike a 429 (which has
  an authoritative `Retry-After` telling the caller exactly how long the
  shared bucket needs), a transient connection blip or a cold-start `502`
  has no such signal; a slightly larger budget with short, capped,
  jittered waits is the standard mitigation per the AWS guidance above
  when there's no explicit wait-time from the server.
- **Backoff schedule: `0.25s, 0.5s`, each with full jitter, capped at
  `2s`.** Small enough that the worst-case added latency (both retries
  landing at the jittered max: `~2.5s`) stays well inside this SDK's
  already-established 30-second total cURL timeout per attempt, large
  enough to clear a genuinely transient blip rather than hammering a
  server that's still unhealthy a few milliseconds later.
- **The 429 path is untouched** — its own `Retry-After`-driven budget,
  wait calculation, and exception type stay exactly as
  `php-sdk-auto-retry-429.md` shipped them. This spec adds a second,
  independent retry dimension rather than folding the two together, since
  they have genuinely different wait semantics (authoritative header vs.
  no signal at all).
- **No new config surface, no new parameter** — same "no config, no auth"
  posture as the 429 spec and this SDK generally (`tax-lane#1889`). A
  caller who wants zero retrying of any kind still doesn't have an
  opt-out today (true before this spec too); that's an explicit non-goal
  below, not something this spec quietly changes.

### README

Extend the "Limits" section's paragraph (added by the 429 spec) with one
more sentence, and touch the "Timeouts" section (its current text,
"Not configurable... curl's own default is no timeout at all," stays
accurate and unchanged — this is additive):

> A `5xx` response or a dropped connection (DNS/TLS/timeout failure) is
> retried up to twice more, with a short capped-random backoff between
> attempts — if every attempt fails, `TaxLaneApiException` or
> `TaxLaneConnectionException` is thrown as before.

Cross-reference this from the existing `TaxLaneConnectionException`
paragraph in "Errors" (one sentence: "a `5xx` or connection failure is
retried up to twice automatically before this exception is thrown — see
Limits").

## Explicit non-goals (MVP cut line)

- **No retry on any `4xx` other than `429`.** A request-shape error
  (missing/invalid field) produces the identical error on every retry —
  retrying it only adds latency, never a different outcome.
- **No configurable retry count/backoff/opt-out.** Matches this SDK's
  standing "no config surface" posture (`tax-lane#1889`), same cut the
  429 spec took. A caller who needs to disable this entirely isn't served
  today — a real request for that is the signal to revisit, not
  pre-committed here.
- **No change to the 429 retry path's own budget, wait calculation, or
  exception type.** This spec is purely additive alongside it.
- **No change to the JS/Python SDKs.** Both share the same side-effect-
  free endpoints and the same argument applies — but that's a separate
  spec against `tax-lane`, out of scope for a run restricted to
  `taxlane-php` only (#314/#317).
- **No retry-count/backoff telemetry or logging hook.** A caller can't
  observe that a retry happened short of timing the call or inspecting
  `TaxLane::recorded()` in fake mode (which doesn't model this path at
  all, by design — fake mode bypasses the network entirely). Worth
  revisiting only if a real caller asks for retry visibility; not part of
  this pass.

## Where the implementation lands

Same convention as `taxlane-php#7`/`#13`/`#15`/`#32`/`#34`/`#37`/`#41`/
`#47`: this repo is a generated mirror of `quineworks/tax-lane`'s
`sdk-php/` directory, overwritten on every tagged release by that repo's
`sdk-php-publish` CI. The actual code change belongs in
`tax-lane:sdk-php/src/TaxLane.php` (plus the mirrored `README.md`),
tagged and synced down to this repo afterward. This doc is filed here
because `taxlane-php` is where this product's issues are triaged, not
because the code change happens here directly.

## Test cases (for whichever repo actually implements this)

- `CurlStub::fail(...)` once, then `respond(200, ...)` → `calculatePaye`
  returns the 200's data (not an exception); stubbed `usleep` called once
  with a value between `0` and `250_000` microseconds.
- `CurlStub::fail(...)` three times in a row → `TaxLaneConnectionException`
  is thrown after the third attempt (2 retries exhausted), not retried a
  4th time.
- `respond(502, ...)` then `respond(200, ...)` → returns the 200's data;
  same single-retry assertion as the connection-failure case above.
- `respond(500, ...)` three times → `TaxLaneApiException` with
  `getCode() === 500` thrown after the third attempt.
- `respond(400, ...)` as the first response → throws immediately, zero
  calls to `usleep` (regression guard — a request-shape error must never
  be retried).
- `respond(429, ...)` then `respond(500, ...)` → the 429 retries once per
  the existing budget, the 500 then retries per *this* spec's separate
  budget (proving the two retry dimensions compose rather than share a
  counter) — final result is whatever the *third* response is.
- Backoff values across repeated transient failures: first retry's
  `usleep` argument is in `[0, 250_000]` microseconds, second retry's is
  in `[0, 500_000]` — asserting the doubling schedule, not just "some
  wait happened."
- A successful (200) first attempt → zero calls to `usleep`, identical
  return value to today (regression guard, matches the 429 spec's own
  final test case).
