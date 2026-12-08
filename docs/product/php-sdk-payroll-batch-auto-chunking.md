# PHP SDK: transparently chunk `calculatePayrollBatch()` past the API's 1,000-employee cap

Status: spec, self-initiated (2026-12-07 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` and the repo's
open-issue/open-PR lists were both empty for `quineworks/taxlane-php` at
the start of this run (`gh issue list --state open` → `[]`, `gh pr list
--state all --limit 10` → most recent merged 2026-12-07T00:05Z, nothing
open).

Grounding: current `quineworks/taxlane-php` `main` (2026-12-07, tag
`v0.1.22`) — `src/TaxLane.php`'s `calculatePayrollBatch()`/`post()`/
`attempt()`, `tests/CurlStub.php`, this repo's own `docs/product/php-sdk-
retry-5xx-connection-errors.md` (the most recent precedent for a self-
initiated, non-finding-driven spec) — plus `tax-lane:backend/src/api-
lambda.ts` (read for grounding only, not edited by this run — same
mirror-repo convention every prior spec here has followed) confirming the
API's own hard cap: `if (employees.length > 1000) throw new
ValidationError("employees must contain at most 1000 items")`
(`backend/src/api-lambda.ts:157-158`), and `tax-lane:sdk/src/payroll.ts`
confirming the JS SDK wraps the same endpoint with no chunking either.

## The gap (fresh research, 2026-12-07)

`calculatePayrollBatch()` calculates PAYE for up to 1,000 employees in one
call — a real, concrete ceiling the API enforces server-side, not a
documentation nicety. Today, a caller whose `$employees` array has more
than 1,000 entries gets a flat `TaxLaneApiException` (400, "employees must
contain at most 1000 items") and has to notice the cap, implement their own
chunking loop, re-stitch `results` back into the original order, and
re-derive the existing `employees[i].`-prefixed error convention for their
own chunk indices — all before this SDK is usable for the exact payroll
systems most likely to need it.

**This is a real-world-sized gap, not a hypothetical one.** Nigerian
employers that plausibly integrate a payroll API directly rather than
using a dashboard — banks, telcos, FMCG distributors, oil & gas majors,
large state-government payrolls — routinely carry headcounts well past
1,000. A PHP-based HR/payroll system built for one of these (this SDK's
exact target audience, per `ext-curl`-only/shared-hosting/Laravel-Forge
framing in the README's own pitch) hits this wall on day one of
onboarding any sizeable client.

**Nothing in the product today closes this**, and the gap is shared
across every SDK, not just this one:

- The PHP SDK (`src/TaxLane.php`) passes `$input` straight to `post()`
  with zero batching logic.
- The JS SDK (`tax-lane:sdk/src/payroll.ts`) does the same — `post<PayrollBatchResult>('/v1/payroll/batch', { employees }, options)`,
  no chunking.
- The API itself (`tax-lane:backend/src/api-lambda.ts`) rejects the whole
  request outright past 1,000 items — chunking has to happen above it,
  it will never happen inside the Lambda.

This spec closes it for the PHP SDK only, same `taxlane-php`-only scope
this run is restricted to (#314/#317) — see "Explicit non-goals" for the
JS/Python SDK parity gap this leaves open.

**Competitive grounding** (fresh search this run, "API SDK automatic batch
chunking when exceeding server max batch size best practice client
library"): the consistent pattern across SDKs that wrap a batch-size-
capped endpoint is to split client-side by the server's own stated limit
and reassemble transparently, rather than surfacing the cap as the
caller's problem — the [Pinecone Python SDK's bulk-ingest
guide](https://sdk.pinecone.io/python/guides/bulk-ingest.html) describes
exactly this ("the SDK splits your input into batches of `batch_size`
items," bounded by the server's own request-size ceiling), and the [Glean
indexing SDK's batching docs](https://developers.glean.com/libraries/indexing-sdk/push/batching)
describe the same shape (a batch closes once it hits the server's
documented limit, handled inside the SDK, not left to the caller). Neither
is a payroll/tax API, but both document the same general client-library
responsibility this spec adopts: when a backend enforces a hard per-request
cap on a bulk operation, a good SDK absorbs that cap instead of exposing
it as a 400 the caller has to work around themselves.

## What ships

### `calculatePayrollBatch()` transparently chunks any `$employees` array longer than 1,000

```php
private const MAX_PAYROLL_BATCH_SIZE = 1000; // matches the API's own hard cap (tax-lane backend/src/api-lambda.ts)

public static function calculatePayrollBatch(array $input, ?string $baseUrl = null): array
{
    $employees = $input['employees'] ?? [];
    if (count($employees) <= self::MAX_PAYROLL_BATCH_SIZE) {
        return self::post('/v1/payroll/batch', $input, $baseUrl);
    }

    $results = [];
    $rateLimit = null;
    foreach (array_chunk($employees, self::MAX_PAYROLL_BATCH_SIZE, true) as $chunk) {
        $offset = (int) array_key_first($chunk);
        try {
            $response = self::post('/v1/payroll/batch', ['employees' => array_values($chunk)], $baseUrl);
        } catch (TaxLaneApiException $e) {
            throw self::reindexBatchError($e, $offset);
        }
        $results = array_merge($results, $response['data']['results']);
        $rateLimit = $response['rateLimit']; // last chunk's reading is the current one
    }
    return ['data' => ['results' => $results], 'rateLimit' => $rateLimit];
}
```

(Illustrative — `reindexBatchError()` rewrites a leading `employees[N].`
in the exception's message to reflect the original, pre-chunking index,
e.g. chunk 2's local `employees[3].` becomes the caller-visible
`employees[1003].`, preserving the existing `getCode()`/`getRetryAfter()`/
`getRateLimit()` on a freshly-constructed exception of the same class; a
`TaxLaneConnectionException` or a non-400 `TaxLaneApiException` passes
through unchanged, since neither carries an `employees[N].`-prefixed
message to begin with.)

- **Zero behavior change for the 99% case.** Any call with ≤1,000
  employees — every call made today — takes the exact same single-request
  path as before, byte-for-byte. This is purely additive, same posture as
  every prior SDK-only spec here (429 retry, 5xx retry, test fakes).
- **`results[i]` is still exactly what `calculatePaye($employees[i])`
  would return, in the same order** — the one invariant the README already
  documents for this method — regardless of how many chunks it took
  server-side. A caller with 2,500 employees sees one `results` array of
  2,500 entries; chunking is invisible from the outside.
- **All-or-nothing across the whole logical call, matching today's
  per-chunk behavior.** If any chunk 400s (one bad employee record
  anywhere in the full list), the whole `calculatePayrollBatch()` call
  throws — same "no partial-success mode" the README already states for
  a single ≤1,000 batch. This spec does not introduce a new partial-
  success mode; it just makes the all-or-nothing boundary span the full
  list instead of one chunk of it.
- **Error messages still point at the right index.** The API's own
  `employees[i].`-prefixed validation message is locally correct only
  within its own chunk (e.g. "employees[3].grossAnnualIncome is required"
  when employee #1003 overall is chunk 2's 4th item) — `reindexBatchError()`
  rewrites that index back to the caller's original array position before
  re-throwing, so a caller debugging a 2,500-employee batch doesn't have
  to know this SDK silently split it into three requests to find the
  actual bad record.
- **Sequential, not concurrent.** Each chunk is a normal `self::post()`
  call, in order, inheriting the existing 429/5xx/connection retry logic
  unchanged (each chunk gets its own independent retry budget, exactly as
  if it had been called directly). At the shared Gateway's 50 req/sec
  limit, even a 10,000-employee batch (10 chunks) completes in a handful
  of sequential round-trips; see "Explicit non-goals" for why concurrent
  chunking isn't part of this pass.
- **`rateLimit` reflects the last chunk's reading.** There's no single
  "the" rate-limit snapshot for a multi-request logical call — reporting
  the final chunk's `{limit, remaining, reset}` (the most current state by
  the time the method returns) matches how a caller would reason about it
  if they'd made the last request themselves.

### README

Update `calculatePayrollBatch`'s existing section (currently: "Calculates
PAYE for up to 1,000 employees in one request... An invalid item throws an
`employees[i].`-prefixed message; there's no partial-success mode.") with
one additional paragraph:

> **More than 1,000 employees?** Pass as many as you have — this SDK
> transparently splits anything over 1,000 into multiple sequential
> requests and stitches the results back into one `results` array in the
> original order. An invalid item's `employees[i].`-prefixed error index
> always refers to its position in your original array, not its position
> within whichever chunk this SDK sent it in.

## Explicit non-goals (MVP cut line)

- **No concurrent/parallel chunk requests.** A `curl_multi_*`-based
  concurrent-chunk path would cut wall-clock latency for very large
  batches, but adds real complexity (interleaved retry state across
  in-flight chunks, a second code path through `attempt()`) for a case
  (tens of thousands of employees in one call) this spec has no evidence
  is common. Sequential chunking already keeps worst-case latency
  reasonable at the API's actual rate limit; worth revisiting only if a
  real caller reports chunked-batch latency as a problem.
- **No configurable chunk size.** Hardcoded to the API's own cap (1,000)
  — same "no config surface" posture every prior spec here has kept
  (`tax-lane#1889`). There's no reason for a caller to want a smaller
  chunk than the server's own maximum.
- **No partial-success / "give me whatever succeeded" mode.** Explicitly
  out of scope — see "What ships" above. A caller who wants partial
  results on partial failure isn't served today (true before this spec
  too, for a single ≤1,000 batch); that's a bigger behavioral change than
  this pass takes on.
- **Does not touch the JS/Python SDKs.** Both share the identical gap
  (`sdk/src/payroll.ts` wraps the same capped endpoint with no chunking)
  — but both live in `tax-lane`, out of scope for a run restricted to
  `taxlane-php` only (#314/#317). Worth a parallel spec there.
- **Does not change the API's own 1,000-item cap.** That's a
  `tax-lane:backend` change, not an SDK one, and this spec's whole premise
  is absorbing the existing cap client-side rather than asking the backend
  to raise or remove it.

## Where the implementation lands

Same convention as every prior spec here (`taxlane-php#32`/`#34`/`#37`/
`#41`/`#47`/`#50`): this repo (`quineworks/taxlane-php`) is a generated
mirror of `quineworks/tax-lane`'s `sdk-php/` directory, overwritten on
every tagged release by that repo's `sdk-php-publish` CI. The actual code
change belongs in `tax-lane:sdk-php/src/TaxLane.php` (plus the mirrored
`README.md`), tagged and synced down to this repo afterward. This doc is
filed here because `taxlane-php` is where this product's issues are
triaged, not because the code change happens here directly.

## Test cases (for whichever repo actually implements this)

- `$employees` with exactly 1,000 items → single `CurlStub` call made
  (regression guard: the boundary is "more than 1,000," not "1,000 or
  more").
- `$employees` with 1,500 items → exactly two `CurlStub` calls made (1,000
  + 500); `results` has 1,500 entries in the original order, each matching
  what `calculatePaye()` would return for that employee.
- `$employees` with 2,500 items → exactly three calls (1,000 + 1,000 +
  500); same ordering/content assertion.
- The second chunk's stubbed response 400s with `"employees[3].
  grossAnnualIncome is required"` (chunk-local index 3, i.e. overall
  employee #1003 in a 2,500-employee call) → caught
  `TaxLaneApiException::getMessage()` reads `"employees[1003].
  grossAnnualIncome is required"` — the caller-visible index, not the
  chunk-local one.
- Same case, but the second chunk fails with a `TaxLaneConnectionException`
  (not an API 400) → propagates as-is, unmodified (no `employees[N].`
  prefix to rewrite).
- A chunked call's returned `rateLimit` equals the *last* chunk's
  `CurlStub`-stubbed rate-limit headers, not the first chunk's.
- `$employees` with 0 or 1 items → single call, unchanged from today
  (regression guard for the existing small-batch path).
- A 429 on the first chunk, retried successfully per the existing 429
  budget, followed by a clean second chunk → both chunks' results appear
  in `results`, and the existing per-chunk retry assertions
  (`usleepCalls()`) still pass — proving chunking composes with the
  existing retry loop rather than bypassing it.
