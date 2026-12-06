'use strict';

// platform#4964 (sub-issue of #4963, CEO directive, final warning
// 2026-12-05): pure decision logic for `stale-open-issue-sweep.yml`'s
// scheduled, fleet-wide sweep over every open issue. Same split between
// pure decision logic and live `gh`/`aws`-shelling glue as
// `merged-issue-sweep.cjs`/`merged-issue-sweep-run.cjs` (#4907) --
// `scripts/stale-open-issue-sweep-run.cjs` is the live half, this module
// is fixture-tested by `scripts/test-stale-open-issue-sweep.cjs`.
//
// The CEO hard rule this sweep mechanically enforces (docs/ARCHITECTURE.md's
// "Scheduled wakes" section, restated 2026-11-26, escalated to permanent/
// highest-priority by platform#4994): "no agent may open, or leave open, a
// ticket that isn't being actively worked" -- every open ticket must be
// actively worked, carry a live scheduled wake/commitment, or be a genuine
// CEO-only blocker. An open `tracking-parent-hold` parent with real open
// sub-issues no longer gets an indefinite pass either (platform#4994): past
// this sweep's own 2h idle bar it's migrated onto the event-driven
// `quineworks-tracking-parent-watches` watch instead of staying open, same
// as every new tracking parent is filed from the start
// (`agent/bin/file-tracking-parent`). Anything else that's gone idle >2h is
// either re-dispatched or scheduled-and-closed.
const { decideClose } = require('./tracking-parent-auto-closer.cjs');

// isStale({ lastActivityAt, now, thresholdMs }) -> bool
//
// Kept as a standalone pure time-math function (not inlined into
// decideStaleAction below) so the "what counts as idle" computation stays
// independently unit-testable, per #4964's own instruction -- the
// multi-source `lastActivityAt` computation itself (comments/label events/
// cross-references) is live-data glue and lives in stale-open-issue-sweep-
// run.cjs, not here.
function isStale({ lastActivityAt, now, thresholdMs }) {
  const last = new Date(lastActivityAt).getTime();
  const nowTime = new Date(now).getTime();
  return nowTime - last >= thresholdMs;
}

// A comment counts as an explicit, machine-parseable resume condition only
// if it contains both the literal phrase "resume condition" AND either an
// RFC3339 timestamp or a GitHub issue/PR reference -- the exact convention
// docs/ARCHITECTURE.md's "Scheduled wakes" section step 1 prescribes
// ("what's done, what's left, and the resume condition"). Anything looser
// (e.g. "waiting on the CEO" with no date/reference) is NOT a safe
// default-dispatch target -- see decideStaleAction's `blocked`-with-no-
// parseable-condition branch below, which routes to `escalate` instead of
// guessing.
const RESUME_CONDITION_PHRASE_RE = /resume condition/i;
const RFC3339_RE = /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z/;
const ISSUE_OR_PR_REF_RE = /[\w.\/-]*#\d+/;

// findResumeCondition(comments) -> { found: bool, resumeCondition?: string, comment? }
//
// comments: already-fetched, most-recent-first or -last (order doesn't
// matter here -- every supplied comment is checked), each `{ body,
// created_at }`.
function findResumeCondition(comments) {
  const list = Array.isArray(comments) ? comments : [];
  for (const comment of list) {
    const body = String((comment && comment.body) || '');
    if (!RESUME_CONDITION_PHRASE_RE.test(body)) continue;
    const timestampMatch = body.match(RFC3339_RE);
    if (timestampMatch) {
      return { found: true, resumeCondition: timestampMatch[0], comment };
    }
    const refMatch = body.match(ISSUE_OR_PR_REF_RE);
    if (refMatch) {
      return { found: true, resumeCondition: refMatch[0], comment };
    }
  }
  return { found: false };
}

// decideStaleAction({ hasLiveWake, hasCeoBlockerLabel, hasHoldLabel,
//   subIssues, expectedTotal, hasBlockedLabel, recentComments })
//   -> { action, reason, resumeCondition? }
//
// Caller (stale-open-issue-sweep-run.cjs) has already determined the issue
// is idle (isStale() above) before calling this -- every branch here
// assumes that's already true.
//
// hasHoldLabel: carries `tracking-parent-hold`, checked as the outermost
//   branch -- before hasLiveWake is ever consulted. tax-lane#3439
//   (2026-12-06): a held legacy parent that self-renewed a wake on itself
//   every recheck used to short-circuit on hasLiveWake and never reach
//   this DoD re-check, letting it sit open+held indefinitely. A hold's own
//   DoD must be re-evaluated regardless of any wake on the parent itself.
//   hasCeoBlockerLabel is still checked FIRST within this branch (see
//   below), so a genuine CEO blocker on a held parent wins before the DoD
//   re-check ever runs.
// hasCeoBlockerLabel: carries `needs-ceo-decision` -- a legitimate
//   non-stale state (the CEO hard rule's own stated exception), not
//   something this sweep second-guesses. Consulted twice, deliberately
//   (not a flat reorder, see tax-lane#3439 PR review): once inside the
//   hasHoldLabel branch, before the DoD re-check, so a CEO blocker always
//   wins over a hold's own DoD check even on a parent that also carries
//   tracking-parent-hold; and again after hasHoldLabel/hasLiveWake for the
//   non-held case, where hasLiveWake still wins (unchanged, pre-existing
//   behavior -- a live wake already has this covered either way).
// subIssues, expectedTotal: same shape decideClose() already takes, only
//   consulted when hasHoldLabel and not hasCeoBlockerLabel.
// hasLiveWake: true if EventBridge already has a live schedule watching
//   this issue -- consulted only once hasHoldLabel is false (a hold
//   either resolves on its own CEO-blocker/DoD check, or migrates off the
//   wait-on-a-wake pattern entirely per platform#4994, so it never falls
//   through to this check).
// hasBlockedLabel: carries `blocked`.
// recentComments: the issue's most recent 5 comments, each `{ body,
//   created_at }` -- only consulted when hasBlockedLabel (and none of the
//   above apply) to look for an explicit, parseable resume condition.
function decideStaleAction({
  hasLiveWake,
  hasCeoBlockerLabel,
  hasHoldLabel,
  subIssues,
  expectedTotal,
  hasBlockedLabel,
  recentComments,
}) {
  if (hasHoldLabel) {
    // Checked as the outermost branch, before hasLiveWake -- tax-lane#3439
    // (2026-12-06): a held legacy parent that kept rescheduling a wake on
    // itself (instead of migrating onto the event-driven
    // tracking-parent-hold watch) used to short-circuit on `hasLiveWake`
    // and never reach the DoD check below, letting it sit open+held
    // indefinitely past this sweep's own 2h bar. A hold always needs its
    // DoD re-checked regardless of any wake on the parent itself.
    //
    // hasCeoBlockerLabel is checked FIRST here, though, not moved past --
    // a genuine CEO blocker still wins over a hold's own DoD re-check
    // (PR review on the tax-lane#3439 fix: moving hasHoldLabel ahead of
    // hasLiveWake must not also move it ahead of hasCeoBlockerLabel).
    if (hasCeoBlockerLabel) {
      return {
        action: 'skip-ceo-blocker',
        reason: 'needs-ceo-decision is present -- a genuine CEO-only blocker, not idle neglect, even on a held ' +
          'tracking parent.',
      };
    }
    // Ask "is the DoD met" independent of the hold itself
    // (hasHoldLabel: false), same as tracking-parent-hold-guard.cjs's
    // decideRemediation() already does -- #4963's "make tracking-parent-
    // hold yield to this sweep's DoD check" requirement.
    const closeDecision = decideClose(subIssues, false, expectedTotal);
    if (/cannot be trusted as complete/.test(closeDecision.reason)) {
      return {
        action: 'escalate',
        reason: `tracking-parent-hold present, but the sub-issue list can't be trusted: ${closeDecision.reason}`,
      };
    }
    if (closeDecision.shouldClose) {
      return {
        action: 'self-heal-close',
        reason: `tracking-parent-hold's own DoD is genuinely met despite the hold: ${closeDecision.reason}`,
      };
    }
    // platform#4994 (CEO directive, permanent, highest priority): an open
    // tracking-parent-hold parent with real open sub-issues used to get an
    // unconditional, indefinite skip here -- which is exactly the banned
    // "open ticket as the wait mechanism" pattern, just with a slower
    // trigger than this sweep's own 2h bar. It's no longer tolerated past
    // that bar even for this legacy shape: instead of skipping forever,
    // this migrates the parent onto the event-driven watch
    // (`quineworks-tracking-parent-watches`, infra/tracking_parent_watches.tf)
    // that every NEW tracking parent is filed with from the start
    // (`agent/bin/file-tracking-parent`) -- closing it now is not
    // premature, since the parent was never the thing actually blocking
    // the sub-issues; they keep being tracked/worked independently either
    // way, and `tracking_parent_watch_resolver` nudges the owning role the
    // moment they're all genuinely closed.
    return {
      action: 'migrate-to-event-watch',
      reason: `tracking-parent-hold present with real open sub-issues, idle >2h -- migrating off the ` +
        `open-ticket-as-wait-mechanism pattern per platform#4994: ${closeDecision.reason}`,
    };
  }

  if (hasLiveWake) {
    return { action: 'skip-wake-covered', reason: 'A live scheduled wake already watches this issue.' };
  }

  if (hasCeoBlockerLabel) {
    return {
      action: 'skip-ceo-blocker',
      reason: 'needs-ceo-decision is present -- a genuine CEO-only blocker, not idle neglect.',
    };
  }

  if (hasBlockedLabel) {
    const { found, resumeCondition, comment } = findResumeCondition(recentComments);
    if (found) {
      return {
        action: 'schedule-and-close',
        reason: `blocked with an explicit, parseable resume condition found in a recent comment: ${resumeCondition}`,
        resumeCondition,
        resumeConditionComment: comment,
      };
    }
    return {
      action: 'escalate',
      reason: 'blocked label present but no explicit, parseable resume condition found in the most recent comments -- ' +
        'cannot safely classify (re-dispatching a role that said it is blocked could be a wasted/loud dispatch).',
    };
  }

  return {
    action: 'dispatch',
    reason: 'No live wake, no hold, no CEO blocker, no parseable blocked resume condition -- idle with real work left; ' +
      'the safe default per the CEO hard rule is to re-dispatch.',
  };
}

module.exports = { isStale, findResumeCondition, decideStaleAction };
