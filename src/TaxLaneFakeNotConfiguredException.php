<?php

declare(strict_types=1);

namespace TaxLane;

/**
 * Thrown by TaxLane::post() instead of making a real network call when fake
 * mode (TaxLane::fake()) is on and the method being called has no matching
 * key in the $responses map passed to fake() -- a half-configured fake that
 * quietly let *some* calls reach production would be a worse footgun than a
 * hard failure (docs/product/php-sdk-test-fake-mode.md). Still a
 * \RuntimeException, so an existing bare `catch (\RuntimeException $e)` call
 * site keeps catching this unchanged, and it implements TaxLaneException so
 * `catch (TaxLaneException $e)` keeps catching every failure this SDK itself
 * throws, fake or real.
 */
final class TaxLaneFakeNotConfiguredException extends \RuntimeException implements TaxLaneException
{
}
