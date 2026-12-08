'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');

const { isStale, findResumeCondition, decideStaleAction } = require('./stale-open-issue-sweep.cjs');

// --- isStale() ---

test('isStale: exactly at threshold -> true', () => {
  const result = isStale({ lastActivityAt: '2026-12-05T10:00:00Z', now: '2026-12-05T12:00:00Z', thresholdMs: 2 * 60 * 60 * 1000 });
  assert.equal(result, true);
});

test('isStale: just under threshold -> false', () => {
  const result = isStale({ lastActivityAt: '2026-12-05T10:01:00Z', now: '2026-12-05T12:00:00Z', thresholdMs: 2 * 60 * 60 * 1000 });
  assert.equal(result, false);
});

test('isStale: well past threshold -> true', () => {
  const result = isStale({ lastActivityAt: '2026-12-01T00:00:00Z', now: '2026-12-05T12:00:00Z', thresholdMs: 2 * 60 * 60 * 1000 });
  assert.equal(result, true);
});

// --- findResumeCondition() ---

test('findResumeCondition: phrase + RFC3339 timestamp -> found, timestamp extracted', () => {
  const comments = [
    { body: 'Done: X. Left: Y. resume condition: fires 2026-12-09T00:00:00Z.', created_at: '2026-12-05T10:00:00Z' },
  ];
  const result = findResumeCondition(comments);
  assert.equal(result.found, true);
  assert.equal(result.resumeCondition, '2026-12-09T00:00:00Z');
});

test('findResumeCondition: phrase + issue reference -> found, reference extracted', () => {
  const comments = [
    { body: 'Resume condition: once platform#4886 closes.', created_at: '2026-12-05T10:00:00Z' },
  ];
  const result = findResumeCondition(comments);
  assert.equal(result.found, true);
  assert.equal(result.resumeCondition, 'platform#4886');
});

test('findResumeCondition: phrase present but no timestamp/reference -> not found', () => {
  const comments = [
    { body: 'resume condition: once the CEO decides.', created_at: '2026-12-05T10:00:00Z' },
  ];
  const result = findResumeCondition(comments);
  assert.equal(result.found, false);
});

test('findResumeCondition: timestamp present but no "resume condition" phrase -> not found', () => {
  const comments = [
    { body: 'This will happen at 2026-12-09T00:00:00Z.', created_at: '2026-12-05T10:00:00Z' },
  ];
  const result = findResumeCondition(comments);
  assert.equal(result.found, false);
});

test('findResumeCondition: no comments -> not found', () => {
  const result = findResumeCondition([]);
  assert.equal(result.found, false);
});

// --- decideStaleAction() ---

test('decideStaleAction: live wake present -> skip-wake-covered', () => {
  const result = decideStaleAction({ hasLiveWake: true, hasCeoBlockerLabel: false, hasHoldLabel: false });
  assert.equal(result.action, 'skip-wake-covered');
});

test('decideStaleAction: live wake takes precedence even over needs-ceo-decision', () => {
  const result = decideStaleAction({ hasLiveWake: true, hasCeoBlockerLabel: true, hasHoldLabel: false });
  assert.equal(result.action, 'skip-wake-covered');
});

test('decideStaleAction: needs-ceo-decision, no live wake -> skip-ceo-blocker', () => {
  const result = decideStaleAction({ hasLiveWake: false, hasCeoBlockerLabel: true, hasHoldLabel: false });
  assert.equal(result.action, 'skip-ceo-blocker');
});

test('decideStaleAction: tracking-parent-hold, real open sub-issues -> migrate-to-event-watch (platform#4994)', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'open' }, { number: 2, state: 'closed' }],
  });
  assert.equal(result.action, 'migrate-to-event-watch');
});

test('decideStaleAction: tracking-parent-hold, every sub-issue closed -> self-heal-close (hold yields to DoD)', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'closed' }, { number: 2, state: 'closed' }],
  });
  assert.equal(result.action, 'self-heal-close');
});

test('decideStaleAction: tracking-parent-hold, fetched sub-issue list truncated vs expected total -> escalate', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'closed' }],
    expectedTotal: 4,
  });
  assert.equal(result.action, 'escalate');
});

test('decideStaleAction: blocked with explicit parseable resume condition -> schedule-and-close', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: false,
    hasBlockedLabel: true,
    recentComments: [
      { body: 'Done: X. Left: Y. resume condition: fires 2026-12-09T00:00:00Z.', created_at: '2026-12-05T10:00:00Z' },
    ],
  });
  assert.equal(result.action, 'schedule-and-close');
  assert.equal(result.resumeCondition, '2026-12-09T00:00:00Z');
});

test('decideStaleAction: blocked with no parseable resume condition -> escalate, not a guessed dispatch', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: false,
    hasBlockedLabel: true,
    recentComments: [
      { body: 'Waiting on the CEO to decide something, no clear date.', created_at: '2026-12-05T10:00:00Z' },
    ],
  });
  assert.equal(result.action, 'escalate');
});

test('decideStaleAction: blocked, no comments at all -> escalate', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: false,
    hasBlockedLabel: true,
    recentComments: [],
  });
  assert.equal(result.action, 'escalate');
});

test('decideStaleAction: none of the above, genuinely idle -> dispatch (the safe default)', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: false,
    hasBlockedLabel: false,
  });
  assert.equal(result.action, 'dispatch');
});

test('decideStaleAction: tracking-parent-hold takes precedence over a blocked label also being present', () => {
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: false,
    hasHoldLabel: true,
    hasBlockedLabel: true,
    subIssues: [{ number: 1, state: 'open' }],
    recentComments: [],
  });
  assert.equal(result.action, 'migrate-to-event-watch');
});

test('decideStaleAction: tracking-parent-hold takes precedence over a live wake on the parent itself (tax-lane#3439 regression)', () => {
  // The exact bug shape: a held legacy parent kept rescheduling a wake on
  // itself every recheck, which used to short-circuit to skip-wake-covered
  // here and never reach the DoD re-check below -- letting it sit
  // open+held indefinitely despite platform#4994's 2h bar.
  const result = decideStaleAction({
    hasLiveWake: true,
    hasCeoBlockerLabel: false,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'open' }],
  });
  assert.equal(result.action, 'migrate-to-event-watch');
});

test('decideStaleAction: tracking-parent-hold + live wake, DoD actually met -> self-heal-close, not skip-wake-covered', () => {
  const result = decideStaleAction({
    hasLiveWake: true,
    hasCeoBlockerLabel: false,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'closed' }],
  });
  assert.equal(result.action, 'self-heal-close');
});

test('decideStaleAction: needs-ceo-decision still wins over tracking-parent-hold, even with open sub-issues (PR #5007 review)', () => {
  // The hold-before-wake reorder above must not also move hasHoldLabel
  // ahead of hasCeoBlockerLabel: a genuine CEO blocker on a held tracking
  // parent is not something this sweep second-guesses by running the
  // hold's own DoD re-check instead.
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: true,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'open' }],
  });
  assert.equal(result.action, 'skip-ceo-blocker');
});

test('decideStaleAction: needs-ceo-decision wins over tracking-parent-hold even when the hold DoD is already met', () => {
  // Same precedence, but with the DoD actually satisfied -- the CEO
  // blocker still wins; this sweep doesn't self-heal-close out from under
  // an explicit needs-ceo-decision.
  const result = decideStaleAction({
    hasLiveWake: false,
    hasCeoBlockerLabel: true,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'closed' }],
  });
  assert.equal(result.action, 'skip-ceo-blocker');
});

test('decideStaleAction: needs-ceo-decision + tracking-parent-hold + live wake all present -> CEO blocker still wins', () => {
  const result = decideStaleAction({
    hasLiveWake: true,
    hasCeoBlockerLabel: true,
    hasHoldLabel: true,
    subIssues: [{ number: 1, state: 'open' }],
  });
  assert.equal(result.action, 'skip-ceo-blocker');
});
