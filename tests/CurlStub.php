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
    /** @var array{status: int, body: string, headers: array<string, string>}|null */
    private static ?array $response = null;
    private static ?string $error = null;
    /** @var array{url: string, body: string}|null */
    private static ?array $request = null;
    /** @var callable|null */
    private static $headerFunction = null;
    /** @var array<int, mixed>|null the exact options last passed to curl_setopt_array() */
    private static ?array $options = null;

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

        self::$response = [
            'status' => $status,
            'body' => $body,
            'headers' => array_filter($merged, static fn ($value): bool => $value !== null),
        ];
        self::$error = null;
    }

    public static function fail(string $error): void
    {
        self::$error = $error;
        self::$response = null;
    }

    /** @return array{url: string, body: string}|null */
    public static function request(): ?array
    {
        return self::$request;
    }

    public static function reset(): void
    {
        self::$response = null;
        self::$error = null;
        self::$request = null;
        self::$headerFunction = null;
        self::$options = null;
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

    /** @internal used by the curl_* stub functions below */
    public static function recordRequest(string $url, string $body): void
    {
        self::$request = ['url' => $url, 'body' => $body];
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

    /** @internal used by the curl_* stub functions below */
    public static function pendingError(): ?string
    {
        return self::$error;
    }

    /** @internal used by the curl_* stub functions below */
    public static function pendingResponse(): ?array
    {
        return self::$response;
    }
}

function curl_init(string $url)
{
    CurlStub::recordRequest($url, '');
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
    if (CurlStub::pendingError() !== null) {
        return false;
    }

    $headerFunction = CurlStub::headerFunction();
    if ($headerFunction !== null) {
        foreach (CurlStub::pendingResponse()['headers'] ?? [] as $name => $value) {
            $headerFunction($ch, "{$name}: {$value}\r\n");
        }
    }

    return CurlStub::pendingResponse()['body'] ?? '';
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
