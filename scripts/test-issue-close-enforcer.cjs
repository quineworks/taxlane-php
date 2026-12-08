'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');

const { decideMultiPrFlag, extractReferencedCandidates } = require('./issue-close-enforcer.cjs');

function candidatesOf(result) {
  return result
    .map((c) => `${c.repo}#${c.number}`)
    .sort();
}

test('extractReferencedCandidates: same shape as tethra#284 self-report comment', () => {
  const result = extractReferencedCandidates(
    ['Client: #292... Backend: quineworks/platform#4876...'],
    'quineworks/tethra'
  );
  assert.deepEqual(candidatesOf(result), ['quineworks/platform#4876', 'quineworks/tethra#292']);
});

test('extractReferencedCandidates: dedupes the same reference across multiple texts', () => {
  const result = extractReferencedCandidates(
    ['See #292 for the client half.', 'Still #292, nothing new.'],
    'quineworks/tethra'
  );
  assert.deepEqual(candidatesOf(result), ['quineworks/tethra#292']);
});

test('extractReferencedCandidates: skips "PR #NNN" mentions and fenced code', () => {
  const result = extractReferencedCandidates(
    ['PR #292 is the client half.', '```\n#999 is just example text\n```'],
    'quineworks/tethra'
  );
  assert.deepEqual(candidatesOf(result), []);
});

test('extractReferencedCandidates: null/undefined texts are ignored, not thrown on', () => {
  const result = extractReferencedCandidates([null, undefined, 'See #1.'], 'quineworks/tethra');
  assert.deepEqual(candidatesOf(result), ['quineworks/tethra#1']);
});

test('decideMultiPrFlag: target is a PR, not an issue -> never flagged', () => {
  const { shouldFlag } = decideMultiPrFlag({
    issueState: 'open',
    issuePullRequest: true,
    referencedPRs: [{ repo: 'quineworks/tethra', number: 292, merged: true }],
  });
  assert.equal(shouldFlag, false);
});

test('decideMultiPrFlag: issue already closed -> nothing to flag', () => {
  const { shouldFlag } = decideMultiPrFlag({
    issueState: 'closed',
    issuePullRequest: false,
    referencedPRs: [{ repo: 'quineworks/tethra', number: 292, merged: true }],
  });
  assert.equal(shouldFlag, false);
});

test('decideMultiPrFlag: no other PR referenced -> marker is deliberate, not a leak', () => {
  const { shouldFlag, reason } = decideMultiPrFlag({
    issueState: 'open',
    issuePullRequest: false,
    referencedPRs: [],
  });
  assert.equal(shouldFlag, false);
  assert.match(reason, /deliberate, not a leak/);
});

test('decideMultiPrFlag: one referenced PR still open -> not flagged yet', () => {
  const { shouldFlag, reason } = decideMultiPrFlag({
    issueState: 'open',
    issuePullRequest: false,
    referencedPRs: [
      { repo: 'quineworks/tethra', number: 292, merged: true },
      { repo: 'quineworks/platform', number: 4876, merged: false },
    ],
  });
  assert.equal(shouldFlag, false);
  assert.match(reason, /quineworks\/platform#4876/);
});

test('decideMultiPrFlag: tethra#284 shape, both PRs merged -> flagged', () => {
  const { shouldFlag, reason } = decideMultiPrFlag({
    issueState: 'open',
    issuePullRequest: false,
    referencedPRs: [
      { repo: 'quineworks/tethra', number: 292, merged: true },
      { repo: 'quineworks/platform', number: 4876, merged: true },
    ],
  });
  assert.equal(shouldFlag, true);
  assert.match(reason, /quineworks\/tethra#292/);
  assert.match(reason, /quineworks\/platform#4876/);
});

test('decideMultiPrFlag: single referenced PR, already merged -> flagged', () => {
  const { shouldFlag } = decideMultiPrFlag({
    issueState: 'open',
    issuePullRequest: false,
    referencedPRs: [{ repo: 'quineworks/tethra', number: 292, merged: true }],
  });
  assert.equal(shouldFlag, true);
});
