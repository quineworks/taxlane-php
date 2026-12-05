<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateImportDuty()`'s `band` field -- mirrors `ImportDutyBand` in
 * web/src/lib/tax/importDuty.ts 1:1 (tax-lane#3531). Values are numeric
 * percentages but wire as strings, matching the TS source exactly.
 * Purely additive: the raw string form this SDK has always accepted
 * still works unchanged.
 */
enum ImportDutyBand: string
{
    case Zero = '0';
    case Five = '5';
    case Ten = '10';
    case Twenty = '20';
    case ThirtyFive = '35';
}
