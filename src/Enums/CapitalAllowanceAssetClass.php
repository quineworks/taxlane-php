<?php

declare(strict_types=1);

namespace TaxLane\Enums;

/**
 * `calculateDirectAssessment()`'s `capitalAllowanceAssetClass` field --
 * mirrors `CapitalAllowanceAssetClass` in
 * web/src/lib/tax/directAssessment.ts 1:1 (tax-lane#3531). Purely
 * additive: the raw string form this SDK has always accepted still
 * works unchanged.
 */
enum CapitalAllowanceAssetClass: string
{
    case BuildingAgriculturalMastIntangibleHeavyTransport = 'buildingAgriculturalMastIntangibleHeavyTransport';
    case PlantAgriculturalEquipmentFurniture = 'plantAgriculturalEquipmentFurniture';
    case MotorVehicleSoftware = 'motorVehicleSoftware';
}
