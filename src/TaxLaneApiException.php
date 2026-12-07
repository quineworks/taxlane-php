<?php

declare(strict_types=1);

namespace TaxLane;

/**
 * Thrown (not returned) on any non-200 response from the Developer API --
 * matches the ergonomics Paystack's/Flutterwave's own SDKs use, and mirrors
 * sdk/src/error.ts's TaxLaneApiError and sdk-python's TaxLaneApiError
 * (docs/product/developer-api-php-sdk.md). Reuses RuntimeException's own
 * getMessage()/getCode() rather than inventing custom accessors: getMessage()
 * is the API's `error` string, getCode() is the HTTP status.
 *
 * Not `final` so TaxLaneRateLimitException can extend it (docs/product/
 * php-sdk-exception-hierarchy-and-timeouts.md) -- every existing
 * `catch (TaxLaneApiException $e)` call site still catches a 429 unchanged.
 */
class TaxLaneApiException extends \RuntimeException implements TaxLaneException
{
    private ?int $retryAfter;
    /** @var array{limit: int, remaining: int, reset: int}|null */
    private ?array $rateLimit;
    private ?string $requestId;

    /**
     * @param array{limit: int, remaining: int, reset: int}|null $rateLimit
     */
    public function __construct(
        string $message,
        int $code,
        ?int $retryAfter = null,
        ?array $rateLimit = null,
        ?string $requestId = null
    ) {
        parent::__construct($message, $code);
        $this->retryAfter = $retryAfter;
        $this->rateLimit = $rateLimit;
        $this->requestId = $requestId;
    }

    /**
     * Only non-null on the Lambda's own 429 (which sets `Retry-After: 1`,
     * see PR#1886) -- every other non-200 response has no such header, so
     * this defaults to null rather than a bogus 0 (tax-lane#1889).
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    /**
     * The same {limit, remaining, reset} shape a successful call's
     * `rateLimit` key carries, parsed off this same error response's
     * X-RateLimit-* headers -- null only if the API ever sends a non-200
     * response without them (hasn't happened per tax-lane#1884, kept
     * nullable defensively rather than asserting it can't).
     *
     * @return array{limit: int, remaining: int, reset: int}|null
     */
    public function getRateLimit(): ?array
    {
        return $this->rateLimit;
    }

    /**
     * The `apigw-requestid` header off this same error response -- hand
     * this to TaxLane support to find this exact request in server-side
     * logs (see README.md's "Request ID" section). Null only if the API
     * ever sends a non-200 response without it (hasn't happened per a
     * live check of every endpoint, kept nullable defensively rather than
     * asserting it can't, same reasoning as getRateLimit() above).
     */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }
}
