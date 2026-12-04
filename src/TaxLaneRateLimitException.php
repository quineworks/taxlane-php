<?php

declare(strict_types=1);

namespace TaxLane;

/**
 * Thrown by TaxLane::post() instead of the base TaxLaneApiException only
 * when the response status is 429 -- getRetryAfter() is inherited
 * unchanged. Still a TaxLaneApiException itself, so every existing
 * `catch (TaxLaneApiException $e)` call site keeps catching a 429 unchanged.
 */
final class TaxLaneRateLimitException extends TaxLaneApiException
{
}
