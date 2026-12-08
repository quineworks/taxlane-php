'use strict';

// platform#4907: live entrypoint for `merged-issue-sweep.yml`'s scheduled
// safety-net sweep. Pure decision logic lives in `merged-issue-sweep.cjs`
// (fixture-tested by `test-merged-issue-sweep.cjs`); this file is the
// "live glue" half — shells out to `gh` for real repo state — same split
// `status-sync-run.cjs` already uses for the same reason.
//
// run({ repo }): scans every open issue in `repo`, finds the ones whose
// closing-keyword-linked PRs (via GraphQL `CrossReferencedEvent`, same
// closing-keyword text detection `decideIssueClose()` runs) have *all*
// merged, and closes them. Returns `{ closed, failed }` so the calling
// workflow can alert (enqueue a `cto` triage job) on anything it found
// closeable but couldn't actually close — item 4 of #4907's spec.
const { execFileSync } = require('child_process');
const { decideIssueClose } = require('./merged-issue-sweep.cjs');

// Bounded retry-with-backoff on transient GitHub API 5xx only — same shape
// as status-sync-run.cjs's own `gh()` helper, same rationale (#2195).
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

function fetchOpenIssues(repo) {
  const issues = [];
  let page = 1;
  for (;;) {
    const out = gh([
      'api', `repos/${repo}/issues`,
      '-X', 'GET',
      '-f', 'state=open',
      '-f', 'per_page=100',
      '-f', `page=${page}`,
    ]);
    const batch = JSON.parse(out).filter((i) => !i.pull_request);
    issues.push(...batch);
    if (batch.length < 100) break;
    page += 1;
  }
  return issues;
}

// GraphQL CrossReferencedEvent is GitHub's own native "this PR mentions
// this issue" link, regardless of which repo the PR lives in — the
// candidate-discovery mechanism, same role GitHub's Sub-issues API plays
// for tracking-parent-auto-closer.yml. Whether a given candidate is a
// *closing* reference (not a bare mention) is then decided by
// `decideIssueClose()`'s own text scan, not by this query.
function fetchCandidatePRs(repo, issueNumber) {
  const [owner, name] = repo.split('/');
  const prs = [];
  let after = null;
  const query = `query($owner:String!,$name:String!,$number:Int!,$after:String){
    repository(owner:$owner,name:$name){
      issue(number:$number){
        timelineItems(first:100, after:$after, itemTypes:[CROSS_REFERENCED_EVENT]){
          pageInfo { hasNextPage endCursor }
          nodes {
            __typename
            ... on CrossReferencedEvent {
              source {
                __typename
                ... on PullRequest {
                  number
                  state
                  mergedAt
                  title
                  body
                  repository { nameWithOwner }
                }
              }
            }
          }
        }
      }
    }
  }`;

  for (;;) {
    const args = [
      'api', 'graphql',
      '-f', `query=${query}`,
      '-f', `owner=${owner}`,
      '-f', `name=${name}`,
      '-F', `number=${issueNumber}`,
    ];
    if (after) args.push('-f', `after=${after}`);
    const out = gh(args);
    const timelineItems = JSON.parse(out).data.repository.issue.timelineItems;
    for (const node of timelineItems.nodes) {
      if (node.__typename !== 'CrossReferencedEvent') continue;
      const src = node.source;
      if (!src || src.__typename !== 'PullRequest') continue;
      prs.push({
        number: src.number,
        repo: src.repository.nameWithOwner,
        state: src.state,
        merged: src.state === 'MERGED',
        mergedAt: src.mergedAt,
        title: src.title,
        body: src.body,
      });
    }
    if (!timelineItems.pageInfo.hasNextPage) break;
    after = timelineItems.pageInfo.endCursor;
  }
  return prs;
}

// Most recent `reopened` timeline timestamp for the issue, or null if it's
// never been reopened. Only called once an issue's linked PRs already all
// look merged (see run() below) -- the common case (never reopened) skips
// this call entirely, so the sweep's steady-state API cost is unchanged.
function fetchLastReopenedAt(repo, issueNumber) {
  let lastReopenedAt = null;
  let page = 1;
  for (;;) {
    const out = gh([
      'api', `repos/${repo}/issues/${issueNumber}/events`,
      '-X', 'GET',
      '-f', 'per_page=100',
      '-f', `page=${page}`,
    ]);
    const batch = JSON.parse(out);
    for (const event of batch) {
      if (event.event === 'reopened' && (!lastReopenedAt || event.created_at > lastReopenedAt)) {
        lastReopenedAt = event.created_at;
      }
    }
    if (batch.length < 100) break;
    page += 1;
  }
  return lastReopenedAt;
}

async function run({ repo }) {
  const openIssues = fetchOpenIssues(repo);
  console.log(`${repo}: ${openIssues.length} open issue(s) to check.`);

  const closed = [];
  const failed = [];

  for (const issue of openIssues) {
    // tracking-parent-auto-closer.yml (#561) already owns this exact
    // closing decision for a tracking parent via its sub-issues list, with
    // its own deliberate hold escape hatch -- a parent held open on
    // purpose shouldn't get closed out from under that just because some
    // PR happened to carry a closing-keyword reference to it too.
    if ((issue.labels || []).some((l) => l.name === 'tracking-parent-hold')) {
      continue;
    }

    const candidatePRs = fetchCandidatePRs(repo, issue.number);
    const precheck = decideIssueClose({ issueRepo: repo, issueNumber: issue.number, candidatePRs });
    if (!precheck.shouldClose) continue;

    // platform#4914 review: only fetch reopened-at once we already know
    // every linked PR is merged (precheck.shouldClose) -- the race this
    // guards against (a scheduled wake reopening the issue to resume real
    // work after its old linked PR already merged) only matters in that
    // case.
    const reopenedAt = fetchLastReopenedAt(repo, issue.number);
    const { shouldClose, reason, linkedPRs } = decideIssueClose({
      issueRepo: repo,
      issueNumber: issue.number,
      candidatePRs,
      reopenedAt,
    });

    if (!shouldClose) continue;

    const prList = linkedPRs.map((pr) => `${pr.repo}#${pr.number}`).join(', ');
    console.log(`${repo}#${issue.number}: ${reason}`);

    try {
      gh([
        'issue', 'close', String(issue.number),
        '--repo', repo,
        '--comment',
        `All closing-keyword-linked PR(s) have merged (${prList}) but this issue was still open — ` +
          'closed by the scheduled safety-net sweep (merged-issue-sweep.yml, platform#4907: CEO standing ' +
          'rule, a ticket whose work has fully merged must never stay open).',
      ]);
      closed.push({ number: issue.number, prList });
    } catch (e) {
      console.log(`::error::Could not close ${repo}#${issue.number} despite all linked PR(s) merged (${prList}): ${e.message}`);
      failed.push({ number: issue.number, prList, error: e.message });
    }
  }

  return { closed, failed };
}

module.exports = { run };

if (require.main === module) {
  const repo = process.env.REPO;
  run({ repo }).then(({ closed, failed }) => {
    console.log(`Closed ${closed.length} issue(s). Failed to close ${failed.length} issue(s).`);
    const fs = require('fs');
    // base64'd: a failed PR's title/reason text is arbitrary PR content and
    // could contain a newline, which would corrupt GITHUB_OUTPUT's
    // one-line-per-value format if written raw.
    const encoded = Buffer.from(JSON.stringify(failed), 'utf8').toString('base64');
    fs.appendFileSync(process.env.GITHUB_OUTPUT, `failed_b64=${encoded}\n`);
    if (failed.length > 0) {
      process.exitCode = 1;
    }
  }).catch((e) => {
    console.error(e);
    process.exit(1);
  });
}
