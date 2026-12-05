<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateWht()`'s `mode` field -- mirrors `WhtAmountMode` in
 * web/src/lib/tax/wht.ts 1:1 (tax-lane#3531). Purely additive: the raw
 * string form this SDK has always accepted still works unchanged.
 */
enum WhtAmountMode: string
{
    case Gross = 'gross';
    case Net = 'net';
}
