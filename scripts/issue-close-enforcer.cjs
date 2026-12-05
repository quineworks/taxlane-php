'use strict';

// platform#4906: extends issue-close-enforcer.yml (#522) to catch a ticket
// whose scope is split across 2+ PRs (same-repo or cross-repo), each of
// which deliberately uses a non-closing marker (Refs/Related to/etc.)
// rather than a closing keyword since no single PR alone resolves the
// issue — tethra#284 sat open ~19h after both its PRs merged because
// neither of this workflow's existing mechanisms catches that shape:
// GitHub's own keyword-close never fires (no PR said Closes), and the
// workflow's post-merge scan treats a marker-covered mention as
// "deliberate, not a leak" with no re-check of whether the issue's *other*
// referenced PRs have since merged too.
//
// This module holds the pure decision logic (fixture-tested by
// `test-issue-close-enforcer.cjs`); `issue-close-enforcer-run.cjs` is the
// live glue that shells out to `gh` to gather `referencedPRs` and act on
// the decision — same split `merged-issue-sweep.cjs`/
// `merged-issue-sweep-run.cjs` and `tracking-parent-auto-closer.cjs`/
// `.yml` already use.
const { extractCandidateNumbers } = require('./closing-keyword-utils.cjs');

function stripCode(t) {
  return String(t || '').replace(/```[\s\S]*?```/g, ' ').replace(/`[^`]*`/g, ' ');
}

// Extracts every PR-looking reference (bare `#NNN`, scoped to
// `defaultRepo`, plus true `owner/repo#NNN` cross-repo syntax) out of
// arbitrary issue text (its own body plus every comment) — the same shape
// #284's own self-reported comment used ("Client: #292... Backend:
// quineworks/platform#4876"). Reuses `closing-keyword-utils.cjs`'s own
// `extractCandidateNumbers()`, just pointed at an *issue's* text instead
// of a PR's.
//
// Returns a de-duplicated `{ repo, number }[]`, `repo` always fully
// qualified as `owner/repo` (bare mentions resolved against
// `defaultRepo`).
function extractReferencedCandidates(texts, defaultRepo) {
  const currentRepoName = defaultRepo && defaultRepo.includes('/') ? defaultRepo.split('/').pop() : defaultRepo;
  const sameRepo = new Set();
  const crossRepo = new Map();
  for (const text of Array.isArray(texts) ? texts : []) {
    const result = extractCandidateNumbers(stripCode(text), currentRepoName);
    for (const n of result.sameRepo) sameRepo.add(n);
    for (const [repo, nums] of result.crossRepo) {
      if (!crossRepo.has(repo)) crossRepo.set(repo, new Set());
      for (const n of nums) crossRepo.get(repo).add(n);
    }
  }
  const candidates = [];
  for (const n of sameRepo) candidates.push({ repo: defaultRepo, number: n });
  for (const [repo, nums] of crossRepo) {
    for (const n of nums) candidates.push({ repo, number: n });
  }
  return candidates;
}

// decideMultiPrFlag({ issueState, issuePullRequest, referencedPRs }) ->
//   { shouldFlag, reason }
//
// `referencedPRs`: every PR the issue's own body/comments reference (by
// `#NNN`/`owner/repo#NNN`), each already resolved to
// `{ repo, number, merged }`. Flags only when the target is actually an
// open issue (not a PR) and names at least one other PR, all of which have
// merged — an issue mentioning no other PR, or still waiting on one, keeps
// today's behavior unchanged (the marker is deliberate, not a leak).
function decideMultiPrFlag({ issueState, issuePullRequest, referencedPRs }) {
  if (issuePullRequest) {
    return { shouldFlag: false, reason: 'Target is a pull request, not an issue.' };
  }
  if (issueState !== 'open') {
    return { shouldFlag: false, reason: 'Issue is not open.' };
  }
  const prs = Array.isArray(referencedPRs) ? referencedPRs : [];
  if (prs.length === 0) {
    return {
      shouldFlag: false,
      reason: 'No other PR referenced in the issue body/comments — marker is deliberate, not a leak.',
    };
  }
  const unmerged = prs.filter((pr) => !pr.merged);
  if (unmerged.length > 0) {
    const list = unmerged.map((pr) => `${pr.repo}#${pr.number}`).join(', ');
    return { shouldFlag: false, reason: `Referenced PR(s) not yet merged: ${list}.` };
  }
  const mergedList = prs.map((pr) => `${pr.repo}#${pr.number}`).join(', ');
  return { shouldFlag: true, reason: `All referenced PR(s) have merged: ${mergedList}.` };
}

module.exports = { decideMultiPrFlag, extractReferencedCandidates, stripCode };
