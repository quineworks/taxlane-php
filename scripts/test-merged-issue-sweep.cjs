'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');

const { decideIssueClose } = require('./merged-issue-sweep.cjs');

test('no candidate PRs -> shouldClose: false', () => {
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs: [] });
  assert.equal(result.shouldClose, false);
  assert.deepEqual(result.linkedPRs, []);
});

test('candidate PR mentions the issue but with no closing keyword -> shouldClose: false', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: true, state: 'MERGED', title: 'Related to #284', body: '' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, false);
  assert.match(result.reason, /No closing-keyword-linked/);
});

test('one same-repo closing PR, merged -> shouldClose: true', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: true, state: 'MERGED', title: 'Add push reminder', body: 'Closes #284' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, true);
  assert.match(result.reason, /quineworks\/tethra#300/);
  assert.equal(result.linkedPRs.length, 1);
});

test('one same-repo closing PR, still open -> shouldClose: false', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: false, state: 'OPEN', title: 'Add push reminder', body: 'Fixes #284' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, false);
  assert.match(result.reason, /not yet merged/);
  assert.match(result.reason, /OPEN/);
});

test('two closing PRs, one merged one still open -> shouldClose: false (partial progress)', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: true, state: 'MERGED', title: 'Client half', body: 'Refs #284' },
    { number: 301, repo: 'quineworks/tethra', merged: false, state: 'OPEN', title: 'Backend half', body: 'Closes #284' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, false);
});

test('two closing PRs, both merged -> shouldClose: true, both listed', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: true, state: 'MERGED', title: 'Client half', body: 'Closes #284' },
    { number: 301, repo: 'quineworks/tethra', merged: true, state: 'MERGED', title: 'Backend half', body: 'Resolves #284' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, true);
  assert.match(result.reason, /#300/);
  assert.match(result.reason, /#301/);
});

test('cross-repo closing PR via owner/repo#NNN syntax, merged -> shouldClose: true', () => {
  const candidatePRs = [
    { number: 50, repo: 'quineworks/platform', merged: true, state: 'MERGED', title: 'Shared infra fix', body: 'Closes quineworks/tethra#284' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, true);
  assert.match(result.reason, /quineworks\/platform#50/);
});

test('cross-repo PR referencing a same-numbered issue in its OWN repo is not a false match', () => {
  // PR lives in platform and writes bare "Closes #284" -- that closes
  // platform#284, not our tethra#284, even though the numbers collide.
  const candidatePRs = [
    { number: 60, repo: 'quineworks/platform', merged: true, state: 'MERGED', title: 'Unrelated fix', body: 'Closes #284' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, false);
});

test('platform#4914: issue reopened after its linked PR merged (scheduled-wake resume race) -> shouldClose: false', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: true, state: 'MERGED', mergedAt: '2026-12-01T00:00:00Z', title: 'First pass', body: 'Closes #284' },
  ];
  const result = decideIssueClose({
    issueRepo: 'quineworks/tethra',
    issueNumber: 284,
    candidatePRs,
    reopenedAt: '2026-12-04T10:00:00Z',
  });
  assert.equal(result.shouldClose, false);
  assert.match(result.reason, /reopened/);
});

test('platform#4914: issue reopened, then a NEW linked PR merges after the reopen -> shouldClose: true', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: true, state: 'MERGED', mergedAt: '2026-12-01T00:00:00Z', title: 'First pass', body: 'Closes #284' },
    { number: 310, repo: 'quineworks/tethra', merged: true, state: 'MERGED', mergedAt: '2026-12-04T12:00:00Z', title: 'Follow-up after resume', body: 'Closes #284' },
  ];
  const result = decideIssueClose({
    issueRepo: 'quineworks/tethra',
    issueNumber: 284,
    candidatePRs,
    reopenedAt: '2026-12-04T10:00:00Z',
  });
  assert.equal(result.shouldClose, true);
});

test('platform#4914: no reopenedAt supplied (never reopened) -> original merged-means-close behavior unchanged', () => {
  const candidatePRs = [
    { number: 300, repo: 'quineworks/tethra', merged: true, state: 'MERGED', mergedAt: '2026-12-01T00:00:00Z', title: 'First pass', body: 'Closes #284' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, true);
});

test('explicit non-closing marker (Related to) does not count even if another keyword word appears nearby', () => {
  const candidatePRs = [
    { number: 70, repo: 'quineworks/tethra', merged: true, state: 'MERGED', title: 'Partial work', body: 'Related to #284 — follow-up still needed.' },
  ];
  const result = decideIssueClose({ issueRepo: 'quineworks/tethra', issueNumber: 284, candidatePRs });
  assert.equal(result.shouldClose, false);
});
