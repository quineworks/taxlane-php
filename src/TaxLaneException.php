<?php

declare(strict_types=1);

namespace TaxLane;

/**
 * Marker only -- lets a caller write one `catch (TaxLaneException $e)` for
 * "any failure this SDK itself threw", network or API, without catching
 * unrelated \RuntimeExceptions from their own code. Implemented by
 * TaxLaneApiException (and its TaxLaneRateLimitException subtype) and by
 * TaxLaneConnectionException -- see docs/product/
 * php-sdk-exception-hierarchy-and-timeouts.md.
 */
interface TaxLaneException extends \Throwable
{
}
