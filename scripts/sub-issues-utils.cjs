'use strict';

// platform#4964 (part 1/4, prerequisite for stale-open-issue-sweep.yml):
// extracted from the byte-identical inline copies `tracking-parent-auto-
// closer.yml` and `tracking-parent-hold-guard.yml` each carried in their
// heredoc'd Node scripts. Pure extraction -- signatures and behavior are
// unchanged, so both workflows' own fixture tests
// (`test-tracking-parent-auto-closer.cjs`/`test-tracking-parent-hold-
// guard.cjs`) still pass unmodified. `scripts/stale-open-issue-sweep-run.cjs`
// is the third caller this module exists to serve, so the fetch logic has a
// single source of truth instead of a third hand-copy.
const { execFileSync } = require('child_process');

// Paginates `GET repos/{ownerRepo}/issues/{number}/sub_issues`. Caller is
// expected to run this under a token with cross-repo read access (the
// org-wide PAT from the secrets broker) -- see platform#4294/#4301 for why
// the plain per-run `github.token` silently under-counts a cross-repo
// tracking parent's children.
function fetchAllSubIssues(ownerRepo, number) {
  const issues = [];
  let page = 1;
  for (;;) {
    const out = execFileSync('gh', [
      'api',
      `repos/${ownerRepo}/issues/${number}/sub_issues`,
      '-X', 'GET',
      '-f', 'per_page=100',
      '-f', `page=${page}`,
    ], { encoding: 'utf8' });
    const batch = JSON.parse(out);
    issues.push(...batch);
    if (batch.length < 100) break;
    page += 1;
  }
  return issues;
}

// The parent's true linked sub-issue count via GraphQL
// `subIssuesSummary.total` -- unaffected by the REST endpoint's cross-repo
// token-scope truncation (platform#1064), so it's fetched purely to
// sanity-check `fetchAllSubIssues()`'s list length before trusting it as
// complete.
function fetchExpectedTotal(ownerRepo, number) {
  const [owner, repo] = ownerRepo.split('/');
  const query = 'query($owner:String!,$repo:String!,$number:Int!){ ' +
    'repository(owner:$owner,name:$repo){ issue(number:$number){ ' +
    'subIssuesSummary { total } } } }';
  const out = execFileSync('gh', [
    'api', 'graphql',
    '-f', `query=${query}`,
    '-f', `owner=${owner}`,
    '-f', `repo=${repo}`,
    '-F', `number=${number}`,
  ], { encoding: 'utf8' });
  return JSON.parse(out).data.repository.issue.subIssuesSummary.total;
}

module.exports = { fetchAllSubIssues, fetchExpectedTotal };
