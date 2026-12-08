# PHP SDK: a `solveGrossFromNetPaye()` helper for "I know my take-home pay, what's my gross?"

Status: spec, self-initiated (2026-12-08 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` and this
repo's own open-issue/open-PR lists were both empty at the start of this
run (`gh issue list --repo quineworks/taxlane-php --state open` → `[]`,
`gh pr list --repo quineworks/taxlane-php --state open` → `[]`).

Grounding: current `quineworks/taxlane-php` `main` (2026-12-08, tag
`v0.1.75`) — `src/TaxLane.php`'s `calculatePaye()`/`post()`/`attempt()`
and `README.md`'s "Endpoints"/"Limits" sections — plus `quineworks/
tax-lane` (read for grounding only, not edited by this run, same
mirror-repo convention every prior spec here has followed:
`taxlane-php#32`/`#34`/`#37`/`#41`/`#47`/`#50`/`#53`/`#55`/`#57`/`#59`/
`#61`):

- `web/src/lib/tax/paye.ts`'s `solveGrossFromNet()` — the web app
  (taxlane.ng's own PAYE calculator) **already ships this exact
  capability**, bisecting against its own in-process `calculatePaye()`
  (shipped `tax-lane#128`/`#129`/`#131`, "Calculator PAYE: implement
  net-to-gross mode"). Confirmed the bisection logic, its constants
  (`MIN_WAGE_ANNUAL_THRESHOLD = 840_000`, `GROSS_SEARCH_CEILING =
  1_000_000_000_000`, `BISECTION_MAX_ITERATIONS = 60`,
  `BISECTION_TOLERANCE = 1`), and its documented non-monotonicity caveat
  at the minimum-wage-exemption cliff.
- `backend/src/api-lambda.ts`'s `payeInputFromRecord()`/`handlePaye()` —
  confirmed the public Developer API's `POST /v1/paye` has **no**
  reverse/net-mode input at all; it only ever accepts `grossAnnualIncome`
  forward. The web UI's net-to-gross mode is wired directly to the
  in-process `solveGrossFromNet()` function, never through the public
  API.
- `sdk/src/paye.ts` and `sdk-python/src/taxlane/paye.py` — confirmed
  neither the JS nor Python SDK exposes this either (same API gap, not a
  PHP-specific oversight — see "Explicit non-goals" for why this spec
  still only ships the PHP side).
- `gh search issues --owner quineworks "solveGrossFromNet"` / `"net to
  gross"` / `"reverse PAYE"` — confirmed no open or prior proposal to
  expose this via the Developer API or any SDK; `tax-lane#128`/`#129`/
  `#131` are web-UI-only and already closed/shipped.

## The gap (fresh research, 2026-12-08)

Every one of this SDK's 14 methods answers "given this gross income (or
transaction/turnover/disposal), what's the tax?" — strictly forward. But
the single most common real-world trigger for a PAYE calculation in
Nigeria isn't "I know my gross, what's my tax" — it's a salary
negotiation or job offer where the number on the table is a **take-home
(net) figure**, and the question is "what gross do I need to be offered
(or what gross do I need to pay this employee) to net them that amount?"
taxlane.ng's own web calculator already recognizes this well enough to
have shipped a dedicated net-to-gross mode (`tax-lane#128`) — but that
capability has never been reachable from the Developer API or any of its
three SDKs. A PHP consumer building their own payroll/offer-letter tool
against this SDK today has to either re-implement bisection against
`calculatePaye()` themselves (duplicating, and risking disagreeing with,
logic this product has already built, debugged, and shipped once) or
give up and only support gross-first inputs.

**Competitive grounding** (fresh search this run, "Nigeria payroll
calculator net to gross salary reverse PAYE calculator tool"): net-to-gross
is a standard, expected capability among this product's actual Nigerian
salary-calculator comparators, not a niche ask — [WTEC's salary
calculator](https://wtec.org.ng/salary-calculator/) explicitly works in
both directions (gross-to-net and target-net-to-gross); at least one other
public Nigerian calculator solves the reverse direction with a binary
search over `[target_net, target_net × 4]`, the same bisection family this
SDK's own sibling web app already uses; Workpay (a commercial Nigerian
payroll product) accepts either a net or a gross figure as the starting
point. A PHP SDK that only goes one direction is behind the market this
product itself already competes in, not just behind its own web app.

## What ships

### A new `TaxLane::solveGrossFromNetPaye()` composable helper (no API/endpoint change)

```php
/**
 * Finds the grossAnnualIncome that nets exactly $input['targetAnnualNet']
 * after PAYE, by bisecting against calculatePaye() itself -- never a
 * second, hand-derived inverse formula, so this can never disagree with
 * the forward calculation (same reasoning web/src/lib/tax/paye.ts's
 * solveGrossFromNet() already documents for itself).
 *
 * $input takes every relief field calculatePaye() accepts *except*
 * grossAnnualIncome (the value being solved for), plus the required
 * targetAnnualNet. secondaryAnnualIncome, if present, is held fixed and
 * added on top of the solved primary gross at every trial evaluation --
 * matching web/src/lib/tax/paye.ts's own ReliefInputs treatment.
 *
 * @param array{targetAnnualNet: float|int, secondaryAnnualIncome?: float|int, annualRentPaid?: float|int, terminationBenefit?: float|int, pensionContribution?: float|int, nhfContribution?: float|int, nhisContribution?: float|int, lifeAssurancePremiumContribution?: float|int} $input
 * @return array{data: array{grossAnnualIncome: float, result: TaxLanePayeResult}, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
 * @throws TaxLaneApiException|TaxLaneConnectionException from whichever underlying calculatePaye() call fails -- a solve in progress does not swallow a real error.
 */
public static function solveGrossFromNetPaye(array $input, ?string $baseUrl = null): array
{
    // Bisects using the same two-phase shape as web/src/lib/tax/paye.ts's
    // solveGrossFromNet(): check the MIN_WAGE_ANNUAL_THRESHOLD (840,000)
    // cliff first (net == gross, zero tax, below it); if the target is
    // reachable there, bisect [0, cliff] and prefer the lower-gross
    // solution (the cliff makes net non-monotonic just above it); only
    // search the full range as a fallback. Each evaluation is one live
    // self::calculatePaye() call -- see "Explicit non-goals" for the
    // network-cost tradeoff this implies.
}
```

- **One new SDK-only helper, zero API/backend changes.** Every evaluation
  inside the bisection is a normal `self::calculatePaye()` call (reusing
  `post()`/`attempt()` unchanged, including their existing 429/5xx/
  connection retry budgets) — exactly the "composable helper built from
  existing primitives" precedent `calculateMany()` already set, not a new
  REST endpoint.
- **Same constants and edge-case handling as the proven reference
  implementation.** `MIN_WAGE_ANNUAL_THRESHOLD = 840_000`,
  `GROSS_SEARCH_CEILING = 1_000_000_000_000`, `BISECTION_TOLERANCE = 1`
  (naira), capped iteration count — ported from `web/src/lib/tax/
  paye.ts`'s `solveGrossFromNet()`/`bisectGross()`/`netIncomeAt()`, not
  re-derived from scratch, so a PHP consumer and taxlane.ng's own web
  calculator agree on the same target net to the same ₦1 precision.
- **Return shape mirrors the reference implementation's own
  `{grossAnnualIncome, result}` pair**, wrapped in this SDK's usual
  `{data, rateLimit, requestId}` envelope. `result` is exactly what
  `calculatePaye(['grossAnnualIncome' => $solvedGross, ...reliefs])`
  itself returns — a consumer never has to re-derive it from the solved
  gross. `rateLimit`/`requestId` reflect the *last* underlying call's
  reading, same convention `calculatePayrollBatch()`'s chunking already
  established for a multi-request logical call.
- **A missing/negative/zero `targetAnnualNet` throws
  `\InvalidArgumentException` before any network call** — same
  client-side-validate-the-one-new-field posture `calculateMany()`'s
  `assertBatchable()` already takes, not a 400 round-tripped through the
  network for a programmer error this SDK can catch locally.
- **Honest about `fake()` mode.** `TaxLane::fake()`'s canned responses are
  static per method (not a function of the input), so a fake
  `calculatePaye` entry's `annualTax` is treated as a fixed constant
  across every gross value the bisection tries during a faked
  `solveGrossFromNetPaye()` call. `netIncomeAt(gross) = gross - constant`
  is still strictly increasing, so the bisection still converges to a
  deterministic answer — just not one that reflects real progressive-band
  tax behavior. That's sufficient for a consumer's own integration tests
  (does my code call this correctly and handle the returned shape?) but
  not for testing the solver's own tax-correctness, which is covered by
  `CurlStub`-level tests instead (see "Test cases").

### README

New subsection after `calculatePaye`'s existing one (model: the existing
"More than 1,000 employees?" callout `calculatePayrollBatch` already
carries):

> **Know the take-home figure, not the gross?** `solveGrossFromNetPaye()`
> finds the `grossAnnualIncome` that nets exactly your target after PAYE,
> by bisecting against `calculatePaye()` itself:
>
> ```php
> TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 5_000_000])['data'];
> // ['grossAnnualIncome' => 6027344.0, 'result' => [...same shape calculatePaye() returns...]]
> ```
>
> Each call makes several real requests to arrive at an answer (a
> sequential bisection search, typically a few dozen round-trips) — fine
> for a one-off lookup, but don't call this in a loop over many employees
> at once; see [Rate limits](#rate-limits).

One sentence added to the existing "Rate limits" section flagging this
cost explicitly, so it's discoverable from the one place a consumer
already checks before writing a tight loop against this SDK.

## Explicit non-goals (MVP cut line)

- **No new Developer API endpoint or `/v1/paye` reverse mode.** The
  architecturally cleaner fix is a server-side reverse mode (the backend
  already *has* a working `solveGrossFromNet()` — it just isn't wired to
  `POST /v1/paye`), which would cost the consumer one HTTP round-trip
  instead of several dozen. That's a `tax-lane:backend` change, out of
  scope for a run restricted to `taxlane-php` only (#314/#317) — worth a
  follow-up `tax-lane`-filed spec once this client-side version is proven
  out, same "worth a future tax-lane-filed spec" posture `php-sdk-global-
  base-url-config.md` already used for a different cross-SDK gap.
- **No automatic concurrency/batching for solving many employees' gross at
  once.** Each `solveGrossFromNetPaye()` call is inherently sequential
  (each bisection step depends on the previous result), and this pass
  doesn't attempt to run multiple *independent* solves concurrently either
  (unlike `calculateMany()`'s per-item concurrency) — there's no evidence
  yet that "gross-up N employees in one call" is a real need, versus this
  feature's actual trigger (a single salary negotiation/offer-letter
  lookup). Worth revisiting if a real caller hits this.
- **No client-side shortcut for the minimum-wage-exempt zone.** Below the
  840,000 cliff, net legitimately equals gross (zero tax), which is in
  principle answerable without any network call at all — but hardcoding
  that as a client-side special case risks silently drifting from the
  server's actual exemption rule if it ever changes. This pass always
  defers to a live `calculatePaye()` call rather than assuming the
  exemption client-side; an engineer implementing this may still choose
  to detect it cheaply (e.g., confirm via one live call that
  `netIncomeAt(840_000) == 840_000`, then shortcut only within that
  already-confirmed exempt range) as an optimization, not a requirement.
- **Does not touch the JS/Python SDKs or the Developer API itself** — see
  "What ships"/grounding above; both share the identical gap but live in
  `tax-lane`, out of scope for this run.

## Where the implementation lands

Same convention as every prior spec here: this repo (`quineworks/
taxlane-php`) is a generated mirror of `quineworks/tax-lane`'s
`sdk-php/` directory, overwritten on every tagged release by that repo's
`sdk-php-publish` CI. The actual code change belongs in
`tax-lane:sdk-php/src/TaxLane.php` (plus the mirrored `README.md`),
tagged and synced down to this repo afterward. This doc is filed here
because `taxlane-php` is where this product's issues are triaged, not
because the code change happens here directly.

## Test cases (for whichever repo actually implements this)

- `targetAnnualNet` below the minimum-wage cliff (e.g. `500_000`) →
  solved `grossAnnualIncome` equals `targetAnnualNet` exactly (net ==
  gross, zero tax, within `BISECTION_TOLERANCE`).
- `targetAnnualNet` comfortably above the cliff (e.g. `5_000_000`) →
  solved gross, fed back into `calculatePaye()`, nets within
  `BISECTION_TOLERANCE` (₦1) of the target; `result` matches exactly what
  a direct `calculatePaye()` call on the solved gross returns.
- `targetAnnualNet` with non-zero `annualRentPaid`/`pensionContribution`/
  etc. set → those reliefs are honored at every trial evaluation (solved
  gross is higher than the no-reliefs case for the same target, since
  reliefs reduce tax and thus require less gross to hit the same net).
- `targetAnnualNet` with `secondaryAnnualIncome` set → held fixed and
  added to the solved primary gross at every trial, matching
  `ReliefInputs`' treatment in `web/src/lib/tax/paye.ts`.
- `targetAnnualNet` of `0` → solved gross is `0`, zero or one
  `CurlStub` calls (matching `solveGrossFromNet()`'s own `target === 0`
  short-circuit).
- `targetAnnualNet` missing, negative, or non-numeric → throws
  `\InvalidArgumentException` with zero `CurlStub` calls made (client-side
  validated, no network round-trip for a programmer error).
- A `calculatePaye()` call mid-bisection throws `TaxLaneApiException`
  (e.g. a transient 400 the API shouldn't ever actually return for a
  numeric gross, but exercised via `CurlStub`) → propagates unmodified,
  the solve does not retry past what `post()`'s own retry budget already
  covers.
- `TaxLane::fake(['calculatePaye' => ['annualTax' => 500_000, ...]])` → a
  deterministic solved gross consistent with treating `annualTax` as
  constant (`target + 500_000`, within tolerance), zero real network
  calls, confirming the documented fake-mode behavior above.
- Compare this PHP implementation's solved gross against
  `web/src/lib/tax/paye.ts`'s `solveGrossFromNet()` for the same inputs
  across a spread of target-net values (0, at the cliff, just above the
  cliff, a high salary) — a cross-implementation parity check, not just
  an internal-consistency one.
