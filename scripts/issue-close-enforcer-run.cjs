'use strict';

// Live glue for `issue-close-enforcer.yml`'s merge-triggered scan. Pure
// decision logic lives in `issue-close-enforcer.cjs` (fixture-tested by
// `test-issue-close-enforcer.cjs`); this file shells out to `gh` for real
// repo/PR/issue state and acts on the decision — same split
// `merged-issue-sweep.cjs`/`-run.cjs` and
// `tracking-parent-auto-closer.cjs`/`.yml` already use.
//
// `scan()` reproduces two independent things the workflow has always
// extracted from a merged PR's own title+body:
//   - same-repo bare `#NNN` mentions with NO marker at all ("leaked" —
//     category A, #522, unchanged): flagged outright if still open.
//   - same-repo or cross-repo mentions covered by an explicit
//     non-closing marker (Refs/Related to/etc. — category B/C,
//     platform#4906, new): these were always "deliberate, not a leak" on
//     their own, but a ticket legitimately split across 2+ PRs needs some
//     reliable path to a close-confirmation once the last of them lands.
//     For each such candidate, this re-derives the full set of PRs the
//     *issue's own* body/comments reference (not the merging PR's) and
//     flags only when every one of them has merged.
// `run()` then flags (or skips, if already flagged) whatever `scan()`
// found, using the same `needs-close-check` label + comment shape
// `issue-close-enforcer.yml` has always used, and returns the formatted
// `repo#number` (or bare `#number` for the current repo, unchanged) list
// for the `cto` triage enqueue step.
const { execFileSync } = require('child_process');
const { extractCandidateNumbers, collectCovered, NON_CLOSING_MARKER } = require('./closing-keyword-utils.cjs');
const { decideMultiPrFlag, extractReferencedCandidates, stripCode } = require('./issue-close-enforcer.cjs');

// Bounded retry-with-backoff on transient GitHub API 5xx only — same shape
// `merged-issue-sweep-run.cjs`'s own `gh()` helper uses (#2195).
function gh(args) {
  for (let attempt = 1; attempt <= 5; attempt += 1) {
    try {
      return execFileSync('gh', args, { encoding: 'utf8' });
    } catch (e) {
      const transient = /HTTP 5\d\d/.test(String(e.stderr || e.message || ''));
      if (!transient || attempt === 5) throw e;
      execFileSync('sleep', [String(attempt * 3)]);
    }
  }
  return undefined;
}

function resolveIssue(repo, number) {
  try {
    return JSON.parse(gh(['api', `repos/${repo}/issues/${number}`]));
  } catch (e) {
    return null; // unresolved (404/403/deleted) -- nothing this workflow can act on.
  }
}

function fetchAllComments(repo, number) {
  const comments = [];
  let page = 1;
  for (;;) {
    const batch = JSON.parse(gh([
      'api', `repos/${repo}/issues/${number}/comments`,
      '-X', 'GET',
      '-f', 'per_page=100',
      '-f', `page=${page}`,
    ]));
    comments.push(...batch);
    if (batch.length < 100) break;
    page += 1;
  }
  return comments;
}

function resolveReferencedPRs(candidates) {
  const seen = new Set();
  const resolved = [];
  for (const cand of candidates) {
    const key = `${cand.repo}#${cand.number}`;
    if (seen.has(key)) continue;
    seen.add(key);
    const data = resolveIssue(cand.repo, cand.number);
    if (!data || !data.pull_request) continue; // unresolved, or an issue (not a PR) -- not a referenced PR.
    resolved.push({ repo: cand.repo, number: cand.number, merged: data.pull_request.merged_at != null });
  }
  return resolved;
}

function scanBareMentions({ currentRepo, candidateNumbers, markerNumbers }) {
  const leaked = [];
  for (const n of candidateNumbers) {
    if (markerNumbers.has(n)) continue; // covered by an explicit marker -- handled separately below.
    const data = resolveIssue(currentRepo, n);
    if (!data || data.pull_request) continue;
    if (data.state === 'open') leaked.push({ repo: currentRepo, number: n, kind: 'bare' });
  }
  return leaked;
}

function scanMultiPrCandidates(candidates) {
  const flags = [];
  const seen = new Set();
  for (const { repo, number } of candidates) {
    const key = `${repo}#${number}`;
    if (seen.has(key)) continue;
    seen.add(key);

    const issue = resolveIssue(repo, number);
    if (!issue || issue.pull_request || issue.state !== 'open') continue;

    const comments = fetchAllComments(repo, number);
    const texts = [issue.body, ...comments.map((c) => c.body)];
    const referencedCandidates = extractReferencedCandidates(texts, repo);
    const referencedPRs = resolveReferencedPRs(referencedCandidates);

    const { shouldFlag, reason } = decideMultiPrFlag({
      issueState: issue.state,
      issuePullRequest: Boolean(issue.pull_request),
      referencedPRs,
    });
    if (shouldFlag) {
      flags.push({
        repo,
        number,
        kind: 'multi-pr',
        reason,
        mergedPRs: referencedPRs.map((pr) => `${pr.repo}#${pr.number}`),
      });
    }
  }
  return flags;
}

// scan({ currentRepo, prTitle, prBody }) -> candidate[], each
// `{ repo, number, kind: 'bare'|'multi-pr', mergedPRs? }`.
function scan({ currentRepo, prTitle, prBody }) {
  const text = stripCode(`${prTitle || ''}\n${prBody || ''}`);
  const currentRepoName = currentRepo && currentRepo.includes('/') ? currentRepo.split('/').pop() : currentRepo;
  const candidates = extractCandidateNumbers(text, currentRepoName);
  const marker = collectCovered(text, NON_CLOSING_MARKER);

  const leaked = scanBareMentions({
    currentRepo,
    candidateNumbers: candidates.sameRepo,
    markerNumbers: marker.sameRepo,
  });

  const multiPrCandidates = [];
  for (const n of marker.sameRepo) multiPrCandidates.push({ repo: currentRepo, number: n });
  for (const [repo, nums] of marker.crossRepo) {
    for (const n of nums) multiPrCandidates.push({ repo, number: n });
  }
  const flagged = scanMultiPrCandidates(multiPrCandidates);

  return [...leaked, ...flagged];
}

function alreadyFlagged(repo, number) {
  try {
    const labels = gh([
      'issue', 'view', String(number), '--repo', repo, '--json', 'labels', '--jq', '[.labels[].name] | join(",")',
    ]).trim();
    return `,${labels},`.includes(',needs-close-check,');
  } catch (e) {
    return false; // degrades gracefully -- same as the dedupe check this replaces always has.
  }
}

function ensureLabel(repo) {
  gh([
    'label', 'create', 'needs-close-check',
    '--repo', repo,
    '--color', 'fbca04',
    '--description', 'Merged PR had no closing keyword; issue still open. Flagged by issue-close-enforcer.yml (#522)',
    '--force',
  ]);
}

function flagIssue({ repo, number, kind, mergedPRs, prUrl, currentRepo }) {
  if (repo !== currentRepo) ensureLabel(repo); // current repo's own label is already ensured upstream.
  gh(['issue', 'edit', String(number), '--repo', repo, '--add-label', 'needs-close-check']);
  const body = kind === 'bare'
    ? `Merged PR ${prUrl} references this issue but it's still open, and the PR carried no closing ` +
      'keyword (Closes/Fixes/Resolves #NNN) — see #522. Routing to `cto` to confirm whether this is ' +
      'actually done and should close, or genuinely still open (partial-progress PR).'
    : `Merged PR ${prUrl} references this issue via a non-closing marker (Refs/Related to/etc.), and ` +
      `every other PR this issue's own body/comments reference has now also merged (${mergedPRs.join(', ')}) ` +
      '— see platform#4906. This looks like a multi-PR/cross-repo ticket whose scope is now fully ' +
      'delivered. Routing to `cto` to confirm whether this should close, or genuinely still has more ' +
      'scope left (the marker was deliberate for a different reason).';
  gh(['issue', 'comment', String(number), '--repo', repo, '--body', body]);
  return repo === currentRepo ? `#${number}` : `${repo}#${number}`;
}

// run({ currentRepo, prTitle, prBody, prUrl }) -> string[] of newly-flagged
// issues, each formatted `#NNN` (current repo) or `owner/repo#NNN`
// (cross-repo), ready to join into the triage-enqueue message.
function run({ currentRepo, prTitle, prBody, prUrl }) {
  const candidates = scan({ currentRepo, prTitle, prBody });
  const newlyFlagged = [];
  for (const c of candidates) {
    if (alreadyFlagged(c.repo, c.number)) {
      console.log(`${c.repo}#${c.number} already flagged — skipping duplicate.`);
      continue;
    }
    newlyFlagged.push(flagIssue({ ...c, prUrl, currentRepo }));
  }
  return newlyFlagged;
}

module.exports = { scan, run };

if (require.main === module) {
  try {
    const newlyFlagged = run({
      currentRepo: process.env.REPO,
      prTitle: process.env.PR_TITLE,
      prBody: process.env.PR_BODY,
      prUrl: process.env.PR_URL,
    });
    console.log(newlyFlagged.length > 0
      ? `Flagged: ${newlyFlagged.join(', ')}`
      : 'Nothing to flag.');
    const fs = require('fs');
    fs.appendFileSync(process.env.GITHUB_OUTPUT, `newly_flagged=${newlyFlagged.join(',')}\n`);
  } catch (e) {
    console.error(e);
    process.exit(1);
  }
}
