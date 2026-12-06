'use strict';

// platform#4964 (sub-issue of #4963): live entrypoint for
// `stale-open-issue-sweep.yml`'s scheduled, fleet-wide sweep over every
// open issue. Pure decision logic lives in `stale-open-issue-sweep.cjs`
// (fixture-tested by `test-stale-open-issue-sweep.cjs`); this is the "live
// glue" half -- same split `merged-issue-sweep.cjs`/`merged-issue-sweep-
// run.cjs` (#4907) already use, for the same reason.
//
// run({ repo }): scans every open issue in `repo`, computes how long it's
// been idle from live GitHub activity, decides what to do via
// `decideStaleAction()`, and acts: skip (already covered), self-heal-close
// a done-but-held tracking parent, re-dispatch, schedule-and-close on an
// explicit resume condition, or escalate to `cto` when it can't safely
// classify. Returns `{ dispatched, closed, scheduled, escalated, failed }`
// -- `failed` is only populated when even the escalate path's own SQS
// enqueue fails, so the calling workflow has a backstop (same shape
// `merged-issue-sweep.yml`'s own `failed_b64`-gated step uses).
const { execFileSync } = require('child_process');
const { isStale, decideStaleAction } = require('./stale-open-issue-sweep.cjs');
const { fetchAllSubIssues, fetchExpectedTotal } = require('./sub-issues-utils.cjs');

const STALE_THRESHOLD_MS = 2 * 60 * 60 * 1000; // 2h, per #4963's own bar.
const WAKES_GROUP = 'quineworks-wakes';
const WAKES_LAMBDA_ARN = 'arn:aws:lambda:us-east-1:324568509417:function:quineworks-scheduler';
const WAKES_SCHEDULER_ROLE_ARN = 'arn:aws:iam::324568509417:role/quineworks-scheduler';
const WORK_QUEUE_URL = 'https://sqs.us-east-1.amazonaws.com/324568509417/quineworks-work';
const CHAT_ID = '1952896608,5209713934';
const ROLE_LABEL_RE = /^agent-[a-z-]+$/;

// Bounded retry-with-backoff on transient GitHub API 5xx only -- same
// shape as merged-issue-sweep-run.cjs's own `gh()` helper (#2195).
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

// Same idea, for `aws` calls: retry only on the service's own transient
// throttling/availability errors, not on a real permission/argument
// failure, which should surface immediately.
function awsCli(args) {
  for (let attempt = 1; attempt <= 5; attempt += 1) {
    try {
      return execFileSync('aws', args, { encoding: 'utf8' });
    } catch (e) {
      const transient = /Throttling|RequestLimitExceeded|ServiceUnavailable|InternalError/.test(
        String(e.stderr || e.message || ''),
      );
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

function fetchAllComments(repo, issueNumber) {
  const comments = [];
  let page = 1;
  for (;;) {
    const out = gh([
      'api', `repos/${repo}/issues/${issueNumber}/comments`,
      '-X', 'GET',
      '-f', 'per_page=100',
      '-f', `page=${page}`,
    ]);
    const batch = JSON.parse(out);
    comments.push(...batch);
    if (batch.length < 100) break;
    page += 1;
  }
  return comments;
}

function fetchAllEvents(repo, issueNumber) {
  const events = [];
  let page = 1;
  for (;;) {
    const out = gh([
      'api', `repos/${repo}/issues/${issueNumber}/events`,
      '-X', 'GET',
      '-f', 'per_page=100',
      '-f', `page=${page}`,
    ]);
    const batch = JSON.parse(out);
    events.push(...batch);
    if (batch.length < 100) break;
    page += 1;
  }
  return events;
}

// Any cross-reference counts as activity here -- unlike merged-issue-
// sweep-run.cjs's fetchCandidatePRs, this doesn't care whether the PR is a
// *closing* reference or merged, only that the timeline event itself
// happened, so only the event's own `createdAt` is fetched.
function fetchLastCrossReferencedAt(repo, issueNumber) {
  const [owner, name] = repo.split('/');
  let lastAt = null;
  let after = null;
  const query = `query($owner:String!,$name:String!,$number:Int!,$after:String){
    repository(owner:$owner,name:$name){
      issue(number:$number){
        timelineItems(first:100, after:$after, itemTypes:[CROSS_REFERENCED_EVENT]){
          pageInfo { hasNextPage endCursor }
          nodes {
            __typename
            ... on CrossReferencedEvent { createdAt }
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
      if (!lastAt || node.createdAt > lastAt) lastAt = node.createdAt;
    }
    if (!timelineItems.pageInfo.hasNextPage) break;
    after = timelineItems.pageInfo.endCursor;
  }
  return lastAt;
}

function latestLabelEventAt(events) {
  let lastAt = null;
  for (const event of events) {
    if (event.event !== 'labeled' && event.event !== 'unlabeled') continue;
    if (!lastAt || event.created_at > lastAt) lastAt = event.created_at;
  }
  return lastAt;
}

function computeLastActivityAt({ createdAt, lastCommentAt, lastLabelEventAt, lastCrossRefAt }) {
  const candidates = [lastCommentAt, lastLabelEventAt, lastCrossRefAt].filter(Boolean);
  if (candidates.length === 0) return createdAt;
  return candidates.reduce((max, t) => (new Date(t).getTime() > new Date(max).getTime() ? t : max));
}

// Mirrors `_scheduled_wake_parked_by_repo()` (services/telegram-webhook/
// handler.py, ~line 5669) -- same group, same Input JSON shape
// `agent/bin/schedule-wake` writes -- but this is Node/CLI, not the Python
// Lambda, so it's replicated rather than imported. One malformed/unreadable
// schedule must not blind the whole sweep (per-schedule catch); a failure
// listing the group at all fails safe to "nothing parked" for this run,
// same as the Python version returning {} on a bad list call.
function fetchWakeParkedSet() {
  const parked = new Set();
  let names;
  try {
    const out = awsCli(['scheduler', 'list-schedules', '--group-name', WAKES_GROUP, '--output', 'json']);
    names = (JSON.parse(out).Schedules || []).map((s) => s.Name);
  } catch (e) {
    console.log(`::warning::stale-open-issue-sweep: could not list schedules in ${WAKES_GROUP} -- treating no issue as wake-covered this run. ${e.message}`);
    return parked;
  }
  for (const name of names) {
    try {
      const out = awsCli(['scheduler', 'get-schedule', '--name', name, '--group-name', WAKES_GROUP, '--output', 'json']);
      const entry = JSON.parse(JSON.parse(out).Target.Input);
      const repo = entry.repo;
      const number = Number(entry.issue);
      if (!repo || Number.isNaN(number)) throw new Error('missing repo/issue in Input');
      parked.add(`${repo}#${number}`);
    } catch (e) {
      console.log(`::warning::stale-open-issue-sweep: could not read schedule '${name}' -- skipping it, continuing. ${e.message}`);
    }
  }
  return parked;
}

function roleFor(issue) {
  const roleLabel = (issue.labels || []).map((l) => l.name).find((name) => ROLE_LABEL_RE.test(name));
  return roleLabel ? roleLabel.slice('agent-'.length) : 'cto';
}

function issueSlug(repo, number) {
  return `stale-sweep-${repo.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-${number}`;
}

function enqueueWork({ role, context }) {
  const body = JSON.stringify({ role, context, chat_id: CHAT_ID, depth: 0 });
  awsCli(['sqs', 'send-message', '--queue-url', WORK_QUEUE_URL, '--message-body', body]);
}

// `agent/bin/schedule-wake` is the documented, only writer for a scheduled
// wake (docs/ARCHITECTURE.md's "Scheduled wakes" section) -- but it builds
// its Input JSON with python3 (its own header comment: "always present in
// the agent image"), and this workflow runs on the self-hosted CI runner
// (`ondemand-x86_64`), not inside an agent Fargate task. That runner has no
// python3 at all -- confirmed by three independent sibling workflows'
// own header comments (issue-close-enforcer.yml, qa-fixtures-check.yml,
// tracking-parent-hold-guard.yml: "Runner has node/jq/gh/aws, no python3"),
// which is exactly why every one of them heredocs Node instead of shelling
// out to a python-backed tool. Shelling out to `schedule-wake` here would
// therefore fail on every single invocation, not reuse it safely -- so
// this mirrors its exact Input payload shape and the same create+tag+
// read-after-write-verify call sequence in plain Node (JSON.stringify
// instead of python3's json.dumps is pure serialization, not business
// logic, so there's no meaningful drift risk this duplicates), rather than
// actually invoking the script. See this PR's description for the full
// reasoning.
function createWakeSchedule({ id, repo, issueNumber, role, resumeTask, wakeAt, pollAfter, maxRetries }) {
  const entry = {
    id,
    repo,
    issue: issueNumber,
    type: 'dispatch',
    role,
    // A raw newline would corrupt the comment/SQS rendering downstream --
    // same concern schedule-wake's own --resume-task validation guards
    // against, but here the source text is a pre-existing GitHub comment
    // body, not a fresh CLI argument, so it's sanitized rather than
    // rejected outright.
    resume_task: String(resumeTask).replace(/\r?\n/g, ' '),
    created_by: 'stale-open-issue-sweep',
    created_at: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
  };
  if (wakeAt) {
    entry.wake_at = wakeAt;
  } else {
    entry.poll_after = pollAfter;
    entry.max_retries = maxRetries;
    entry.retries = 0;
  }

  const scheduleAt = wakeAt || pollAfter;
  const scheduleExpression = `at(${scheduleAt.replace(/Z$/, '')})`;
  const target = JSON.stringify({ Arn: WAKES_LAMBDA_ARN, RoleArn: WAKES_SCHEDULER_ROLE_ARN, Input: JSON.stringify(entry) });

  awsCli([
    'scheduler', 'create-schedule',
    '--name', id,
    '--group-name', WAKES_GROUP,
    '--schedule-expression', scheduleExpression,
    '--flexible-time-window', '{"Mode":"OFF"}',
    '--target', target,
  ]);

  // Best-effort, same as schedule-wake's own tag-resource call -- the
  // durability guarantee is the get-schedule check below, not this.
  try {
    awsCli([
      'scheduler', 'tag-resource',
      '--resource-arn', `arn:aws:scheduler:us-east-1:324568509417:schedule/${WAKES_GROUP}/${id}`,
      '--tags', `Key=repo,Value=${repo}`, `Key=issue,Value=${issueNumber}`,
    ]);
  } catch (e) {
    console.log(`::warning::createWakeSchedule: tag-resource for '${id}' failed (non-fatal): ${e.message}`);
  }

  // Read-after-write check, same "schedule-wake succeeded means the wake
  // is actually live" durability guarantee the real CLI gives.
  awsCli(['scheduler', 'get-schedule', '--name', id, '--group-name', WAKES_GROUP]);
}

const TRACKING_PARENT_WATCHES_TABLE = 'quineworks-tracking-parent-watches';

// platform#4994: same role for the `migrate-to-event-watch` action that
// `createWakeSchedule()` above plays for `schedule-and-close` -- this
// mirrors `agent/bin/file-tracking-parent`'s own put-item + read-after-
// write get-item call sequence directly in Node (this runner has no
// python3 either, see createWakeSchedule()'s own header comment for why
// that CLI's python3-built JSON can't just be shelled out to here).
function createTrackingParentWatch({ repo, issueNumber }) {
  const id = `${repo}#${issueNumber}`;
  const item = JSON.stringify({
    id: { S: id },
    repo: { S: repo },
    number: { N: String(issueNumber) },
    created_at: { S: new Date().toISOString().replace(/\.\d+Z$/, 'Z') },
  });

  awsCli(['dynamodb', 'put-item', '--table-name', TRACKING_PARENT_WATCHES_TABLE, '--item', item]);

  // Read-after-write check, same durability guarantee add-commitment/
  // file-tracking-parent's own get-item gives.
  awsCli([
    'dynamodb', 'get-item',
    '--table-name', TRACKING_PARENT_WATCHES_TABLE,
    '--key', JSON.stringify({ id: { S: id } }),
    '--consistent-read',
  ]);
}

async function run({ repo }) {
  const openIssues = fetchOpenIssues(repo);
  console.log(`${repo}: ${openIssues.length} open issue(s) to check.`);

  const wakeParked = fetchWakeParkedSet();

  const dispatched = [];
  const closed = [];
  const scheduled = [];
  const migrated = [];
  const escalated = [];
  const failed = [];

  for (const issue of openIssues) {
    const url = issue.html_url || `https://github.com/${repo}/issues/${issue.number}`;
    try {
      const labels = (issue.labels || []).map((l) => l.name);
      const comments = fetchAllComments(repo, issue.number);
      const events = fetchAllEvents(repo, issue.number);
      const lastCrossRefAt = fetchLastCrossReferencedAt(repo, issue.number);
      const lastCommentAt = comments.length > 0
        ? comments.reduce((max, c) => (c.created_at > max ? c.created_at : max), comments[0].created_at)
        : null;
      const lastActivityAt = computeLastActivityAt({
        createdAt: issue.created_at,
        lastCommentAt,
        lastLabelEventAt: latestLabelEventAt(events),
        lastCrossRefAt,
      });

      if (!isStale({ lastActivityAt, now: new Date().toISOString(), thresholdMs: STALE_THRESHOLD_MS })) {
        continue;
      }

      const hasHoldLabel = labels.includes('tracking-parent-hold');
      let subIssues;
      let expectedTotal;
      if (hasHoldLabel) {
        subIssues = fetchAllSubIssues(repo, issue.number);
        expectedTotal = fetchExpectedTotal(repo, issue.number);
      }

      const recentComments = comments.slice(-5);

      const decision = decideStaleAction({
        hasLiveWake: wakeParked.has(`${repo}#${issue.number}`),
        hasCeoBlockerLabel: labels.includes('needs-ceo-decision'),
        hasHoldLabel,
        subIssues,
        expectedTotal,
        hasBlockedLabel: labels.includes('blocked'),
        recentComments,
      });

      console.log(`${repo}#${issue.number}: ${decision.action} -- ${decision.reason}`);

      if (decision.action === 'skip-wake-covered' || decision.action === 'skip-ceo-blocker') {
        continue;
      }

      if (decision.action === 'migrate-to-event-watch') {
        // platform#4994: this legacy open+held parent has real open
        // sub-issues and has sat idle >2h -- rather than leaving it open
        // indefinitely (the banned pattern), migrate it onto the same
        // event-driven watch every new tracking parent is filed with from
        // the start (`agent/bin/file-tracking-parent`). `tracking-parent-
        // hold` stays on the issue (same "being watched" meaning it has on
        // a freshly-filed parent); `tracking_parent_watch_resolver` nudges
        // the owning role the moment every linked sub-issue is genuinely
        // closed, no sweep interval involved in that part.
        createTrackingParentWatch({ repo, issueNumber: issue.number });
        gh([
          'issue', 'close', String(issue.number),
          '--repo', repo,
          '--comment',
          `tracking-parent-hold present with real open sub-issues, idle >2h (${decision.reason}) -- migrated onto ` +
            'the event-driven tracking-parent watch (`quineworks-tracking-parent-watches`) and closed rather than ' +
            'left open as the wait mechanism (platform#4994, CEO directive, permanent, highest priority). ' +
            '`tracking_parent_watch_resolver` nudges the owning role the moment every linked sub-issue is genuinely ' +
            'closed -- this parent being closed does not stop its sub-issues from being tracked/worked independently.',
        ]);
        migrated.push({ number: issue.number, reason: decision.reason });
        continue;
      }

      if (decision.action === 'self-heal-close') {
        gh(['issue', 'edit', String(issue.number), '--repo', repo, '--remove-label', 'tracking-parent-hold']);
        gh([
          'issue', 'close', String(issue.number),
          '--repo', repo,
          '--comment',
          `tracking-parent-hold's own DoD check ran as part of the scheduled stale-issue sweep and found it genuinely ` +
            `met despite the hold (${decision.reason}) -- closed by stale-open-issue-sweep.yml (platform#4963/#4964: ` +
            'tracking-parent-hold yields to a verified-met DoD rather than holding it open indefinitely).',
        ]);
        closed.push({ number: issue.number, reason: decision.reason });
        continue;
      }

      if (decision.action === 'dispatch') {
        const role = roleFor(issue);
        gh(['issue', 'edit', String(issue.number), '--repo', repo, '--add-label', `agent-${role}`]);
        enqueueWork({
          role,
          context: `${repo}#${issue.number} (${url}) has had no activity in over 2 hours and is not covered by ` +
            'any scheduled wake, tracking-parent-hold, or CEO-only blocker -- resuming/finishing it. ' +
            '(stale-open-issue-sweep.yml, platform#4963/#4964: the CEO hard rule that no open ticket may sit ' +
            'unworked, mechanically enforced.)',
        });
        dispatched.push({ number: issue.number, role });
        continue;
      }

      if (decision.action === 'schedule-and-close') {
        const role = roleFor(issue);
        const id = issueSlug(repo, issue.number);
        const resumeTask = (decision.resumeConditionComment && decision.resumeConditionComment.body) ||
          `Resuming ${repo}#${issue.number} -- resume condition found by stale-open-issue-sweep.yml: ${decision.resumeCondition}`;
        const isTimestamp = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/.test(decision.resumeCondition);
        const wakeArgs = { id, repo, issueNumber: issue.number, role, resumeTask };
        if (isTimestamp) {
          wakeArgs.wakeAt = decision.resumeCondition;
        } else {
          // The parsed resume condition names another issue/PR, not a
          // clock -- there's no fixed fire time to wait for, so this polls
          // periodically instead, same as any other poll_after wake whose
          // external condition isn't itself time-based. The resumed role
          // re-checks the real condition and calls schedule-wake again
          // (scheduler_fire's own documented behavior) if still blocked.
          wakeArgs.pollAfter = new Date(Date.now() + 6 * 60 * 60 * 1000).toISOString().replace(/\.\d+Z$/, 'Z');
          wakeArgs.maxRetries = 4;
        }
        createWakeSchedule(wakeArgs);
        gh([
          'issue', 'close', String(issue.number),
          '--repo', repo,
          '--comment',
          `Idle >2h with an explicit, parseable resume condition already on record (${decision.resumeCondition}) -- ` +
            `scheduled wake '${id}' created and this issue closed per the CEO hard rule (no ticket sits open ` +
            'unworked with nothing watching it). It reopens automatically once the wake fires. ' +
            '(stale-open-issue-sweep.yml, platform#4963/#4964)',
        ]);
        scheduled.push({ number: issue.number, id, resumeCondition: decision.resumeCondition });
        continue;
      }

      if (decision.action === 'escalate') {
        try {
          enqueueWork({
            role: 'cto',
            context: `stale-open-issue-sweep.yml (platform#4963/#4964) found ${repo}#${issue.number} (${url}) idle ` +
              `>2h but could not safely classify it: ${decision.reason} Triage by hand.`,
          });
          escalated.push({ number: issue.number, reason: decision.reason });
          console.log(`::error::${repo}#${issue.number}: escalated to cto -- ${decision.reason}`);
        } catch (e) {
          failed.push({ number: issue.number, reason: decision.reason, error: e.message });
          console.log(`::error::${repo}#${issue.number}: could not even enqueue the cto escalation -- ${e.message}`);
        }
      }
    } catch (e) {
      // Any gh/aws call that failed after its own bounded retries lands
      // here -- one bad issue must not block the rest of the sweep.
      try {
        enqueueWork({
          role: 'cto',
          context: `stale-open-issue-sweep.yml (platform#4963/#4964) hit an error processing ${repo}#${issue.number} ` +
            `(${url}) and could not finish classifying it: ${e.message} Triage by hand.`,
        });
        escalated.push({ number: issue.number, reason: e.message });
        console.log(`::error::${repo}#${issue.number}: processing failed, escalated to cto -- ${e.message}`);
      } catch (e2) {
        failed.push({ number: issue.number, reason: e.message, error: e2.message });
        console.log(`::error::${repo}#${issue.number}: processing failed AND could not enqueue the cto escalation -- ${e2.message}`);
      }
    }
  }

  return { dispatched, closed, scheduled, migrated, escalated, failed };
}

module.exports = { run };

if (require.main === module) {
  const repo = process.env.REPO;
  run({ repo }).then(({ dispatched, closed, scheduled, migrated, escalated, failed }) => {
    console.log(
      `Dispatched ${dispatched.length}. Closed (self-heal) ${closed.length}. ` +
        `Scheduled-and-closed ${scheduled.length}. Migrated-to-event-watch ${migrated.length}. ` +
        `Escalated ${escalated.length}. Failed-to-escalate ${failed.length}.`,
    );
    const fs = require('fs');
    // base64'd: a failure reason is arbitrary text and could contain a
    // newline, which would corrupt GITHUB_OUTPUT's one-line-per-value
    // format if written raw -- same reasoning as merged-issue-sweep-run.cjs's
    // own failed_b64 output.
    const encoded = Buffer.from(JSON.stringify(failed), 'utf8').toString('base64');
    fs.appendFileSync(process.env.GITHUB_OUTPUT, `escalated_b64=${encoded}\n`);
    if (failed.length > 0) {
      process.exitCode = 1;
    }
  }).catch((e) => {
    console.error(e);
    process.exit(1);
  });
}
