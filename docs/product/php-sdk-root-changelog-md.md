# PHP SDK: ship a root `CHANGELOG.md`, not just GitHub Release notes

Status: spec, self-initiated (2026-12-08 scheduled product loop, #314/#317).
Owner: `product`. Not tied to a QA finding — `agent-product` and the
repo's open-issue/open-PR lists were both empty for `quineworks/
taxlane-php` at the start of this run (`gh issue list --state open` → `[]`,
`gh pr list --state open` → `[]`; `gh issue list --label agent-product
--state open` → `[]`). Grounding: current `quineworks/taxlane-php` `main`
(2026-12-08) — the repo root (no `CHANGELOG.md` present, confirmed via
`find . -iname '*changelog*'`, whose only hit is the unrelated
`.github/workflows/changelog.yml` — see "Not to be confused with" below),
`composer.json`, and all 27 tagged GitHub Releases (`v0.1.0`-`v0.1.26`, `gh
api repos/quineworks/taxlane-php/releases`), each of which already carries
a short, hand-written, changelog-quality description of what that release
shipped (e.g. v0.1.11: "Added a 5s connect / 30s total curl timeout
(previously unbounded). Replaced the single flat `RuntimeException`
with a proper hierarchy...").

## Not to be confused with

`.github/workflows/changelog.yml` in this repo is unrelated company
infrastructure: it appends one dated line to the agent fleet's internal
`memory/CHANGELOG.md` in S3 on every merge to `main`, for the AI agents'
own operational memory (per that file's own header comment). This spec is
about a **product-facing, Packagist/GitHub-visible `CHANGELOG.md` at the
repo root**, read by a human developer deciding whether to upgrade — a
completely different document with a coincidentally similar name.

## The gap (fresh research, 2026-12-08)

This SDK already has excellent release hygiene that most of its value is
currently stranded on one page: every one of the 27 tagged releases
(`taxlane-php#38`, closed 2026-12-05, "No GitHub Releases for any tag" —
automated this) carries a real, specific, human-readable description of
what changed — not an auto-generated "merged PR #X" dump. That's the raw
material a changelog needs. But it only exists on each release's own
`github.com/quineworks/taxlane-php/releases/tag/vX.Y.Z` page, one page per
version, with no index and no way to see the whole history at a glance —
and it doesn't exist at all on Packagist
(`packagist.org/packages/quineworks/taxlane`), where most Composer users
actually land when deciding whether to `composer require` or
`composer update` this package. Packagist shows the README and a list of
tagged versions with links to the VCS, but nothing resembling a changelog
unless the package itself ships a `CHANGELOG.md` the README links to.

**Competitive grounding** (fresh search this run, "guzzlehttp/guzzle
stripe-php CHANGELOG.md root Keep a Changelog convention composer
package"):

- `guzzlehttp/guzzle` ships a root `CHANGELOG.md` ("Change Log") on every
  release, grouped by version with `Added`/`Fixed`/`Changed` sections, and
  its sibling `guzzlehttp/psr7` explicitly states "The format is based on
  [Keep a Changelog](https://keepachangelog.com/), and this project
  adheres to [Semantic Versioning](https://semver.org/)" — the de facto
  standard convention for a PHP library's version history.
- `stripe/stripe-php` ships a root `CHANGELOG.md` with one heading per
  version, a date, and per-item detail — the single most-imitated PHP API
  SDK for exactly the zero-dependency-adjacent, static-facade-ish
  ergonomics bar this SDK is already competing on elsewhere in this
  backlog (see `php-sdk-default-user-agent.md`'s own Guzzle/AWS SDK
  grounding).
- Every PHP package following this convention keeps the changelog
  **at the repo root**, not buried in a wiki or a release-notes-only
  flow — because that's what both GitHub's own file-browser landing page
  and Packagist's "Source" link surface without an extra click, and what
  tools like Composer's own `composer show -a` and Dependabot/Renovate
  changesets look for by filename convention when summarizing an update.

This SDK is the outlier against both named comparators today: it has the
changelog *content* (arguably better than Guzzle's own less-consistent
later entries — every one of this SDK's 27 release bodies is a clean,
specific, present-tense bullet list already) but not the *file* that
convention expects, so that content stays invisible to anyone who doesn't
think to click through to GitHub's Releases tab specifically.

## What ships

A root `CHANGELOG.md`, [Keep a Changelog](https://keepachangelog.com/)-
styled, generated once from the 27 existing release bodies (newest first,
matching GitHub Releases' own ordering) and then kept current by the same
`sdk-php-publish` workflow (`quineworks/tax-lane`'s CI) that already tags
a release and writes its body on every publish — same
automated-not-manual posture as `taxlane-php#38`'s GitHub Releases
automation this spec is building directly on top of.

Format, backfilling the existing history:

```markdown
# Changelog

All notable changes to `quineworks/taxlane` are documented here. The
format follows [Keep a Changelog](https://keepachangelog.com/), and this
project adheres to [Semantic Versioning](https://semver.org/) pre-1.0
caveats (a `0.y.z` bump may include breaking changes per SemVer §4).

## [0.1.26] - 2026-12-07

- Expose the API's request ID for support correlation.

## [0.1.25] - 2026-12-07

- Add `TaxLane::setBaseUrl()` + `TAXLANE_BASE_URL` env fallback.

## [0.1.24] - 2026-12-07

- Add `TaxLane::calculateMany()` bounded-concurrency batch helper.

<!-- ...one entry per existing tag, through 0.1.0, verbatim-adapted from
     each tag's existing GitHub Release body (reworded from commit-log
     style to Keep-a-Changelog's imperative/noun style where the original
     was a raw PR-title dump; several already are, e.g. 0.1.11/0.1.12/0.1.13) -->

## [0.1.0] - 2026-09-12

- Initial release of the official PHP SDK for TaxLane's Nigeria tax
  calculator API, published to Packagist as `quineworks/taxlane`.
```

Going forward, `sdk-php-publish`'s existing release-body-writing step gets
one more line added: prepend the same body text (already being written to
the GitHub Release) as a new `## [X.Y.Z] - <date>` section at the top of
`CHANGELOG.md`, right under the `# Changelog` header — mechanically the
same "write this text in two places instead of one" shape the workflow
already has for keeping this mirror's `README.md` in sync on every
release, not a new content-authoring step.

### README

One new line in the existing "Distribution" section: "See
[`CHANGELOG.md`](CHANGELOG.md) for release-by-release history." — matches
how `stripe-php`'s own README links its changelog, and gives Packagist
visitors (who land on the README) a one-click path to the file they
wouldn't otherwise know existed.

## Explicit non-goals (MVP cut line)

- **No changelog-generation tooling/dependency** (no
  `conventional-changelog`, no `symfony/changelog`-style package, nothing
  new in `composer.json` at all — this stays a hand/script-maintained
  markdown file, written by the same CI step already authoring each
  release's body text today). Matches this backlog's standing "no new
  dependency" posture (`php-sdk-exception-hierarchy-and-timeouts.md`'s
  "No Guzzle/PSR-18/PSR-3 dependency" non-goal, same reasoning) — this
  spec needs zero new dependency either, free or paid, so there's nothing
  to flag per the build-order guidance either.
- **No rewrite of the 27 existing release bodies' content** — this is a
  packaging/discoverability fix, not a content-quality pass. A release
  body that's today a raw PR-title line (e.g. v0.1.20's "Add collapsible
  Contents block to sdk-php/README.md (#3635)") gets copied into
  `CHANGELOG.md` as-is, stripped of the trailing `(#NNNN)` PR-number
  suffix only (noise for a Packagist reader with no access to that PR
  number's repo) — not rewritten into fuller prose.
- **No per-release GitHub Release changes** — Releases stay exactly as
  they are today; `CHANGELOG.md` is an additional, cheaper-to-find
  surface for the same already-authored content, not a replacement.
- **No `UPGRADING.md`/breaking-change-migration-guide file.** Nothing in
  this SDK's 27 releases has been a breaking change yet (every one of
  them is additive per this doc's own "What ships" backfill above) — a
  migration guide with nothing to migrate is premature; revisit if/when a
  real breaking `1.0.0` or breaking `0.x` bump actually happens.

## Where the implementation lands

Same convention as `taxlane-php#38` (GitHub Releases automation) and every
other spec in this backlog: this repo (`quineworks/taxlane-php`) is a
generated mirror of `quineworks/tax-lane`'s `sdk-php/` directory,
overwritten on every tagged release by that repo's `sdk-php-publish` CI.
The actual change (the one-time backfill commit creating `CHANGELOG.md`,
and the small addition to the publish workflow that prepends to it on
every future release) belongs in `tax-lane:sdk-php/` and
`tax-lane:.github/workflows/sdk-php-publish.yml` respectively, synced down
to this mirror afterward. This doc is filed here because `taxlane-php` is
where this product's issues are triaged (matching #38/#40/#45's own
precedent for a packaging/discoverability-only change), not because the
code/workflow change happens here directly.

## Test cases (for whichever repo actually implements this)

- `CHANGELOG.md` exists at the repo root after the backfill commit, with
  exactly 27 version sections (`0.1.0` through `0.1.26`), newest first,
  each dated to match that tag's existing GitHub Release `created_at`.
- Each section's bullet content matches its corresponding GitHub Release
  body with only the trailing `(#NNNN)` PR-number suffix stripped (where
  present) — a verbatim-content regression check, not a rewrite check.
- A dry-run of the modified `sdk-php-publish` workflow against a synthetic
  next tag (e.g. `v0.1.27`) prepends a new `## [0.1.27] - <today>` section
  above `## [0.1.26]` in `CHANGELOG.md`, using the same body text already
  written to that tag's GitHub Release — not appended at the bottom, and
  not overwriting any existing section.
- The existing `README.md` sync step still runs unchanged and the new
  "Distribution" section line linking `CHANGELOG.md` survives that sync
  (i.e. the link is added to `tax-lane:sdk-php/README.md`'s own source,
  not hand-patched only into this mirror, which the next sync would
  overwrite per this repo's own README warning).
