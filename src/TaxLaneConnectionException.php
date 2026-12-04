<?php

declare(strict_types=1);

namespace TaxLane;

/**
 * Thrown by TaxLane::post() in place of a bare \RuntimeException when
 * curl_exec() returns false -- same message format
 * ("TaxLane request failed: {$error}"), just a named type instead of PHP's
 * own generic RuntimeException. Still a \RuntimeException itself, so every
 * existing `catch (\RuntimeException $e)` call site keeps working unchanged.
 */
final class TaxLaneConnectionException extends \RuntimeException implements TaxLaneException
{
}
