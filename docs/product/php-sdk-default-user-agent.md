# PHP SDK: send a descriptive default `User-Agent` header

Status: spec, self-initiated (2026-12-05 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` was empty for
`quineworks/taxlane-php` at the start of this run (`gh issue list --label
agent-product --state open` → `[]`). Grounding: current
`quineworks/taxlane-php` `main` (2026-12-05) — `src/TaxLane.php`'s `post()`
— plus `quineworks/tax-lane`'s `sdk/src/client.ts` and
`sdk-python/src/taxlane/_client.py` (read for grounding only, not edited by
this run — this repo is a generated mirror of `tax-lane`'s `sdk-php/`, so
any accepted code change here must actually land there, same convention as
taxlane-php#7/#13/#15/#32).

## The gap (fresh research, 2026-12-05)

`post()`'s `curl_setopt_array()` call sets `CURLOPT_HTTPHEADER =>
['Content-Type: application/json']` and nothing else — no
`CURLOPT_USERAGENT`. PHP's `ext-curl` does **not** supply any default
`User-Agent` on its own: libcurl's own reference for `CURLOPT_USERAGENT`
states the default is no `User-Agent:` header at all when the option isn't
set (this is distinct from the command-line `curl` *tool*, which defaults
to sending `curl/<version>` — the library curl-php binds to sends nothing
by default), and a 2012 PHP bug report asking for the extension to supply
one was closed by PHP core as "add it yourself if you need it." So every
request this SDK makes today goes out with a **blank `User-Agent`** unless
the host PHP runtime's own ini/proxy layer injects one — a detail no
caller of this SDK controls or is likely aware of.

This is a real, not just cosmetic, gap:

- **Some edge/WAF layers rate-limit or reject a blank `User-Agent`**
  outright, treating it as a signal of a non-browser, possibly abusive
  client — a generic, descriptive UA is the standard mitigation.
- **TaxLane's own API-side logs and support debugging lose a cheap,
  free signal.** A support thread like "I'm getting 400s from the PHP SDK"
  currently can't be distinguished, from the Lambda's access logs alone,
  from a raw `curl`/Postman call hitting the same endpoint with a
  malformed body — there's no way to see "this traffic came from
  `quineworks/taxlane`" without parsing the request body or asking the
  caller. A descriptive UA makes that visible for free, no new endpoint or
  logging code needed server-side.
- **It's the one capability this SDK's own sibling SDKs already have for
  free, that only the PHP SDK is missing by omission.** `sdk/src/
  client.ts` calls the runtime's native `fetch`, and `sdk-python/src/
  taxlane/_client.py` builds a `urllib.request.Request` — both Node's
  `fetch` and Python's `urllib` attach *some* non-blank default `User-
  Agent` (a generic runtime one, not TaxLane-branded, but never blank)
  without either SDK's own code doing anything. `ext-curl` is the only one
  of the three HTTP layers this product's three SDKs sit on that stays
  silent unless told otherwise — so today the PHP SDK is uniquely
  blank-UA, not matching even its own sibling SDKs' incidental baseline,
  let alone a deliberately branded one.

**Competitive grounding** (fresh search this run, "PHP curl
CURLOPT_USERAGENT default" and "AWS SDK PHP / Guzzle default User-Agent
format API client SDK convention"):

- libcurl's own `CURLOPT_USERAGENT` reference and a PHP core bug-tracker
  thread both confirm the blank-by-default behavior above and recommend
  setting one explicitly per request.
- Guzzle (the de facto standard PHP HTTP client most PHP API SDKs sit on,
  including the AWS SDK for PHP v3, which delegates to `Guzzle\Utils::
  defaultUserAgent()`) always sends a descriptive default —
  `GuzzleHttp/<version> curl/<curl-version> PHP/<php-version>` — unless a
  caller overrides it. A hand-rolled `ext-curl` client that skips this is
  the outlier, not the norm, among PHP API clients.
- AWS's SDKs more broadly (the PHP v2 line's `UserAgentListener`, the
  newer Rust SDK's structured `x-amz-user-agent`) treat the UA string as a
  deliberate place to carry SDK name + version — not just an
  afterthought — precisely so API-side logs can attribute traffic to a
  specific SDK and version without any other signal.

## What ships

One additive change to `post()`'s existing `curl_setopt_array()` call:

```php
\CURLOPT_USERAGENT => 'quineworks-taxlane-php/' . self::VERSION . ' PHP/' . \PHP_VERSION,
```

A new class constant on `TaxLane`:

```php
/** Kept in sync with composer.json's tagged version by the release process
 *  that already updates composer.json on every tag (same one tagging
 *  php-sdk-vX.Y.Z today) -- not read from composer.json at runtime, since
 *  this package has zero Composer dependencies and no reason to add a
 *  runtime dependency on Composer's own InstalledVersions API just for
 *  this. */
public const VERSION = '0.1.11';
```

Resulting header on every request, e.g.:

```
User-Agent: quineworks-taxlane-php/0.1.11 PHP/8.3.11
```

This is a pure addition to the existing `curl_setopt_array()` array —
no existing option changes, no new method, no new constructor/config
surface (same "no configuration surface" posture the timeout/exception
spec already set: not overridable by a caller, since there's no
per-caller customization story for anything else in this SDK either).

### README

Add one short sentence to the existing "Timeouts" or a new one-line
"User-Agent" note just above "Rate limits": this SDK identifies itself via
a `User-Agent: quineworks-taxlane-php/<version> PHP/<php-version>` header
on every request — informational only, not configurable.

## Explicit non-goals (MVP cut line)

- **No caller-configurable UA override.** Nothing else in this SDK takes a
  config object; this doesn't start a new, different pattern for one
  header. If a real use case for overriding it ever surfaces, that's a
  separate, later spec.
- **No per-request telemetry beyond the static version/PHP-version
  string** (no OS, no architecture, no random install ID, no opt-out
  flag) — this is a visibility nicety for support/abuse-mitigation, not a
  telemetry system. Matches the scope AWS's PHP v2 `UserAgentListener`
  keeps (SDK + version), not the newer Rust SDK's larger structured
  metadata header, which is unneeded complexity here.
- **No change to the JS/Python SDKs.** Both already send a non-blank
  default UA for free via their runtime's `fetch`/`urllib`, so there's no
  equivalent gap to close there today — out of scope for this run
  regardless (scoped to `taxlane-php` only). If a future audit wants a
  TaxLane-branded UA on those two as well (matching this one instead of
  each runtime's generic default), that's a separate spec filed against
  `tax-lane`, not this one.

## Where the implementation lands

Same convention as `taxlane-php#32`/`#7`/`#13`/`#15`: this repo
(`quineworks/taxlane-php`) is a generated mirror of `quineworks/tax-lane`'s
`sdk-php/` directory, overwritten on every tagged release by that repo's
`sdk-php-publish` CI. The actual code change belongs in
`tax-lane:sdk-php/src/TaxLane.php`, tagged and synced down to this repo
afterward. This doc is filed here because `taxlane-php` is where this
product's issues are triaged, not because the code change happens here
directly.

## Test cases (for whichever repo actually implements this)

- A standard `calculatePaye` call against `CurlStub` — assert the
  `CURLOPT_USERAGENT` option recorded by the stub equals
  `"quineworks-taxlane-php/{TaxLane::VERSION} PHP/" . PHP_VERSION`.
- `TaxLane::VERSION` is a non-empty string matching the currently tagged
  `php-sdk-vX.Y.Z` release (regression guard against the release process
  forgetting to bump the new constant alongside `composer.json`).
- Existing `CurlStub`-based tests (`Content-Type`, timeout options,
  exception-type tests from `taxlane-php#32`) still pass unchanged —
  confirms this is additive and doesn't disturb the existing options
  array.
