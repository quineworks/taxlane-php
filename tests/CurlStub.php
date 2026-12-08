<?php

declare(strict_types=1);

// Deliberately namespaced `TaxLane`, not `TaxLane\Tests` -- PHP resolves an
// unqualified function call (curl_init(), curl_exec(), etc. in
// TaxLane::post()) against the *calling code's* declared namespace first,
// falling back to the global namespace only if no such function exists
// there (https://www.php.net/manual/en/language.namespaces.fallback.php).
// Declaring curl_init()/etc. here, in the same `TaxLane` namespace
// src/TaxLane.php uses, makes every call TaxLane::post() makes resolve to
// this stub instead of the real global curl_* functions -- the standard,
// dependency-free technique for unit-testing PHP code that calls a global
// function, without an HTTP client library or a DI container just to make
// one function call swappable in tests. Only loaded by
// phpunit.xml.dist's bootstrap, never part of the package's own
// PSR-4-autoloaded `src/`.
namespace TaxLane;

/**
 * Configures the curl_* stub below and exposes what request it captured.
 * Call CurlStub::reset() in each test's tearDown so state can't leak
 * between tests.
 */
final class CurlStub
{
    /**
     * Queued results, consumed one-per-handle (at curl_init() time, see
     * nextResult()) -- a retry test queues two (e.g. 429 then 200) via two
     * respond() calls, or interleaves fail() and respond() to simulate a
     * connection failure followed by a success; a test that only queues one
     * entry keeps getting that same single entry repeated on every call, so
     * every pre-existing single-entry test keeps working unchanged. Each
     * entry is either a response (`respond()`) or a connection failure
     * (`fail()`), the latter distinguished by having an `error` key and no
     * `status` key.
     *
     * @var array<int, array{status: int, body: string, headers: array<string, string>}|array{error: string}>
     */
    private static array $responseQueue = [];
    /** @var array{url: string, body: string}|null */
    private static ?array $request = null;
    /** @var list<array{url: string, body: string}> every request made, in order (chunking regression coverage) */
    private static array $requests = [];
    /** @var array<int, mixed>|null the exact options last passed to curl_setopt_array() */
    private static ?array $options = null;
    /** @var array<int, int> microsecond values passed to usleep() in call order */
    private static array $usleepCalls = [];

    // Per-handle state below -- assigned at curl_init() time (one handle per
    // logical request, whether driven by curl_exec() or curl_multi_*), so
    // curl_getinfo()/curl_error()/curl_multi_getcontent() can each answer
    // for *their* handle specifically instead of a single global "last
    // result" that only ever worked for one request in flight at a time.
    private static int $handleCounter = 0;
    /** @var array<string, array{status: int, body: string, headers: array<string, string>}|array{error: string}> keyed by handle id */
    private static array $handleResults = [];
    /** @var array<string, callable> keyed by handle id */
    private static array $headerFunctions = [];

    /**
     * @var array<string, callable(array<string, mixed>): array<string, mixed>>
     *     keyed by handle id -- a respondComputed() entry assigned to this
     *     handle at newHandle() time, not yet resolved into
     *     $handleResults because the POST body isn't known until
     *     curl_setopt_array() runs (see resolveComputedResult()).
     */
    private static array $pendingCompute = [];

    // curl_multi_* state -- keyed by multi-handle id. A real curl_multi
    // overlaps handles' network I/O; this stub has no actual I/O to
    // overlap, so curl_multi_exec() below completes every handle it's
    // given immediately, and $maxConcurrentHandles tracks the one thing
    // that actually matters for calculateMany()'s correctness: how many
    // handles were ever added-but-not-yet-removed from a multi handle at
    // once (BATCH_CONCURRENCY's ceiling).
    /** @var array<string, array{pending: list<string>, completed: list<string>}> */
    private static array $multiHandles = [];
    private static int $multiHandleCounter = 0;
    /** @var array<string, int> */
    private static array $activeHandleCounts = [];
    private static int $maxConcurrentHandles = 0;

    /**
     * @param array<string, string|null> $headers defaults to the three
     *     X-RateLimit-* headers always present in production (tax-lane#1884)
     *     so tests not exercising rate-limit parsing don't have to set them;
     *     pass an override to test parsing itself, or `null` for one of the
     *     three default keys to omit it entirely (simulating a response that
     *     never sent it), rather than merging in an empty string.
     */
    public static function respond(int $status, string $body, array $headers = []): void
    {
        $merged = array_merge([
            'X-RateLimit-Limit' => '50',
            'X-RateLimit-Remaining' => '49',
            'X-RateLimit-Reset' => '1757750400',
        ], $headers);

        self::$responseQueue[] = [
            'status' => $status,
            'body' => $body,
            'headers' => array_filter($merged, static fn ($value): bool => $value !== null),
        ];
    }

    /**
     * Queues a simulated curl_exec() === false connection failure --
     * composes with respond() in the same queue (see $responseQueue's own
     * docblock), so e.g. one fail() then one respond(200, ...) simulates a
     * connection blip followed by a successful retry.
     */
    public static function fail(string $error): void
    {
        self::$responseQueue[] = ['error' => $error];
    }

    /**
     * Queues a response whose `data` body is computed from the decoded
     * POST body itself, rather than a fixed canned response -- lets a
     * test model a simple, deterministic tax function so
     * TaxLane::solveGrossFromNetPaye()'s bisection (which makes several
     * real calculatePaye() calls, each with a different trial gross) sees
     * a consistent, input-dependent answer at every step, the way the
     * real API would. Composes with the "last entry repeats" convention
     * above: queuing exactly one of these (the normal case) means every
     * subsequent handle gets freshly recomputed from its own request
     * body, never a stale canned one. Always a 200 with the standard
     * rate-limit headers -- there's no need for a computed non-200/error
     * response in any test that uses this.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $dataFromRequestBody
     */
    public static function respondComputed(callable $dataFromRequestBody): void
    {
        self::$responseQueue[] = ['compute' => $dataFromRequestBody];
    }

    /** @return array{url: string, body: string}|null */
    public static function request(): ?array
    {
        return self::$request;
    }

    /**
     * Every request made since the last reset(), in order -- chunking
     * regression coverage (a chunked calculatePayrollBatch() call makes
     * more than one), where request() above only ever reflects the single
     * most recent one.
     *
     * @return list<array{url: string, body: string}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /** @return array<int, int> microsecond values passed to usleep() in call order */
    public static function usleepCalls(): array
    {
        return self::$usleepCalls;
    }

    /**
     * The highest number of curl_multi handles simultaneously added-but-
     * not-yet-removed from any one multi handle since the last reset() --
     * the actual correctness property calculateMany()'s
     * BATCH_CONCURRENCY ceiling exists to guarantee.
     */
    public static function maxConcurrentHandles(): int
    {
        return self::$maxConcurrentHandles;
    }

    public static function reset(): void
    {
        self::$responseQueue = [];
        self::$request = null;
        self::$requests = [];
        self::$options = null;
        self::$usleepCalls = [];
        self::$handleCounter = 0;
        self::$handleResults = [];
        self::$headerFunctions = [];
        self::$pendingCompute = [];
        self::$multiHandles = [];
        self::$multiHandleCounter = 0;
        self::$activeHandleCounts = [];
        self::$maxConcurrentHandles = 0;
    }

    /**
     * @return array<int, mixed>|null the exact options last passed to
     *     curl_setopt_array() -- e.g. CURLOPT_CONNECTTIMEOUT/CURLOPT_TIMEOUT
     *     regression coverage.
     */
    public static function options(): ?array
    {
        return self::$options;
    }

    /** @internal used by the curl_* stub functions below */
    public static function recordOptions(array $options): void
    {
        self::$options = $options;
    }

    /**
     * @internal used by the curl_* stub functions below -- curl_init()
     *     calls this with $isNewRequest=true (one fresh $requests entry per
     *     actual curl_init() call, i.e. per logical HTTP request a chunked
     *     calculatePayrollBatch() or a calculateMany() wave makes),
     *     curl_setopt_array() calls it again with $isNewRequest=false once
     *     it has the real POST body, updating that same entry in place.
     */
    public static function recordRequest(string $url, string $body, bool $isNewRequest = false): void
    {
        self::$request = ['url' => $url, 'body' => $body];
        if ($isNewRequest) {
            self::$requests[] = self::$request;
        } else {
            self::$requests[array_key_last(self::$requests)] = self::$request;
        }
    }

    /**
     * @internal used by curl_init() -- allocates a fresh handle id and
     *     eagerly assigns it the next queued result (see $responseQueue's
     *     own docblock for the consume-one-per-handle, repeat-the-last
     *     convention). Eager assignment at creation time, rather than at
     *     curl_exec()/curl_multi_exec() time, is what lets several handles
     *     exist at once (calculateMany()'s wave) and still consume the
     *     queue in the same creation order a purely serial curl_exec()
     *     caller already relied on.
     */
    public static function newHandle(): string
    {
        self::$handleCounter++;
        $handle = 'taxlane-stub-handle-' . self::$handleCounter;
        $next = self::nextResult();
        if (is_array($next) && isset($next['compute'])) {
            self::$pendingCompute[$handle] = $next['compute'];
        } else {
            self::$handleResults[$handle] = $next;
        }
        return $handle;
    }

    /**
     * @internal used by the curl_setopt_array() stub -- resolves $handle's
     *     respondComputed() callable (if any) now that its real POST body
     *     is known, so resultFor() has something to return by curl_exec()
     *     time. A no-op for a handle that didn't queue a computed response.
     */
    public static function resolveComputedResult(string $handle, string $jsonBody): void
    {
        if (!isset(self::$pendingCompute[$handle])) {
            return;
        }

        $fn = self::$pendingCompute[$handle];
        unset(self::$pendingCompute[$handle]);

        /** @var mixed $decoded */
        $decoded = json_decode($jsonBody, true);
        $body = $fn(is_array($decoded) ? $decoded : []);

        self::$handleResults[$handle] = [
            'status' => 200,
            'body' => (string) json_encode($body),
            'headers' => [
                'X-RateLimit-Limit' => '50',
                'X-RateLimit-Remaining' => '49',
                'X-RateLimit-Reset' => '1757750400',
            ],
        ];
    }

    /** @internal used by the curl_* stub functions below */
    public static function setHeaderFunction(string $handle, ?callable $fn): void
    {
        if ($fn !== null) {
            self::$headerFunctions[$handle] = $fn;
        }
    }

    /** @internal used by the curl_* stub functions below */
    public static function headerFunctionFor(string $handle): ?callable
    {
        return self::$headerFunctions[$handle] ?? null;
    }

    /**
     * @internal used by curl_error()/curl_getinfo()/curl_exec()/
     *     curl_multi_getcontent() to read the result queued for $handle at
     *     curl_init() time.
     * @return array{status: int, body: string, headers: array<string, string>}|array{error: string}|null
     */
    public static function resultFor(string $handle): ?array
    {
        return self::$handleResults[$handle] ?? null;
    }

    /**
     * @internal used by newHandle() -- shifts the next entry off the queue
     *     unless it's the last one, in which case it repeats (see
     *     $responseQueue's own docblock).
     * @return array{status: int, body: string, headers: array<string, string>}|array{error: string}|null
     */
    private static function nextResult(): ?array
    {
        return count(self::$responseQueue) > 1
            ? array_shift(self::$responseQueue)
            : (self::$responseQueue[0] ?? null);
    }

    /** @internal used by the usleep() stub below */
    public static function recordUsleepCall(int $microseconds): void
    {
        self::$usleepCalls[] = $microseconds;
    }

    /** @internal used by curl_multi_init() */
    public static function newMultiHandle(): string
    {
        self::$multiHandleCounter++;
        $mh = 'taxlane-stub-multi-' . self::$multiHandleCounter;
        self::$multiHandles[$mh] = ['pending' => [], 'completed' => []];
        self::$activeHandleCounts[$mh] = 0;
        return $mh;
    }

    /** @internal used by curl_multi_add_handle() */
    public static function addToMulti(string $mh, string $handle): void
    {
        self::$multiHandles[$mh]['pending'][] = $handle;
        self::$activeHandleCounts[$mh]++;
        self::$maxConcurrentHandles = max(self::$maxConcurrentHandles, self::$activeHandleCounts[$mh]);
    }

    /** @internal used by curl_multi_remove_handle() */
    public static function removeFromMulti(string $mh, string $handle): void
    {
        self::$activeHandleCounts[$mh] = max(0, (self::$activeHandleCounts[$mh] ?? 0) - 1);
    }

    /**
     * @internal used by curl_multi_exec() -- the stub has no real I/O to
     *     wait on, so every handle added to $mh is "done" the moment this
     *     is first called for it. Always returns 0 (nothing still running)
     *     since nothing is ever left pending after this call.
     */
    public static function execMulti(string $mh): int
    {
        foreach (self::$multiHandles[$mh]['pending'] as $handle) {
            // Real curl invokes CURLOPT_HEADERFUNCTION as a transfer's
            // headers arrive, which for curl_multi_* happens during
            // curl_multi_exec() -- not later, when curl_multi_info_read()
            // merely reports the transfer as done. Firing it here (rather
            // than from readMultiInfo()) keeps that timing, and matches
            // what the single-handle curl_exec() stub above already does.
            $result = self::resultFor($handle);
            $headerFunction = self::headerFunctionFor($handle);
            if ($headerFunction !== null && !isset($result['error'])) {
                foreach ($result['headers'] ?? [] as $name => $value) {
                    $headerFunction($handle, "{$name}: {$value}\r\n");
                }
            }
            self::$multiHandles[$mh]['completed'][] = $handle;
        }
        self::$multiHandles[$mh]['pending'] = [];
        return 0;
    }

    /**
     * @internal used by curl_multi_info_read()
     * @return array{msg: int, result: int, handle: string}|false
     */
    public static function readMultiInfo(string $mh, ?int &$msgsInQueue): array|false
    {
        if (self::$multiHandles[$mh]['completed'] === []) {
            $msgsInQueue = 0;
            return false;
        }

        $handle = array_shift(self::$multiHandles[$mh]['completed']);
        $msgsInQueue = count(self::$multiHandles[$mh]['completed']);
        $result = self::resultFor($handle);

        return [
            'msg' => \CURLMSG_DONE,
            'result' => isset($result['error']) ? \CURLE_COULDNT_RESOLVE_HOST : \CURLE_OK,
            'handle' => $handle,
        ];
    }

    /** @internal used by curl_multi_close() */
    public static function closeMulti(string $mh): void
    {
        unset(self::$multiHandles[$mh], self::$activeHandleCounts[$mh]);
    }
}

function curl_init(string $url)
{
    $handle = CurlStub::newHandle();
    CurlStub::recordRequest($url, '', isNewRequest: true);
    return $handle;
}

/** @param array<int, mixed> $options */
function curl_setopt_array($ch, array $options): bool
{
    CurlStub::recordOptions($options);
    $request = CurlStub::request();
    if ($request !== null && array_key_exists(\CURLOPT_POSTFIELDS, $options)) {
        $postFields = (string) $options[\CURLOPT_POSTFIELDS];
        CurlStub::recordRequest($request['url'], $postFields);
        CurlStub::resolveComputedResult($ch, $postFields);
    }
    if (array_key_exists(\CURLOPT_HEADERFUNCTION, $options)) {
        CurlStub::setHeaderFunction($ch, $options[\CURLOPT_HEADERFUNCTION]);
    }
    return true;
}

function curl_exec($ch)
{
    $result = CurlStub::resultFor($ch);

    if (isset($result['error'])) {
        return false;
    }

    $headerFunction = CurlStub::headerFunctionFor($ch);
    if ($headerFunction !== null) {
        foreach ($result['headers'] ?? [] as $name => $value) {
            $headerFunction($ch, "{$name}: {$value}\r\n");
        }
    }

    return $result['body'] ?? '';
}

// Shadows the global usleep() the same way the curl_* functions above
// shadow theirs (see this file's own docblock) -- TaxLane::post()'s and
// TaxLane::calculateMany()'s retry loops call usleep() unqualified, so
// tests assert it was called with the expected microsecond value instead
// of actually waiting.
function usleep(int $microseconds): void
{
    CurlStub::recordUsleepCall($microseconds);
}

function curl_error($ch): string
{
    return CurlStub::resultFor($ch)['error'] ?? '';
}

function curl_getinfo($ch, int $option)
{
    return CurlStub::resultFor($ch)['status'] ?? 0;
}

function curl_close($ch): void
{
}

function curl_multi_init()
{
    return CurlStub::newMultiHandle();
}

function curl_multi_add_handle($mh, $ch): int
{
    CurlStub::addToMulti($mh, $ch);
    return \CURLM_OK;
}

function curl_multi_remove_handle($mh, $ch): int
{
    CurlStub::removeFromMulti($mh, $ch);
    return \CURLM_OK;
}

function curl_multi_exec($mh, &$stillRunning): int
{
    $stillRunning = CurlStub::execMulti($mh);
    return \CURLM_OK;
}

function curl_multi_select($mh, float $timeout = 1.0): int
{
    return 0;
}

/** @return array{msg: int, result: int, handle: string}|false */
function curl_multi_info_read($mh, &$msgsInQueue = null)
{
    return CurlStub::readMultiInfo($mh, $msgsInQueue);
}

function curl_multi_getcontent($ch): ?string
{
    return CurlStub::resultFor($ch)['body'] ?? null;
}

function curl_multi_close($mh): void
{
    CurlStub::closeMulti($mh);
}
