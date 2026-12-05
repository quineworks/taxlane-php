<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateWht()`'s `transactionType` field -- mirrors
 * `WhtTransactionType` in web/src/lib/tax/wht.ts 1:1 (tax-lane#3531).
 * Purely additive: the raw string form this SDK has always accepted
 * still works unchanged.
 */
enum WhtTransactionType: string
{
    case ProfessionalFees = 'professionalFees';
    case TechnicalServices = 'technicalServices';
    case Rent = 'rent';
    case GeneralContracts = 'generalContracts';
    case Dividends = 'dividends';
    case Interest = 'interest';
    case Royalties = 'royalties';
}
