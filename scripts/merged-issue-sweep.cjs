'use strict';

// platform#4907 (CEO standing rule, 2026-12-04, permanent): a ticket whose
// work has fully merged must never stay open — tethra#284 sat open ~19h
// after its linked PRs merged, only closed via a manual follow-up job.
// `issue-close-enforcer.yml` (#522) already catches the common case
// event-driven on a single PR's merge, scanning *that PR's own* title/body
// for closing-keyword references and routing to a `cto` triage job rather
// than auto-closing (a PR can legitimately be partial progress, so that
// one needs a human-shaped judgment call). This module is the pure
// decision logic for the separate, scheduled safety-net sweep
// (`merged-issue-sweep.yml`) that runs the same closing-keyword detection
// in the opposite direction — from an *open issue*, over every PR that
// cross-references it — and finds the narrower, unambiguous case: every
// PR that closing-keyword-references this issue has already merged, with
// no "partial progress" ambiguity left once everything referencing it has
// landed, so no triage hop is needed before closing it.
//
// decideIssueClose({ issueRepo, issueNumber, candidatePRs, reopenedAt }) -> { shouldClose, reason, linkedPRs }
//
// candidatePRs: PRs that cross-reference this issue (e.g. via GraphQL
// `CrossReferencedEvent.source`), each `{ number, repo: "owner/repo",
// merged, state, mergedAt, title, body }`. Reuses `closing-keyword-utils.cjs`'s
// `collectCovered()`/`CLOSING_KEYWORD` — the exact same pattern
// `closing-keyword-check.yml`/`issue-close-enforcer.yml` already use —
// against each candidate's own title+body text, so only a PR that
// actually names this issue with a closing keyword (not a bare mention)
// counts as "linked".
//
// reopenedAt (ISO string, optional): the issue's own most recent `reopened`
// timeline timestamp. platform#4914 review: a scheduled wake resuming
// ordinary work (`_scheduled_wake_fire` in services/telegram-webhook/
// handler.py) reopens an issue whose prior closing-keyword-linked PR is
// already merged — that reopen is the deliberate signal that there's real
// follow-up work left, not evidence the issue should stay closed. Without
// this check, the next sweep tick (<=20 min later) would see "all linked
// PRs merged" and race-close it out from under the just-dispatched role.
// So: only close if the most recent linked-PR merge happened AFTER the
// issue's last reopen — i.e. a merge actually caught up to the reopened
// work. If the issue was reopened after every linked merge, something
// (a scheduled wake, a human) decided there's still work to do despite
// those old merges, and the sweep defers to that.
const { collectCovered, CLOSING_KEYWORD } = require('./closing-keyword-utils.cjs');

function stripCode(t) {
  return t.replace(/```[\s\S]*?```/g, ' ').replace(/`[^`]*`/g, ' ');
}

function prCoversIssue(pr, issueRepoLower, issueNumber) {
  const text = stripCode(`${pr.title || ''}\n${pr.body || ''}`);
  const covered = collectCovered(text, CLOSING_KEYWORD);
  const prRepoLower = String(pr.repo || '').toLowerCase();
  if (prRepoLower === issueRepoLower) {
    return covered.sameRepo.has(issueNumber);
  }
  const crossSet = covered.crossRepo.get(issueRepoLower);
  return crossSet ? crossSet.has(issueNumber) : false;
}

function decideIssueClose({ issueRepo, issueNumber, candidatePRs, reopenedAt }) {
  const prs = Array.isArray(candidatePRs) ? candidatePRs : [];
  const issueRepoLower = String(issueRepo || '').toLowerCase();

  const linkedPRs = prs.filter((pr) => prCoversIssue(pr, issueRepoLower, issueNumber));

  if (linkedPRs.length === 0) {
    return { shouldClose: false, reason: 'No closing-keyword-linked PR found.', linkedPRs };
  }

  const unmerged = linkedPRs.filter((pr) => !pr.merged);
  if (unmerged.length > 0) {
    const list = unmerged.map((pr) => `${pr.repo}#${pr.number} (${pr.state})`).join(', ');
    return { shouldClose: false, reason: `Linked PR(s) not yet merged: ${list}.`, linkedPRs };
  }

  const mergedList = linkedPRs.map((pr) => `${pr.repo}#${pr.number}`).join(', ');

  if (reopenedAt) {
    const reopenedTime = new Date(reopenedAt).getTime();
    const mergeTimes = linkedPRs.map((pr) => new Date(pr.mergedAt).getTime()).filter((t) => !Number.isNaN(t));
    const lastMergeTime = mergeTimes.length > 0 ? Math.max(...mergeTimes) : -Infinity;
    if (!(lastMergeTime > reopenedTime)) {
      return {
        shouldClose: false,
        reason:
          `Issue was reopened (${reopenedAt}) after its linked PR(s) merged (${mergedList}) -- ` +
          'treating the reopen as a deliberate resume (e.g. a scheduled wake) rather than re-closing it.',
        linkedPRs,
      };
    }
  }

  return { shouldClose: true, reason: `All closing-keyword-linked PR(s) merged: ${mergedList}.`, linkedPRs };
}

module.exports = { decideIssueClose };
