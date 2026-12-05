<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateVat()`'s `mode` field -- mirrors `VatMode` in
 * web/src/lib/tax/vat.ts 1:1 (tax-lane#3531). Purely additive: the raw
 * string form this SDK has always accepted still works unchanged.
 */
enum VatMode: string
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';
}
