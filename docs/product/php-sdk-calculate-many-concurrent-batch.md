# PHP SDK: `calculateMany()` — bounded-concurrency client-side batching for any single-item calculator, with per-item partial-success results

Status: spec, self-initiated (2026-12-07 scheduled product loop, #314/#317,
this cycle scoped to `quineworks/taxlane-php`). Owner: `product`. Not tied
to a QA finding — `agent-product` and the repo's open-issue/open-PR lists
were both empty for `quineworks/taxlane-php` at the start of this run
(`gh issue list --repo quineworks/taxlane-php --state open` → `[]`, `gh pr
list --repo quineworks/taxlane-php --state all --limit 5` → most recent
merged 2026-12-07T01:14Z, nothing open).

Grounding: current `quineworks/taxlane-php` `main` (2026-12-07, HEAD
`6afe616`) — `src/TaxLane.php`'s `post()`/`attempt()`/`calculatePayrollBatch()`
(the existing single-request retry loop and the only existing batch-shaped
method), `tests/CurlStub.php` (shadows `curl_init`/`curl_exec`/
`curl_getinfo`/`curl_close`/`curl_setopt_array` only — no `curl_multi_*`
stubs exist yet), this repo's own `docs/product/php-sdk-retry-5xx-
connection-errors.md` and `php-sdk-payroll-batch-auto-chunking.md` (the two
most recent precedents for retry composition and batch-shaped work) —
plus `tax-lane:backend/src/api-rate-limit.ts` (read for grounding only, not
edited by this run — this repo is a generated mirror of `tax-lane`'s
`sdk-php/`, same convention as every prior spec here, `taxlane-php#7`/
`#13`/`#15`/`#32`/`#34`/`#37`/`#41`/`#47`/`#49`/`#53`).

## The gap (fresh competitive research, 2026-12-07)

Every one of this SDK's 14 endpoints takes exactly one record per call.
`calculatePayrollBatch()` is the sole exception, and only because the API
itself has a server-side `/v1/payroll/batch` endpoint for it — the other
13 calculators (`calculateVat`, `calculateWht`, `calculateStampDuty`,
`calculateCgt`, ...) have no batch endpoint on the API side at all. A
consumer who needs to, say, calculate VAT on 500 invoices or WHT on 300
vendor payments today has exactly one documented path: a `foreach` loop of
blocking, one-at-a-time `TaxLane::calculateVat($invoice)` calls — the
slowest possible shape, and the one most likely to trip the API's shared
`429` ceiling by issuing requests back-to-back as fast as PHP's own call
overhead allows.

- **`tax-lane:backend/src/api-rate-limit.ts`** confirms the Gateway's 50
  req/sec (100 burst) ceiling is a **global, not per-caller** counter
  (`LIMIT_PER_SECOND = 50`, one shared DynamoDB key per second across every
  consumer of the free, no-auth API) — this is the one fact that most
  shapes this spec's design below: a batching helper here isn't just
  optimizing *one* caller's throughput, it's sharing a ceiling with every
  other developer calling the same free API at the same moment, so a naive
  "fire everything at once" helper would be a bad citizen of a resource
  this SDK doesn't own.
- **WebSearch, "PHP SDK batch concurrent requests curl_multi API client
  bulk calculate best practice rate limit" (2026-12-07):** the consistent
  pattern across `curl_multi`-based PHP tooling (the `rolling-curl`
  library's own README, and multiple how-tos on `curl_multi_exec`) is a
  **fixed, capped concurrency ceiling with queued remainder** — rolling-
  curl's own stated default is 5 simultaneous requests specifically "to
  prevent the application from opening an excessive number of
  connections," with 5-20 cited as the commonly recommended range
  depending on the target API's own limits. Guzzle's promise-based `Pool`
  is the modern equivalent, but pulling in Guzzle would break this SDK's
  one differentiating property (zero Composer dependencies, `ext-curl`
  only) for a single method — `curl_multi_*` is part of core `ext-curl`,
  so the rolling-curl shape is achievable with no new dependency.
- **WebSearch, "Paystack PHP SDK Flutterwave PHP SDK batch bulk transfer
  helper concurrency" (2026-12-07):** neither of the two most-used
  Nigerian fintech PHP SDKs offers client-side concurrency help at all.
  Paystack and Flutterwave's bulk operations are both single server-side
  endpoints (`POST /transfer/bulk`, etc.) that take an array in one
  request — close to this SDK's own `calculatePayrollBatch()` shape, but
  neither offers anything for the far more common case of batching calls
  against an endpoint that has no server-side bulk variant. Community
  Paystack PHP packages explicitly punt this back to the caller ("you
  would likely need to build concurrency yourself with Guzzle pools or a
  queue"). A built-in, dependency-free, rate-limit-aware batching helper
  for the other 13 endpoints is a real, verified gap against this
  product's closest Nigerian comparators, not a hypothetical one.

## What ships

### `TaxLane::calculateMany(string $method, array $inputs, ?string $baseUrl = null): array`

```php
use TaxLane\TaxLane;

$results = TaxLane::calculateMany('calculateVat', [
    ['amount' => 100_000, 'mode' => 'exclusive'],
    ['amount' => -5, 'mode' => 'exclusive'], // invalid — isolated, doesn't abort the batch
    ['amount' => 250_000, 'mode' => 'inclusive'],
]);

$results[0]['data']['vat'];          // 7500
$results[1] instanceof \TaxLane\TaxLaneApiException; // true — getCode() === 400
$results[2]['data']['vat'];          // 32608.69...
```

- **`$method`** is the public method name as a string (`'calculateVat'`,
  not `'/v1/vat'`) — the same key space `TaxLane::fake()`'s `$responses`
  array already uses (`METHOD_BY_PATH`'s values), so fake-mode
  interoperability (below) needs no new lookup table. Any of the 13
  single-item `calculate*` methods is accepted; passing
  `'calculatePayrollBatch'` (already its own batch shape) or an unknown
  name throws `\InvalidArgumentException` immediately, before any network
  call — a clear, fail-fast signal rather than a confusing per-item
  failure.
- **`$inputs`** is a plain `list` of the same associative-array shape each
  single-item method already takes. **`$results`** is always the same
  length, in the same order: `$results[$i]` is either the success shape
  (`['data' => ..., 'rateLimit' => ...]`) or the actual
  `TaxLaneApiException`/`TaxLaneConnectionException` object that item's
  call would have thrown standalone — **never thrown out of
  `calculateMany()` itself**. This is a deliberate, named departure from
  `calculatePayrollBatch()`'s fail-fast "no partial-success mode": that
  method's items are one logical payroll run where a caller typically
  wants all-or-nothing, where `calculateMany()`'s items are independent
  business records (500 separate invoices, 300 separate vendor payments)
  where one bad row aborting the other 499 is almost never what a caller
  actually wants. A caller who does want all-or-nothing can trivially get
  it back: `foreach ($results as $r) { if ($r instanceof
  \TaxLane\TaxLaneApiException) throw $r; }`.
- **Bounded concurrency, not "fire them all at once."** Internally, items
  are dispatched via `curl_multi_*` in fixed-size waves of
  `self::BATCH_CONCURRENCY = 5` in flight at a time (the rolling-curl
  default this spec's research found, chosen over a larger number
  specifically because the ceiling it shares is global, not per-caller —
  see "The gap" above). Not configurable in this pass — see non-goals.
- **Reuses the exact existing retry decision table, batched per wave.**
  Each item that completes a wave with a `429` or a transient (`5xx`/
  connection) failure is queued into a "retry wave" rather than failed
  immediately, up to the exact same budgets `post()` already enforces
  today (`MAX_RETRIES`/`MAX_RETRY_WAIT_SECONDS` for `429`,
  `MAX_TRANSIENT_RETRIES`/`TRANSIENT_BACKOFF_*` for `5xx`/connection) — a
  deliberate simplification over fully independent per-item backoff
  timers (explicit non-goal below): once every item in a wave has either
  succeeded or failed terminally, `calculateMany()` sleeps once for
  whichever retryable item in that wave needs the *longest* wait (the
  same `usleep()`-based wait `post()` already does, just computed once per
  wave instead of once per item), then re-dispatches only the items still
  owed a retry as the next wave. A plain non-`429` `4xx` is never queued
  for retry, unchanged from `post()`'s own behavior — it becomes that
  item's terminal `TaxLaneApiException` result immediately.
- **Fake mode (`TaxLane::fake()`) bypasses the network and the wave loop
  entirely**, same as every other method: `calculateMany()` resolves each
  item through the exact same `resolveFake()` path `post()` already uses
  (sequentially, since there's no real I/O to overlap), so
  `TaxLane::recorded()` gets one entry per item, in order, same shape as
  today — a consumer's own test suite that already uses `fake()` for
  single-item calls needs zero new concepts to also fake a
  `calculateMany()` call.
- **Empty `$inputs` returns `[]`** immediately, no network call — the
  same "nothing to do" shortcut `calculatePayrollBatch()`'s own chunking
  takes for `count($employees) <= MAX_PAYROLL_BATCH_SIZE`.

Illustrative shape of the new private dispatch loop (not the literal
diff — `attempt()`'s `$ch` construction and its status/header→result
decision both get factored into small reusable helpers so this loop and
the existing single-request `attempt()` share them, rather than
duplicating the `curl_setopt_array()` options or the 429/5xx decision
table a second time):

```php
public static function calculateMany(string $method, array $inputs, ?string $baseUrl = null): array
{
    self::assertBatchable($method); // throws \InvalidArgumentException for calculatePayrollBatch/unknown names
    if ($inputs === []) {
        return [];
    }
    if (self::$fakeResponses !== null) {
        return array_map(
            fn (array $input) => self::resolveFakeOne($method, $input), // isolates resolveFake()'s throw per item
            $inputs
        );
    }

    $path = self::PATH_BY_METHOD[$method];
    $pending = array_map(
        fn (int $i, array $input) => new BatchItem($i, $input, rateLimitAttempt: 0, transientAttempt: 0),
        array_keys($inputs),
        $inputs
    );
    $results = [];

    while ($pending !== []) {
        $wave = array_splice($pending, 0, self::BATCH_CONCURRENCY);
        $completed = self::runWave($path, $wave, $baseUrl); // curl_multi_* internally
        $longestWait = 0.0;
        foreach ($completed as $item) {
            [$outcome, $wait] = self::classify($item); // reuses post()'s decision table
            if ($outcome === 'retry') {
                $pending[] = $item; // re-queued for the next wave
                $longestWait = max($longestWait, $wait);
            } else {
                $results[$item->index] = $outcome; // success shape or terminal exception
            }
        }
        if ($longestWait > 0.0) {
            usleep((int) ($longestWait * 1_000_000));
        }
    }

    ksort($results);
    return array_values($results);
}
```

### README

New subsection under "Testing" (or its own top-level section just before
it — final placement is an editorial call for whoever implements this, not
a product decision), covering: the signature, the partial-success
contract with a mixed-success/failure example, the "why not
`calculatePayrollBatch()`'s all-or-nothing shape" rationale in one
sentence, and one sentence on the fixed concurrency ceiling and why it
exists (the shared, not-per-caller rate limit) — cross-link from the
existing "Rate limits" section.

## Explicit non-goals (MVP cut line)

- **No configurable concurrency.** `BATCH_CONCURRENCY = 5` is fixed, not
  a parameter — matches this SDK's standing "no config surface" posture
  (`tax-lane#1889`), and a configurable knob is also the most likely way
  for a caller to accidentally turn this into the "bad citizen of a
  shared, global rate limit" outcome this spec's grounding warns against.
  A real request for a higher ceiling from a caller running large batches
  is the signal to revisit this as a fast-follow, not pre-committed here.
- **No fully independent per-item backoff timing.** Batching the wait to
  once-per-wave (the longest individual wait in that wave) is strictly
  less optimal than a true per-item timer, but is vastly simpler to
  implement correctly over `curl_multi_*`'s synchronous PHP API, and the
  cost only shows up on the already-rare retry path, never on the
  all-success common case.
- **No support for `calculatePayrollBatch` as `$method`.** It already has
  its own, differently-shaped (fail-fast, server-side) batch mechanism;
  mixing the two would need a decision about which failure model wins,
  which this spec deliberately avoids by rejecting the combination
  outright.
- **No cap on `count($inputs)`.** Unlike `calculatePayrollBatch()`'s
  1,000-employee API-enforced ceiling, there's no server-side limit this
  client-side helper needs to respect — a caller passing 10,000 items
  just takes proportionally longer, which is a performance characteristic
  to document, not a correctness limit to enforce.
- **No progress callback/streaming results.** A caller only gets
  `$results` once every item is done, same "no config surface" posture.
  Worth revisiting only if a real caller asks for incremental results on
  a very large batch.
- **No change to the JS/Python SDKs.** Both share the same side-effect-
  free endpoints and the same shared-rate-limit argument applies — but
  that's a separate spec against `tax-lane`, out of scope for a run
  restricted to `taxlane-php` only (#314/#317).

## Where the implementation lands

Same convention as every prior spec in this repo: `taxlane-php` is a
generated mirror of `quineworks/tax-lane`'s `sdk-php/` directory,
overwritten on every tagged release by that repo's `sdk-php-publish` CI.
The actual code change belongs in `tax-lane:sdk-php/src/TaxLane.php` (plus
the mirrored `README.md` and `tests/CurlStub.php`, which needs new
`curl_multi_init`/`curl_multi_add_handle`/`curl_multi_exec`/
`curl_multi_select`/`curl_multi_info_read`/`curl_multi_getcontent`/
`curl_multi_remove_handle`/`curl_multi_close` stubs added alongside its
existing single-handle ones — none exist yet, confirmed by grep against
current `tests/CurlStub.php`), tagged and synced down to this repo
afterward. This doc is filed here because `taxlane-php` is where this
product's issues are triaged, not because the code change happens here
directly.

## Test cases (for whichever repo actually implements this)

- Three inputs, all `respond(200, ...)` → `$results` has 3 entries, in
  original order, each the expected success shape.
- Three inputs where the second is stubbed `respond(400, ...)` →
  `$results[1]` is a `TaxLaneApiException` instance with `getCode() ===
  400`; `$results[0]` and `$results[2]` are still the success shape —
  proving isolation (one bad item doesn't null out or skip its
  neighbors).
- An input stubbed `respond(429, 'rate limited', ['Retry-After' =>
  '1'])` then `respond(200, ...)` on its retry → that item's final result
  is the 200's success shape; `usleepCalls()` records exactly one wait in
  the expected range — proving the existing 429 budget composes with
  wave-based batching.
- More than `BATCH_CONCURRENCY` (5) inputs queued, instrumented via a new
  `CurlStub::maxConcurrentHandles()` counter — asserts the number of
  simultaneously open multi-handles never exceeds 5, the actual
  correctness property this spec exists to guarantee.
- `calculateMany('calculatePayrollBatch', [...])` →
  `\InvalidArgumentException` thrown immediately, zero network calls.
- `calculateMany('notAMethod', [...])` → `\InvalidArgumentException`
  thrown immediately, zero network calls.
- `calculateMany('calculateVat', [])` → returns `[]`, zero network calls,
  zero `curl_multi_init` calls.
- `TaxLane::fake(['calculateVat' => ['net' => 100_000, 'vat' => 7_500,
  'gross' => 107_500]])` then `calculateMany('calculateVat', [$a, $b])` →
  both results are that canned shape, `TaxLane::recorded()` has 2 entries
  in order, zero real network calls.
- Every item exhausting its transient-retry budget (three consecutive
  `respond(500, ...)` per item) → that item's result is a
  `TaxLaneApiException` with `getCode() === 500`, same terminal shape
  `post()` already throws standalone for the identical stub sequence.
