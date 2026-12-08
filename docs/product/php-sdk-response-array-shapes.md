# PHP SDK: precise PHPStan/Psalm `array{...}` shapes for every method's `data`, not just `array<string, mixed>`

Status: spec, self-initiated (2026-12-06 scheduled product loop, #314/
#317, this cycle scoped to `quineworks/taxlane-php`). Owner: `product`.
Not tied to a QA finding — `agent-product` was empty for
`quineworks/taxlane-php` at dispatch time (`gh issue list --repo
quineworks/taxlane-php --label agent-product --state open` → `[]`; the
repo itself is clean, 0 open issues / 0 open PRs). Grounding: current
`quineworks/taxlane-php` `main` (2026-12-06, HEAD `0c8edd6`) —
`src/TaxLane.php`'s 14 method docblocks and `phpstan.neon.dist` (`level:
6`) — plus `tax-lane:docs/product/php-sdk-request-enum-constants.md` (the
prior "Typed constants" spec this one extends the same ergonomics
argument to, read for grounding only, not edited by this run, same
mirror-repo convention as every prior spec here).

## The gap, verified against current source

Every one of this SDK's 14 methods already documents `data`'s top-level
keys in English prose inside its PHPDoc block (e.g. `calculatePaye`'s:
*"`data` has `taxableIncome`, `payeTax`, `annualTax`, `monthlyTax`, a
`reliefs` breakdown, and a `bandBreakdown` array"*), but the **typed**
`@return` annotation right above that prose still falls back to the
fully generic shape:

```php
@return array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}}
```

`rateLimit`'s shape is precise (`array{limit: int, remaining: int, reset:
int}`) — it's `data` that's typed as an opaque bag of `string => mixed`
on every single method, despite the surrounding prose already naming
every key. A caller on PHPStan level 6 (this repo's own configured
level) or using PhpStorm's native PHPDoc-driven inspection gets zero
autocomplete and zero "did you typo this key" protection on
`$response['data']['taxableIncome']` — only on the request side, since
`tax-lane#3531`'s backed-enum work (shipped, this repo's "Typed
constants" README section) already solved exactly this problem for
request fields. The response side is the one half of the same
ergonomics problem left unsolved.

This is not a hypothetical gap: the class's own docblock already states
*"Each method's docblock documents `data`'s top-level keys, sourced from
developersContent.tsx's `*_RESPONSE` examples"* — meaning the per-key
names are already known, researched, and written down by hand for every
method. The only thing missing is encoding that same information as a
PHPDoc type instead of a sentence, which is the kind of mechanical
tightening PHP's own tooling ecosystem is built to consume.

## Competitive grounding (fresh search this run)

Searched "PHP SDK PHPDoc array shape IDE autocomplete API response
associative array PHPStan generic array type" this run:

- PHPStan's own docs (`phpstan.org/writing-php-code/phpdoc-types`)
  document `array{key: Type, ...}` "array shape" syntax specifically for
  this case — an array with a known, fixed set of string keys, each with
  its own type, as opposed to `array<string, mixed>` which PHPStan's own
  guidance reserves for when "specific keys aren't predicted or known."
  This SDK's keys are always predicted and known (the prose docblocks
  already name every one) — `array<string, mixed>` is the wrong tool for
  a shape this SDK already documents precisely elsewhere.
- PhpStorm's PHP type-checking docs confirm the IDE reads these
  annotations for completion: it parses the key-value structure declared
  in a PHPDoc block and offers key-by-key autocomplete as you type
  `$response['data']['`. This is the exact IDE-ergonomics payoff the
  "Typed constants" enum spec already shipped for request fields,
  available on the response side for free once the annotation exists —
  no new runtime code, no new class, no new Composer dependency.
- PHPStan supports `@phpstan-type`/`@phpstan-import-type` aliases
  specifically so a repeated shape (e.g. this SDK's PAYE result, which
  appears standalone from `calculatePaye`, nested once per row inside
  `calculatePayrollBatch`'s `results`, and nested again, read-only,
  inside `calculateEmployerCost`'s `employeePaye`) is written once and
  reused, instead of copy-pasted three times and drifting.
- This is a strict superset of what the SDK already committed to for
  requests: the enum spec's own stated reasoning for *why* typed request
  constants were worth shipping (*"IDE autocomplete and typo-proofing...
  purely additive, the raw string form still works unchanged"*) applies
  identically to response shapes — the only difference is *which* side
  of the wire gets the annotation, and PHPDoc-only annotations carry zero
  runtime behavior change, so the "purely additive" framing holds even
  more cleanly here than it did for enums (no new `Enums\*` class, no new
  file at all).

## What ships

### Every method's `@return` gets a precise `data` shape

Illustrative, for `calculatePaye` (today's generic shape commented out
for contrast):

```php
/**
 * @param array<string, mixed> $input ...
 * // @return array{data: array<string, mixed>, rateLimit: ...}   <- today
 * @return array{
 *     data: array{
 *         taxableIncome: int|float,
 *         payeTax: int|float,
 *         annualTax: int|float,
 *         monthlyTax: int|float,
 *         reliefs: array{
 *             rentRelief: int|float,
 *             pensionRelief: int|float,
 *             nhfRelief: int|float,
 *             nhisRelief: int|float,
 *             lifeAssurancePremiumRelief: int|float,
 *             minimumWageExempt: bool,
 *             taxableTerminationBenefit: int|float,
 *         },
 *         bandBreakdown: list<array{from: int|float, to: int|float, rate: float, taxInBand: int|float}>,
 *     },
 *     rateLimit: array{limit: int, remaining: int, reset: int},
 * }
 * @throws TaxLaneApiException on a non-200 response.
 */
public static function calculatePaye(array $input, ?string $baseUrl = null): array
```

Apply the same shape to `calculatePayrollBatch`'s `results: list<...>`
(each element is exactly `calculatePaye`'s `data` shape — share it via a
`@phpstan-type TaxLanePayeResult array{...}` alias declared once on the
class and referenced from both methods with `@phpstan-import-type`, per
PHPStan's own documented pattern for exactly this "same shape, multiple
call sites" case) and to `calculateEmployerCost`'s nested `employeePaye`
key (same alias again).

**Typing rule for every field** (since this is the one genuinely
field-by-field decision an implementer has to make per method, not a
domain fact to assert from this doc):

- Any field that is a currency amount, rate-derived amount, or anything
  else reachable by a percentage multiplication/division in the
  underlying calculator is `int|float`, never bare `int` — this SDK's
  own README already shows a non-whole-number example output
  (`calculatePresumptive`'s `monthlySetAside => 16666.666666666668`), so
  a bare `int` would already be wrong today for at least one existing
  field; `json_decode` with `assoc: true` hands back a PHP `float` for
  any JSON number with a fractional part and an `int` otherwise, and
  which one a given field happens to be is a property of the specific
  input, not the field — `int|float` is the only honest type.
- A field that is a pure rate/ratio always expressible as a fraction
  (e.g. `rate`, `effectiveRate`, `dutyRate`) is `float` — these are
  division results; not using `int|float` here is fine since a rate is
  never meaningfully a whole number in this domain, but double-check the
  specific field against its calculator before narrowing (see "verify
  against" below).
- A field that is domain-guaranteed to be a count/ordinal with no
  fractional meaning (e.g. `pensionContribution`'s `projection[].year`)
  is plain `int`.
- A boolean flag (`exempt`, `belowFloor`, `minimumWageExempt`,
  `isProfessionalServices`, ...) is `bool`.
- A field holding an enum-like string the response echoes back
  unchanged (`instrumentType`, `band`, `transactionType`, `mode`) is
  `string` (the response always carries the raw string form, even when
  the caller passed one of this SDK's `TaxLane\Enums\*` cases on the
  request side — the enums are a request-side ergonomic only, per the
  existing "Typed constants" spec, so nothing changes here).
- A key that's conditionally present (`calculateCit`'s `standardRate`/
  `developmentLevy`, `calculateCgt`'s `exemptReason`/
  `vaWithholdingEstimate`, `calculateStampDuty`'s `rate` which is
  specifically documented as nullable for fixed-fee instrument types)
  gets PHPStan's optional-key `?` suffix (`standardRate?: array{...}`)
  or a `|null` union, matching which of the two the README/current
  behavior actually does (absent key vs. present-but-null) — verify
  per-field against the real response, don't guess.
- **Verify every field's exact type against the matching calculator in
  `tax-lane:web/src/lib/tax/*.ts`** (the actual computation source this
  SDK's docblocks already cite as sourced from) **before writing its
  shape** — this doc deliberately doesn't assert a specific type for
  every one of the ~80 total fields across 14 methods, since that's a
  mechanical verification pass against real source, not a product
  decision; the rules above are what to apply once verified, not a
  substitute for checking.

### PHPStan config: no `level` change needed

`phpstan.neon.dist` stays at `level: 6` — array shapes are validated at
every PHPStan level once annotated (shape-conformance checking isn't
gated behind a specific level the way e.g. strict mixed-type rules are);
this spec tightens annotations, not the analysis level.

### README: no visible change needed

Unlike the enum spec, this ships with **zero README changes** — nothing
about a method's public behavior, example output, or call site changes.
This is intentionally invisible at the README/prose level; it only shows
up in an IDE's autocomplete popup and in `vendor/bin/phpstan analyse`'s
output on a consumer's own code, which is exactly the point (identical
philosophy to the enum spec's "purely additive... existing form still
works unchanged").

## Explicit non-goals (MVP cut line)

- **No runtime DTO/readonly class.** Explicitly not revisiting the
  existing "Response shape" README section's decision to return a plain
  array rather than a generated class — that decision's stated reasoning
  (no structural-typing import across a package boundary, no second
  schema to hand-duplicate and drift from) is about *runtime* types; a
  PHPDoc-only array shape has no runtime representation at all, so it
  doesn't reintroduce the drift risk that reasoning was about. This spec
  is strictly dev-tooling, not an architecture change.
- **No new Composer dependency, no new file, no new class for the common
  case.** `@phpstan-type` aliases live as PHPDoc comments on the existing
  `TaxLane` class, not a new package-level type-definitions file —
  there's no ecosystem precedent here for a dedicated types package at
  this SDK's size (14 methods), and splitting one out would be premature
  structure for a change that's otherwise a pure docblock edit.
- **Does not touch the JS/Python SDKs.** Both are statically typed
  natively already (TypeScript types, Python type hints) — this gap is
  PHP-specific (PHPDoc is the only type-annotation surface PHP's own
  syntax doesn't cover for array shapes), so there's no equivalent gap to
  close there, and even if there were, it'd be a separate `tax-lane`
  spec, out of scope for a run restricted to `taxlane-php` only
  (#314/#317).
- **No change to what `data` actually contains, ever.** This is a type
  annotation on the existing return value, not a response-shape change —
  a consumer who ignores static analysis entirely sees zero difference
  in behavior.

## Where the implementation lands

Same convention as `taxlane-php#7`/`#13`/`#15`/`#32`/`#34`/`#37`/`#41`/
`#43`: this repo is a generated mirror of `quineworks/tax-lane`'s
`sdk-php/` directory, overwritten on every tagged release by that repo's
`sdk-php-publish` CI. The actual code change (docblock edits only, across
all 14 methods in `src/TaxLane.php`) belongs in
`tax-lane:sdk-php/src/TaxLane.php`, tagged and synced down to this repo
afterward. This doc is filed here because `taxlane-php` is where this
product's issues are triaged, not because the code change happens here
directly.

## Test cases (for whichever repo actually implements this)

PHPDoc-only changes have no runtime behavior, so "test cases" here means
static-analysis regression checks, not PHPUnit assertions:

- `composer phpstan` (already wired to `phpstan analyse` at `level: 6`)
  stays green after the change — a malformed array-shape annotation is a
  PHPStan parse error, not a silent no-op, so this is a real regression
  check, not a formality.
- Spot-check in a scratch consumer file: `TaxLane::calculatePaye([...])
  ['data']['taxableIncome']` autocompletes in PhpStorm (or `vendor/bin/
  phpstan analyse` flags `['data']['taxableIcnome']` — a deliberate typo
  — as an undefined-offset error where it previously passed silently as
  `mixed`). This is the actual feature being shipped; confirm it fires
  before closing.
- `calculatePayrollBatch`'s `results[0]['taxableIncome']` and
  `calculateEmployerCost`'s `employeePaye['taxableIncome']` both resolve
  through the shared `@phpstan-type` alias to the same shape as
  `calculatePaye`'s own `data` — confirms the alias is actually reused,
  not three independently-typed copies that can drift from each other.
- A conditional key (`calculateCit`'s `standardRate`) typed as optional
  (`?`) doesn't make PHPStan flag the existing code path that omits it
  (calling `calculateCit` with only `taxableProfit` sent, not
  `assessableProfit`) as an error — confirms the optionality was modeled
  correctly, not just copied from the always-present case.
- Existing `tests/TaxLaneTest.php` suite (`composer test`) passes
  unchanged — zero runtime behavior to regress, this is the negative
  control.
