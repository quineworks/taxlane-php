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
     * Queued results, consumed one-per-call by curl_exec() -- a retry test
     * queues two (e.g. 429 then 200) via two respond() calls, or interleaves
     * fail() and respond() to simulate a connection failure followed by a
     * success; a test that only queues one entry keeps getting that same
     * single entry repeated on every call, so every pre-existing
     * single-entry test keeps working unchanged. Each entry is either a
     * response (`respond()`) or a connection failure (`fail()`), the latter
     * distinguished by having an `error` key and no `status` key.
     *
     * @var array<int, array{status: int, body: string, headers: array<string, string>}|array{error: string}>
     */
    private static array $responseQueue = [];
    /** @var array{status: int, body: string, headers: array<string, string>}|array{error: string}|null the result curl_exec() most recently served */
    private static ?array $lastResult = null;
    /** @var array{url: string, body: string}|null */
    private static ?array $request = null;
    /** @var list<array{url: string, body: string}> every request made, in order (chunking regression coverage) */
    private static array $requests = [];
    /** @var callable|null */
    private static $headerFunction = null;
    /** @var array<int, mixed>|null the exact options last passed to curl_setopt_array() */
    private static ?array $options = null;
    /** @var array<int, int> microsecond values passed to usleep() in call order */
    private static array $usleepCalls = [];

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

    /** @return array{url: string, body: string}|null */
    public static function request(): ?array
    {
        return self::$request;
    }

    /**
     * Every request made since the last reset(), in order -- chunking
     * regression coverage (a chunked calculatePayrollBatch() call makes
     * more than one), where request()/$lastResult above only ever reflect
     * the single most recent one.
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

    public static function reset(): void
    {
        self::$responseQueue = [];
        self::$lastResult = null;
        self::$request = null;
        self::$requests = [];
        self::$headerFunction = null;
        self::$options = null;
        self::$usleepCalls = [];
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
     *     calculatePayrollBatch() makes), curl_setopt_array() calls it
     *     again with $isNewRequest=false once it has the real POST body,
     *     updating that same entry in place.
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

    /** @internal used by the curl_* stub functions below */
    public static function setHeaderFunction(?callable $fn): void
    {
        self::$headerFunction = $fn;
    }

    /** @internal used by the curl_* stub functions below */
    public static function headerFunction(): ?callable
    {
        return self::$headerFunction;
    }

    /**
     * @internal used by curl_error() to read the error of the result
     *     curl_exec() most recently served via nextResult() -- null unless
     *     that result was a fail()'d entry.
     */
    public static function pendingError(): ?string
    {
        return self::$lastResult['error'] ?? null;
    }

    /**
     * @internal used by curl_exec() to consume the next queued result --
     *     shifts it off the queue unless it's the last one, in which case
     *     it repeats (see $responseQueue's own docblock).
     */
    public static function nextResult(): ?array
    {
        self::$lastResult = count(self::$responseQueue) > 1
            ? array_shift(self::$responseQueue)
            : (self::$responseQueue[0] ?? null);
        return self::$lastResult;
    }

    /**
     * @internal used by curl_getinfo() to read the status of the response
     *     curl_exec() most recently served via nextResult() -- null if that
     *     result was a fail()'d entry instead. Does not advance the queue
     *     itself.
     */
    public static function pendingResponse(): ?array
    {
        return isset(self::$lastResult['error']) ? null : self::$lastResult;
    }

    /** @internal used by the usleep() stub below */
    public static function recordUsleepCall(int $microseconds): void
    {
        self::$usleepCalls[] = $microseconds;
    }
}

function curl_init(string $url)
{
    CurlStub::recordRequest($url, '', isNewRequest: true);
    return 'taxlane-stub-handle';
}

/** @param array<int, mixed> $options */
function curl_setopt_array($ch, array $options): bool
{
    CurlStub::recordOptions($options);
    $request = CurlStub::request();
    if ($request !== null && array_key_exists(\CURLOPT_POSTFIELDS, $options)) {
        CurlStub::recordRequest($request['url'], (string) $options[\CURLOPT_POSTFIELDS]);
    }
    if (array_key_exists(\CURLOPT_HEADERFUNCTION, $options)) {
        CurlStub::setHeaderFunction($options[\CURLOPT_HEADERFUNCTION]);
    }
    return true;
}

function curl_exec($ch)
{
    $result = CurlStub::nextResult();

    if (isset($result['error'])) {
        return false;
    }

    $headerFunction = CurlStub::headerFunction();
    if ($headerFunction !== null) {
        foreach ($result['headers'] ?? [] as $name => $value) {
            $headerFunction($ch, "{$name}: {$value}\r\n");
        }
    }

    return $result['body'] ?? '';
}

// Shadows the global usleep() the same way the curl_* functions above
// shadow theirs (see this file's own docblock) -- TaxLane::post()'s retry
// loop calls usleep() unqualified, so tests assert it was called with the
// expected microsecond value instead of actually waiting.
function usleep(int $microseconds): void
{
    CurlStub::recordUsleepCall($microseconds);
}

function curl_error($ch): string
{
    return CurlStub::pendingError() ?? '';
}

function curl_getinfo($ch, int $option)
{
    return CurlStub::pendingResponse()['status'] ?? 0;
}

function curl_close($ch): void
{
}
