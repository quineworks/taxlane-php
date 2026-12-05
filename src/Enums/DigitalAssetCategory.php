<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateCgt()`'s `digitalAssetCategory` field (required only when
 * `assetType` is "digital-asset") -- mirrors `DigitalAssetCategory` in
 * web/src/lib/tax/cgt.ts 1:1 (tax-lane#3531). Purely additive: the raw
 * string form this SDK has always accepted still works unchanged.
 */
enum DigitalAssetCategory: string
{
    case Crypto = 'crypto';
    case Stablecoin = 'stablecoin';
    case SecurityToken = 'security-token';
    case UtilityToken = 'utility-token';
    case Nft = 'nft';
    case SovereignDigitalCurrency = 'sovereign-digital-currency';
}
