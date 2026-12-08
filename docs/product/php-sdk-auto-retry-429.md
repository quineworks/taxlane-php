# PHP SDK: automatically retry a 429 (shared Gateway rate limit), bounded by `Retry-After`

Status: spec, self-initiated (2026-12-06 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` was empty for
`quineworks/taxlane-php` at the start of this run (`gh issue list --label
agent-product --state open` → `[]`, only `#10` open and it's CEO-only).
Grounding: current `quineworks/taxlane-php` `main` (2026-12-06, HEAD
`7a50ff2`) — `src/TaxLane.php`'s `post()`, `src/TaxLaneRateLimitException.php`,
`tests/CurlStub.php`, `tests/TaxLaneTest.php`, and this repo's own README
"Limits"/"Rate limits" sections — plus `tax-lane:docs/product/
developer-api-php-sdk.md` and `tax-lane#1884`/`#1885`/`#1889` (read for
grounding only, not edited by this run — this repo is a generated mirror of
`tax-lane`'s `sdk-php/`, same convention as taxlane-php#7/#13/#15/#32/#34/
#37).

## The gap (fresh research, 2026-12-06)

This SDK's original MVP spec (`developer-api-php-sdk.md`, 2026-09-08)
explicitly cut retries: *"No retries/backoff/timeout configuration surface
... the API has neither rate-limit tiers nor auth to work around."* That
reasoning was correct **at the time it was written** — the shared Gateway
rate limit (`tax-lane#1884`, 50 req/s / 100 burst) didn't exist yet; it
shipped five days later (`tax-lane#1884`/`#1885`/`#1889`, 2026-09-13). The
non-goal was never revisited against that new fact. Today:

- `TaxLaneRateLimitException` already exists specifically to let a caller
  special-case a 429, and already carries `getRetryAfter()` — the SDK
  clearly expects callers to need to wait and retry. It just makes every
  caller write that loop themselves.
- The README's own "Limits" section argues *against* retrying: *"this SDK
  does no client-side retry/backoff, since there's no rate limit to work
  around on a per-caller basis"* — i.e. the limit is shared across every
  caller globally, not a per-key quota, so (the argument goes) waiting out
  *your own* 429 doesn't really mean anything. This reasoning is backwards
  for exactly the reason shared rate limits exist: a 429 on a *shared*
  bucket is a congestion signal meant to make every caller back off
  together, not a personal quota to "wait out" — `Retry-After` is the
  server telling every caller exactly how long the standard practice
  (self-throttle, then retry) takes to clear. A caller who gets a 429 and
  immediately retries without waiting is the thing that keeps the bucket
  saturated for everyone else; one that retries blind-without-reading
  `Retry-After` is no better. The SDK already parses the exact header that
  makes a *correct* retry trivial and then throws it at the caller instead
  of using it.
- **Every endpoint this SDK calls is a pure, stateless calculation with no
  side effects** (`POST /v1/paye`, `/v1/vat`, etc. — same input always
  produces the same output, nothing is written/charged/created). This is
  the one property that makes blanket automatic retries *safe by default*
  here in a way they structurally are not for the payment-API SDKs this
  product's own prior specs used as comparables: Flutterwave's official
  idempotency docs require a caller-supplied `X-Idempotency-Key` on every
  `POST` specifically because a naive retry of a payment/transfer call
  risks double-charging; this API has nothing analogous to double-charge.
  There is no idempotency problem to design around — retrying a `calculatePaye`
  call is always exactly as safe as calling it once.

**Competitive grounding** (fresh search this run, "PHP API client SDK
automatic retry 429 exponential backoff Retry-After best practice" and
"Flutterwave Paystack PHP SDK retry idempotency"):

- Flutterwave's own idempotency docs (`developer.flutterwave.com/docs/
  idempotency`) describe `Retry-After`-aware retrying as the expected
  client behavior for a 429, gated behind an idempotency key specifically
  *because* their endpoints mutate state — this SDK's endpoints don't, so
  it can skip the idempotency-key machinery entirely and still retry
  safely.
- A community Flutterwave v4 PHP package (`gowelle/flutterwave-php`) ships
  a configurable `max_retries` (default 3) as a first-class SDK feature,
  not something every integrator re-implements.
- Among general-purpose PHP HTTP/retry packages surveyed this run
  (`zeridion/flare`, `mingalevme/retryable-psr-http-client`, a Paymos SDK
  retry policy), the consistent pattern for *which* failures to retry is:
  429 always, honoring `Retry-After` when present and falling back to
  bounded exponential backoff when it's absent, capped at a small fixed
  number of attempts.
- None of these need this SDK to add a dependency — the pattern is a
  bounded retry loop around the existing `curl_*` call in `post()`, not a
  new package.

## What ships

### `post()` retries once on a 429, honoring `Retry-After`, then gives up

```php
private const MAX_RETRIES = 1; // 1 retry => at most 2 attempts total
private const MAX_RETRY_WAIT_SECONDS = 5; // cap even if Retry-After asks for longer

private static function post(string $path, array $body, ?string $baseUrl): array
{
    $attempt = 0;
    while (true) {
        try {
            return self::attempt($path, $body, $baseUrl); // today's post() body, factored out unchanged
        } catch (TaxLaneRateLimitException $e) {
            if ($attempt >= self::MAX_RETRIES) {
                throw $e;
            }
            $attempt++;
            $wait = min($e->getRetryAfter() ?? 1, self::MAX_RETRY_WAIT_SECONDS);
            usleep($wait * 1_000_000);
        }
    }
}
```

(Illustrative — the actual diff factors today's `post()` body into a
private `attempt()` method unchanged, then wraps it in the loop above. No
other behavior inside `attempt()` changes.)

- **Only a 429 is retried.** A plain 400/404/5xx or
  `TaxLaneConnectionException` still throws immediately, unchanged — this
  spec deliberately doesn't extend to 5xx/network-error retries in the
  same pass (see "Explicit non-goals" below); 429 is the one case this
  SDK's own exception hierarchy already specifically singles out and the
  one with an authoritative `Retry-After` to act on.
- **At most one retry (two attempts total).** Enough to absorb a
  momentary burst against the 100-request burst ceiling without turning a
  single call into an unbounded loop or materially changing worst-case
  latency expectations — a caller doing their own batch-level throttling
  on top (e.g. spacing out a large loop of `calculatePaye` calls) is still
  the right tool for sustained high volume, same as today.
- **Wait time is `min(Retry-After, 5)` seconds**, defaulting to 1 second
  if the header is somehow absent on a 429 (shouldn't happen per
  `tax-lane#1884`'s "only the Lambda's own 429 sets this" comment, kept
  as a defensive floor rather than asserting it's always present, same
  posture `post()` already takes for the rate-limit headers). The 5-second
  cap exists so a pathological/misconfigured `Retry-After` value can't
  block the calling process indefinitely — this SDK already enforces a
  30-second total cURL timeout per request elsewhere for the same "don't
  hang the calling process forever" reason.
- **No new config surface, no new parameter.** Matches this SDK's
  existing "no config, no auth" posture — a caller who genuinely wants to
  disable retrying entirely (e.g. a strict-latency caller) can still catch
  `TaxLaneRateLimitException` today for first-attempt behavior; this
  change doesn't remove that, it only means the *exception itself* now
  reflects "both attempts were rate-limited" rather than "the first
  attempt was."

### README

Update the "Limits" section (the current "this SDK does no client-side
retry/backoff" sentence is being superseded, not just supplemented) and
add one short paragraph:

> The underlying API is limited to 50 requests/second (100 burst) at the
> shared Gateway level to keep the service available for everyone. Every
> calculator endpoint is a pure, side-effect-free calculation, so this SDK
> automatically retries once on a `429`, waiting however long the
> response's `Retry-After` header says (capped at 5 seconds) before
> retrying — if the second attempt is also rate-limited,
> `TaxLaneRateLimitException` is thrown as before. Any other error status
> (including a `5xx`) still throws on the first attempt, unchanged.

Cross-reference this from the existing `TaxLaneRateLimitException` example
in "Errors" (one sentence: "a 429 is retried once automatically before
this exception is thrown — see Limits").

## Explicit non-goals (MVP cut line)

- **No retry on `5xx` or `TaxLaneConnectionException` (network failure)
  in this pass.** Both are plausibly also safe to retry given the same
  no-side-effects property, and the comparables researched this run
  (Zeridion, Paymos) do retry transient 5xx/network errors too — but this
  spec deliberately scopes to the one case (429) this SDK's own exception
  hierarchy already names and that has an authoritative wait-time signal
  (`Retry-After`) to act on, rather than guessing a backoff schedule for
  failure modes with no such signal. A real second occurrence of
  transient 5xx/connection flakiness in the wild is the concrete signal to
  revisit that as a fast-follow, not pre-committed here.
- **No configurable retry count/backoff, no opt-out parameter.** Matches
  this SDK's standing "no config surface" posture (`tax-lane#1889`); a
  single fixed, small retry budget is the whole feature.
- **No change to the JS/Python SDKs.** Both share the same "no retry" MVP
  decision and the same side-effect-free endpoints, so the same argument
  applies there too — but that's a separate spec against `tax-lane`, out
  of scope for a run restricted to `taxlane-php` only (#314/#317).
- **No change to `calculatePayrollBatch`'s internal behavior beyond what
  the shared `post()` change already gives it for free** — it already
  calls `post()` once per batch request (not once per employee), so it
  gets the same single-retry-on-429 behavior with no special-casing
  needed.

## Where the implementation lands

Same convention as `taxlane-php#7`/`#13`/`#15`/`#32`/`#34`/`#37`: this repo
is a generated mirror of `quineworks/tax-lane`'s `sdk-php/` directory,
overwritten on every tagged release by that repo's `sdk-php-publish` CI.
The actual code change belongs in `tax-lane:sdk-php/src/TaxLane.php` (plus
the mirrored `README.md`), tagged and synced down to this repo afterward.
This doc is filed here because `taxlane-php` is where this product's
issues are triaged, not because the code change happens here directly.

## Test cases (for whichever repo actually implements this)

- `CurlStub` needs to support a **sequence** of queued responses (today it
  holds a single `self::$response`) so a test can simulate "429 then 200"
  across the two attempts `post()` now makes — extend `CurlStub::respond()`
  to push onto a queue (or add a `CurlStub::queue(...$responses)` helper),
  consumed one-per-call, with the last entry repeating once exhausted (so
  existing single-`respond()` tests keep working unchanged).
- `CurlStub` (or a sibling stub in the same `TaxLane` namespace, same
  function-shadowing technique the class docblock already documents for
  `curl_*`) needs to shadow `usleep()` so retry tests don't actually
  sleep — assert it was *called* with the expected microsecond value
  instead of actually waiting.
- A 429 (with `Retry-After: 2`) followed by a 200 → `calculatePaye`
  returns the 200's data (not an exception), and the stubbed `usleep` was
  called once with `2_000_000`.
- Two consecutive 429s → `TaxLaneRateLimitException` is thrown after the
  second attempt (not retried a second time), `getRetryAfter()`/
  `getRateLimit()` reflect the *second* response's headers.
- A 429 with `Retry-After` set to `30` → stubbed `usleep` is called with
  the capped `5_000_000`, not `30_000_000`.
- A 429 followed by a 500 → the 500 throws immediately as
  `TaxLaneApiException` (not retried again, proving the retry loop only
  special-cases `TaxLaneRateLimitException`, not any thrown exception).
- A plain 500 or 400 as the *first* response → throws immediately, zero
  calls to `usleep` (regression check — this spec must not add latency to
  the non-429 error paths).
- A successful (200) first attempt → identical behavior/return value to
  today, zero calls to `usleep` (regression check for the common case).
