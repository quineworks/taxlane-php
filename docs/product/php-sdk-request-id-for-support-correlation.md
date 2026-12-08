# PHP SDK: expose the API's request ID for support correlation

Status: spec, self-initiated (2026-12-07 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `gh issue list --label
agent-product --state open` and this repo's own open issue/PR lists were
both `[]` at the start of this run. Grounding: live response headers from
`https://api.taxlane.ng` (checked this run, not assumed) plus the current
`quineworks/taxlane-php` `main` (HEAD matches `tax-lane:sdk-php/` byte for
byte, confirmed via a read-only diff) — `src/TaxLane.php`'s
`resolveResponse()`/`attempt()`/`runWave()`, `TaxLaneApiException`,
`TaxLaneConnectionException`.

## The gap (fresh research, 2026-12-07)

A live check of every endpoint this SDK calls shows the API Gateway in
front of TaxLane's Lambda sets an `apigw-requestid` response header on
**every** response, success or error:

```
$ curl -s -D - -o /dev/null -X POST https://api.taxlane.ng/v1/paye \
    -H 'Content-Type: application/json' -d '{"grossAnnualIncome": 6000000}'
HTTP/2 200
...
x-ratelimit-limit: 50
x-ratelimit-remaining: 49
x-ratelimit-reset: 1796670247
apigw-requestid: IB1uHjZEoAMEJjw=

$ curl -s -D - -o /dev/null -X POST https://api.taxlane.ng/v1/paye \
    -H 'Content-Type: application/json' -d '{}'
HTTP/2 400
...
apigw-requestid: IB1vTjS8IAMEJaQ=
```

`src/TaxLane.php`'s `resolveResponse()` already captures the three
`X-RateLimit-*` headers off this exact same `$responseHeaders` map (both on
the 200 path and the throw-on-non-200 path) but never reads
`apigw-requestid` at all — it's silently discarded on every single call.
Confirmed this isn't already solved in either sibling SDK: a grep across
`tax-lane`'s `sdk/src/` (JS/TS) and `sdk-python/src/` for
`request[-_]?id`/`requestid` returns nothing in any of the three SDKs —
identical gap, not a PHP-specific oversight.

**Why this matters:** today, if a consumer's `calculatePaye()` call throws
or returns something unexpected and they want help from TaxLane (via the
`/developers` page, the GitHub issues this mirror's `composer.json`
`support.issues` already points at, or the dormant Ask TaxLane channel),
they have no way to give TaxLane a precise handle on *which* request to
look up server-side — only the input they sent and when, which isn't
enough to find one specific invocation in API Gateway/Lambda logs among
every other caller's traffic.

**Competitive grounding** (fresh web search this run):

- Stripe's own "Request IDs" documentation (docs.stripe.com/api/
  request_ids) states the ID is always present in a response's `Request-
  Id` header and that "providing the request identifier when you contact
  us about a specific request" is the documented way to speed up support
  resolution. Stripe's PHP SDK exposes this both on success
  (`$object->getLastResponse()->headers["Request-Id"]`) and on failure
  (`ApiErrorException::getRequestId()`, alongside `getHttpHeaders()`,
  `getHttpStatus()`) — the exact "expose it on both the success value and
  the thrown exception" shape this spec proposes.
- Flutterwave's current API documents an equivalent `X-Trace-Id` header
  for the identical purpose, in their own words: "If an issue occurs, you
  can provide this ID to our support team for faster troubleshooting."
- Both are transactional-payment APIs with far higher support-contact
  volume than this calculator API, but the underlying problem — "a caller
  needs a precise handle to hand support" — is identical regardless of
  request volume, and this SDK already has the raw header available for
  free (API Gateway sets it on every response unconditionally); the only
  gap is that nothing reads it.

## What ships

Thread the `apigw-requestid` header value through the same path
`rateLimit` already takes, end to end:

1. **`resolveResponse()`** reads `$responseHeaders['apigw-requestid'] ??
   null` once, alongside the existing `X-RateLimit-*` reads.
2. **Success shape** gains a third top-level key, additive next to the
   existing `data`/`rateLimit`:
   `['data' => ..., 'rateLimit' => ..., 'requestId' => ?string]`. No
   existing call site breaks — PHP array destructuring/access by key is
   unaffected by a new key appearing.
3. **`TaxLaneApiException`** gains a `getRequestId(): ?string` accessor,
   constructed the same way `getRateLimit()` already is (an extra
   constructor parameter, defaulting to `null` so no other `new
   TaxLaneApiException(...)` call site in this codebase needs to change
   unless it wants to pass the value through). `TaxLaneRateLimitException`
   inherits it unchanged, same as `getRateLimit()`.
4. **`calculateMany()`'s per-item results** (`runWave()`) already capture
   each item's own response headers independently (`$byHandle[$id]
   ['headers']`) — thread the same `apigw-requestid` read through there so
   a batched item's success shape and thrown exception both carry *that
   item's own* request ID, not the wave's or a neighbor's.
5. **`TaxLaneConnectionException`** does **not** gain this accessor — see
   non-goals below.

```php
// resolveResponse(), alongside the existing rate-limit parsing:
$requestId = $responseHeaders['apigw-requestid'] ?? null;

// success path:
return [
    'data' => is_array($decoded) ? $decoded : [],
    'rateLimit' => [...],
    'requestId' => $requestId,
];

// non-200 path:
throw $status === 429
    ? new TaxLaneRateLimitException($message, $status, $retryAfter, $rateLimit, $requestId)
    : new TaxLaneApiException($message, $status, $retryAfter, $rateLimit, $requestId);
```

### README

Add a new "Request ID" section immediately after the existing [Rate
limits](#rate-limits) section (same category: metadata parsed off
response headers, same place a reader already is after reading about
`rateLimit`), before [Limits](#limits):

> Every response also carries a `requestId` (parsed from the API
> Gateway's `apigw-requestid` header) — on success, as a third top-level
> key next to `data`/`rateLimit`; on an error, via
> `TaxLaneApiException::getRequestId()`. Include it when reporting an
> issue to TaxLane support so we can find your exact request in our logs:
>
> ```php
> use TaxLane\TaxLane;
> use TaxLane\TaxLaneApiException;
>
> try {
>     $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
>     $response['requestId']; // e.g. "IB1uHjZEoAMEJjw="
> } catch (TaxLaneApiException $e) {
>     $e->getRequestId(); // same shape, parsed off the error response
> }
> ```

## Explicit non-goals (MVP cut line)

- **No `getRequestId()` on `TaxLaneConnectionException`.** A connection
  exception is thrown specifically because no response (and therefore no
  headers) was ever received — there is nothing to parse, and adding a
  perpetually-`null` accessor there would invite a caller to assume it's
  simply often empty rather than structurally never populated. Matches
  this SDK's own existing precedent: `getRateLimit()` isn't defined on
  `TaxLaneConnectionException` either, for the identical reason.
- **No change to the JS/Python SDKs.** Confirmed above both have the
  identical gap (header exists live, neither SDK reads it), but fixing it
  there is a separate spec filed against `tax-lane` directly, out of scope
  for this PHP-only run.
- **No retry/backoff behavior keyed off request ID** — this is purely an
  observability/support-correlation addition, not a functional change to
  any existing retry decision (`classifyRetry()`, `post()`'s loop) or
  `calculateMany()`'s partial-success contract.
- **No change to `TaxLane::fake()`'s shape by default.** A faked response
  has no real HTTP response to parse a request ID from, so
  `resolveFake()`'s synthesized shape gets `'requestId' => null` unless
  the response array already supplies one explicitly — same "full shape
  used verbatim if already present" escape hatch `rateLimit` already has
  in `resolveFake()` today, extended to the new key rather than given a
  separate mechanism.
- **No new config surface.** This is header parsing, not a setting — no
  new static setter, no opt-out. Every response already exposes
  `rateLimit` unconditionally; `requestId` follows the identical,
  no-opt-out precedent.

## Where the implementation lands

Same convention as every prior spec in this repo: `quineworks/taxlane-php`
is a generated mirror of `quineworks/tax-lane`'s `sdk-php/` directory,
overwritten on every tagged release by that repo's `sdk-php-publish` CI.
The actual code change belongs in `tax-lane:sdk-php/src/TaxLane.php` (plus
`TaxLaneApiException.php`'s constructor) and the mirrored `README.md`'s
new "Request ID" section, tagged and synced down to this repo afterward.
This doc is filed here because `taxlane-php` is where this product's
issues are triaged, not because the code change happens here directly —
same pattern as `taxlane-php#7`/`#13`/`#15`/`#32`/`#34`/`#37`/`#41`/`#49`/
`#53`/`#55`/`#57`.

## Test cases (for whichever repo actually implements this)

- A 200 response with `apigw-requestid: abc123` set → `$response
  ['requestId'] === 'abc123'`.
- A 200 response **without** that header (hypothetical — live-confirmed
  always present today, but the SDK shouldn't assume a header a different
  API Gateway configuration could theoretically omit) → `$response
  ['requestId'] === null`, no warning/error.
- A 400 response with `apigw-requestid` set → the thrown
  `TaxLaneApiException::getRequestId()` returns that same value.
- A 429 response with `apigw-requestid` set → the thrown
  `TaxLaneRateLimitException::getRequestId()` (inherited) returns that
  value, alongside its existing `getRetryAfter()`/`getRateLimit()`.
- A `TaxLaneConnectionException` (simulated `curl_exec()` failure) has no
  `getRequestId()` method at all (regression: compile-time, not a runtime
  null — confirms the non-goal above is actually enforced, not just
  documented).
- `calculateMany()` with two items in one wave, each stubbed with a
  **different** `apigw-requestid` header → `$results[0]`'s/`$results[1]`'s
  `requestId` (or thrown exception's `getRequestId()`) each matches their
  *own* stubbed header, not swapped or collapsed to one shared value.
- `calculatePayrollBatch()`'s auto-chunked path (>1,000 employees) with
  each chunk stubbed a different `apigw-requestid` → the combined
  response's top-level `requestId` is the **last** chunk's value, same
  "last chunk's reading is the current one" convention `rateLimit` already
  documents for this exact method.
- `TaxLane::fake(['calculatePaye' => ['payeTax' => 1]])` (no explicit
  `requestId` key) → `$response['requestId'] === null`. `TaxLane::fake(['calculatePaye' => ['data' => [...], 'rateLimit' => [...], 'requestId' => 'test-123']])` (full shape supplied) → `$response['requestId'] === 'test-123'`, verbatim.
