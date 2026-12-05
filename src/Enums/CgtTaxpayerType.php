<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateCgt()`'s `taxpayerType` field -- mirrors `CgtInput.taxpayerType`
 * in web/src/lib/tax/cgt.ts 1:1 (tax-lane#3531). Purely additive: the raw
 * string form this SDK has always accepted still works unchanged.
 */
enum CgtTaxpayerType: string
{
    case Individual = 'individual';
    case Company = 'company';
}
