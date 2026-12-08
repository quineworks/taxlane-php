# PHP SDK: README's "Typed constants" section doesn't say it needs PHP 8.1+

Status: spec, self-initiated (2026-12-05 scheduled product loop, #314/
#317, this cycle scoped to `quineworks/taxlane-php`). Owner: `product`.
Not tied to a QA finding — `agent-product` was empty for
`quineworks/taxlane-php` at dispatch time (`gh issue list --label
agent-product --state open` → `[]`; the repo's only other open issue,
`#10`, is an unrelated CEO-only social-preview task). Grounding: current
`quineworks/taxlane-php` `main` (2026-12-05, HEAD `5893b0f`) —
`README.md`'s "Typed constants" section, `composer.json`'s `require.php`,
`src/Enums/VatMode.php` — plus `tax-lane`'s own
`docs/product/php-sdk-request-enum-constants.md` (PR#3530, read for
grounding only, not edited by this run).

## The gap, verified against current source

`tax-lane#3531`'s backed-enum fast-follow chain (closed today) shipped
nine `TaxLane\Enums\*` classes and a new README "Typed constants" section
— positioned right after the hero snippet, before "Install," i.e. one of
the first things a visitor reads. It shows:

```php
use TaxLane\TaxLane;
use TaxLane\Enums\VatMode;

// New: IDE-autocompleted, typo-proof.
TaxLane::calculateVat(['amount' => 100_000, 'mode' => VatMode::Inclusive]);
```

PHP backed enums (`enum VatMode: string { ... }`, the exact syntax in
`src/Enums/VatMode.php`) are a PHP 8.1 language feature — unavailable
before 8.1, confirmed against the PHP manual's enumerations page and this
run's competitive search below. `composer.json`'s `require.php` is still
`">=8.0"` — that floor was a **deliberate, already-made decision**: the
enum spec's own "Explicit non-goals" section states *"No bump to PHP 8.1
as the package floor... a caller still on PHP 8.0 (unaffected by this
change) continues using the existing raw-string form for every field."*
This spec does not revisit that decision (see "Explicit non-goals" below)
— the floor should stay at 8.0.

**What that spec's reasoning missed**: a PHP 8.0 caller is only
"unaffected" if they never try the feature the README now puts front and
center. The moment a PHP 8.0 project does `use TaxLane\Enums\VatMode;`
and references `VatMode::Inclusive` — exactly the first code sample in
the new "Typed constants" section, copy-pasteable as shown — PHP's
autoloader loads `src/Enums/VatMode.php`, which is a **fatal parse
error** on 8.0 (the `enum` class-like declaration syntax doesn't exist
in that version's grammar at all; this isn't a deprecation warning or a
runtime exception a `try`/`catch` could handle). Today's README gives a
PHP 8.0 reader zero warning before they hit that: the "Typed constants"
section, the badges row (`PHP Version Require` reads `>=8.0`, sourced
from the unchanged `composer.json` constraint), and the "Install"
section right below it are all silent on this. The enum spec's own
"Test cases" table even names the version split explicitly —
*"`composer require quineworks/taxlane` in a scratch project, **PHP
8.1+**"* — but that caveat never made it into the shipped README copy
a real visitor actually reads.

Confirmed this run that the gap is still live: fresh clone's
`README.md` "Typed constants" section (verified byte-for-byte against
the live Packagist-rendered README too) has no PHP-version mention
anywhere in it, and no footnote near the badges row either.

**Competitive grounding** (fresh search this run, "PHP package README
document feature requires higher PHP version than composer.json minimum
enum PHP 8.1"):

- This exact failure mode — a package's docs and its declared
  `composer.json` PHP floor silently drifting apart once a newer-PHP-only
  feature lands — is a recognized, recurring class of PHP-ecosystem bug,
  not a hypothetical: a Drupal module's project page kept advertising
  PHP 8.1 after its `composer.json` had already moved to 8.3, and a
  companion Drupal issue proposed resolving the same kind of drift by
  either raising the floor or removing the incompatible code — i.e. the
  two recognized fixes are "bump the floor" or "don't ship/clearly gate
  the newer-only feature," never "ship it silently." A MongoDB PHP ORM
  library hit the inverse version of this bug (an indirect PHP 8.1+
  dependency with no matching `composer.json` constraint at all) and the
  fix was explicit visibility, not silence.
- A PHP enum-polyfill package's own README states outright that native
  enum support "arrived in PHP 8.1" — confirming this is treated as
  worth calling out explicitly by packages that actually use the
  feature, not an obscure detail safe to omit.
- General version-constraint guidance surveyed this run agrees: when a
  package's documented feature set and its declared minimum version
  could disagree, the fix is to make the real constraint visible in the
  docs a developer actually reads, not just in a constructor table a CI
  job checks.

This spec takes the "clearly gate the newer-only feature" branch, not
the "bump the floor" branch — matching, not reopening, the enum spec's
own already-made decision.

## What ships

One docs-only addition, no code change, no `composer.json` change:

### README: a one-line PHP-version caveat on the "Typed constants" section

Immediately after the existing "Typed constants." paragraph (before the
code sample), add:

> Requires PHP 8.1+ (backed enums are a PHP 8.1 language feature) — this
> package's own floor stays PHP 8.0, so if you're on 8.0 keep using the
> raw string form shown below the example; everything else in this SDK
> works unchanged on 8.0.

This mirrors the exact framing the enum spec's non-goals section already
settled on (floor stays 8.0, raw strings keep working), just moving that
same sentence from the engineering spec into the one doc surface an
actual integrator reads before copy-pasting code.

### README: cross-reference from the badges/PHP-version area

No badge change (the `PHP Version Require` badge reading `>=8.0` is
still accurate for the package as a whole — most of it, including every
raw-string call, works unchanged on 8.0). Instead, the "Typed constants"
caveat above is sufficient; no second edit needed elsewhere, since this
is the only place in the README that shows enum usage.

## Explicit non-goals (MVP cut line)

- **No bump to PHP 8.1 as the package floor.** Already decided, for
  already-stated reasons, in `tax-lane`'s
  `docs/product/php-sdk-request-enum-constants.md` — this spec only
  makes that existing decision visible to README readers, it doesn't
  reopen it.
- **No runtime guard/exception** (e.g. detecting `PHP_VERSION_ID < 80100`
  and throwing a friendlier error before the parse error can occur).
  Not feasible as stated: the failure is a **parse-time** error in the
  enum class file itself, which happens during autoload — before any
  of this SDK's own PHP code could run a version check. A runtime guard
  in `TaxLane.php` wouldn't execute in time to intercept it.
- **No PHPStan/CI check added for this.** The enum spec's own non-goals
  already declined a PHPStan baseline for this package; verifying
  PHP-version-floor-vs-syntax drift in CI (e.g. a PHPCompatibility
  ruleset run against the declared 8.0 floor) would be a reasonable
  future addition but is a separate, larger CI-tooling decision, not
  required to fix today's narrow docs gap.
- **No change to the JS/Python SDKs or their docs** — neither has an
  equivalent enum feature yet (out of scope for a `taxlane-php`-scoped
  run regardless, same carve-out the enum spec itself already took).

## Test cases (for whichever repo actually implements this)

- Fresh README render (GitHub repo page and the live Packagist listing)
  shows the new one-sentence caveat immediately under the "Typed
  constants" paragraph, before the code sample.
- The existing `VatMode::Inclusive` / raw-string code sample pair is
  unchanged byte-for-byte apart from the new sentence inserted above it
  — this is a pure addition, not a rewrite of the example.
- `composer.json`'s `require.php` stays `">=8.0"` — unchanged (regression
  guard against this fix accidentally also bumping the floor, which is
  explicitly out of scope above).
- No other README section (badges, Install, Endpoints, Errors, etc.)
  changes.

## Where the implementation lands

Same convention as `taxlane-php#32`/`#34`/`#37`/`#38`/`#3531`'s whole
chain: this repo (`quineworks/taxlane-php`) is a generated mirror of
`quineworks/tax-lane`'s `sdk-php/` directory, overwritten on every tagged
release by that repo's `sdk-php-publish` CI. The actual edit belongs in
`tax-lane:sdk-php/README.md`, tagged and synced down to this repo
afterward. This doc is filed here because `taxlane-php` is where this
product's issues are triaged, not because the edit happens here
directly.
