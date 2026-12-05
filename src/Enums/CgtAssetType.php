<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateCgt()`'s `assetType` field -- mirrors `CgtInput.assetType` in
 * web/src/lib/tax/cgt.ts 1:1 (tax-lane#3531). Purely additive: the raw
 * string form this SDK has always accepted still works unchanged.
 */
enum CgtAssetType: string
{
    case Property = 'property';
    case Shares = 'shares';
    case DigitalAsset = 'digital-asset';
    case PersonalEffects = 'personal-effects';
    case Vehicle = 'vehicle';
    case Other = 'other';
}
