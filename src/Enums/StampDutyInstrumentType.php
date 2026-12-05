<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateStampDuty()`'s `instrumentType` field -- mirrors
 * `StampDutyInstrumentType` in web/src/lib/tax/stampDuty.ts 1:1
 * (tax-lane#3531). Purely additive: the raw string form this SDK has
 * always accepted still works unchanged.
 */
enum StampDutyInstrumentType: string
{
    case Tenancy = 'tenancy';
    case PropertyConveyance = 'propertyConveyance';
    case ShareCapital = 'shareCapital';
    case LoanCapital = 'loanCapital';
    case MarketableSecurities = 'marketableSecurities';
    case ElectronicTransfer = 'electronicTransfer';
    case Other = 'other';
}
