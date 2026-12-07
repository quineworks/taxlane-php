# README section-nav candidates

**Resolved — Candidate B shipped.** `tax-lane#3635` landed Candidate B
(the collapsible `<details><summary>Contents</summary>` block) in
`sdk-php/README.md`, synced here in `f63fb6a` ("Add collapsible Contents
block to sdk-php/README.md (#3635)"). This repo's live `README.md` already
has that exact block, collapsed by default, right after the intro bullets
and before `## Install`. The three candidates below are kept as the
historical record of what was considered, not an open choice — don't
re-propose a second section-nav scheme on top of the one already shipped.

Three candidates for navigating `README.md`'s top-level (non-endpoint)
sections — see the paired issue for the gap this addresses. Open each
`.html` file directly or view the matching PNG under `screenshots/`.

## Gap

The prior README-navigation pass (`#21`/`#22`, 2026-10-20, resolved —
Candidate B's endpoints-at-a-glance index table shipped, `tax-lane#3041`)
solved navigation *within* the 14 `calculate*` endpoint sections, and
explicitly scoped out a top-of-file table of contents for the rest of the
document: "no separate top-of-file ToC for the other 6 non-endpoint
sections (they're short enough to reach by scrolling)" — true at the time,
when `README.md` was 341 lines with 6 non-endpoint sections (Install,
Quickstart, Response shape, Errors, Rate limits, Limits, Distribution,
License — actually 8, but several were one-liners).

That's no longer true. At that commit (`a8a1691`), `README.md` had 8
top-level sections, 7 of them non-endpoint (Install, Quickstart, Response
shape, Errors, Rate limits, Limits, Distribution, License). Three sdk-php
engineering tickets landed in the three days before this pass —
`Timeouts` (2026-12-04, `#32`/`#33`), `User-Agent` (2026-12-05,
`#34`/`#35`), and `Testing` (2026-12-06, `#43`/`#44`, the `TaxLane::fake()`
test double) — growing `README.md` to 466 lines with **12 top-level
sections, 11 of them non-endpoint** (Install, Quickstart, Endpoints,
Response shape, Errors, Timeouts, User-Agent, Rate limits, Limits,
Testing, Distribution, License). A reader who wants
`Testing` or `Timeouts` today has to scroll past the entire 185-line
`Endpoints` reference first, every time — the same shape of gap the prior
pass fixed for endpoints specifically, now showing up one level up, for
the sections around them. This isn't a second pass at the same gap: the
prior pass's own scoping note is why it wasn't addressed then, and it's
exactly the growth that note didn't anticipate that makes it worth
addressing now.

Checked before opening this: zero open issues/PRs on this repo
(`gh issue list`/`gh pr list --state open`, both empty); the prior
`readme-navigation` and `social-preview` design passes are both resolved/
shipped, not open picks to avoid duplicating (per each folder's own
`README.md`); no `docs/product/` spec here touches README navigation
(this repo mirrors `quineworks/tax-lane`'s `sdk-php/`, no specs of its
own). `DesignSync` wasn't attempted this run — per
`memory/reference/design-asset-tooling.md`'s 2026-12-05 note, a prior
`taxlane-php` pass already found it out of scope for this repo
(non-interactive `/design-login` gate) and used this same direct-repo
fallback.

Previews approximate GitHub's rendered-markdown styling by hand (the same
`_shared.css` the prior `readme-navigation` pass wrote, reused verbatim) —
close enough to judge layout and scanability, not a pixel-perfect GitHub
render. One cosmetic preview-only gap found while rendering these:
the harness's `render` tool's bundled headless Chromium has no glyph for
the `▶`/`▼` Unicode triangles `_shared.css` uses to approximate a
`<details>` marker (same root cause as the render tool's known emoji/
₦-glyph drops, a previously-documented tool limitation) — they're
invisible in `candidate-b-*.png` but that's a tool limitation in this
*preview* CSS, not something that ships: the real README diff is plain
`<details><summary>` markdown, and GitHub renders its own disclosure
triangle via its own page CSS regardless of what this preview's stylesheet
does.

Each preview shows the real intro/badges content unchanged, the real
Install/Endpoints/etc. headings, 1-2 real section bodies in full, and an
explicit "N more … continue exactly as today" note standing in for the
rest (unchanged) — a full real-content diff is a plain-text README edit,
not a rendering concern, and would be shown in the actual landing PR's
description (see "Landing this for real" below).

- **A — inline "Jump to" row**: one line of middot-separated links to all
  11 non-endpoint top-level sections, right after the intro bullets/Typed
  constants paragraph, before `## Install`. Smallest footprint (wraps to
  ~2 lines), lowest maintenance (just section names, no nesting), doesn't
  touch or duplicate the existing Endpoints index table.
- **B — collapsible Contents block** (shipped): a native GitHub
  `<details><summary>Contents</summary>` block in the same spot, collapsed
  by default
  (`screenshots/candidate-b-collapsible-contents-collapsed.png` is the
  state a reader actually sees first;
  `screenshots/candidate-b-collapsible-contents.png` shows it expanded,
  which the preview HTML also matches via a separate `-collapsed.html`
  file). Zero added height for a reader who doesn't need it, one click to
  reveal the same 11-item list as Candidate A.
- **C — full nested Contents**: a `## Contents` heading (not collapsible)
  listing all 11 non-endpoint sections *and* nesting all 14 endpoint
  methods under `Endpoints` — one single navigation block at the top of
  the file covers everything, no need to separately recall "methods are in
  the Endpoints table instead." Costs the most vertical space (26 list
  items before any real content starts) and duplicates every link the
  Endpoints index table already provides one scroll below — the same
  trade-off the prior pass's rejected Candidate A flagged, included here
  because the document has grown enough that the duplication may now be
  worth that cost; product's call.

## Landing this for real

Same constraint the prior `readme-navigation` pass hit, confirmed again
from `README.md`'s own `## Distribution` section: *"This README's source
of truth is `quineworks/tax-lane`'s `sdk-php/` directory ... Don't edit
this copy directly — the next sync will overwrite it."* This run was
scoped to `quineworks/taxlane-php` only, so these were candidates only at
the time — landing a pick for real needed a follow-up engineering ticket
against `quineworks/tax-lane`'s `sdk-php/README.md` (same two-step pattern
`#22` used: `tax-lane#3041` landed that pass's Candidate B). That follow-up
has since happened: `tax-lane#3635` landed this pass's Candidate B and
it's now live (see the note at the top of this file).
