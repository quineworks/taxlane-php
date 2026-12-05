<?php

declare(strict_types=1);

namespace TaxLane\Tests;

use PHPUnit\Framework\TestCase;
use TaxLane\CurlStub;
use TaxLane\Enums\CapitalAllowanceAssetClass;
use TaxLane\Enums\CgtAssetType;
use TaxLane\Enums\CgtTaxpayerType;
use TaxLane\Enums\DigitalAssetCategory;
use TaxLane\Enums\ImportDutyBand;
use TaxLane\Enums\StampDutyInstrumentType;
use TaxLane\Enums\VatMode;
use TaxLane\Enums\WhtAmountMode;
use TaxLane\Enums\WhtTransactionType;
use TaxLane\TaxLane;

/**
 * Covers the three test-case rows scoped to tax-lane#3539 (the first three
 * rows of docs/product/php-sdk-request-enum-constants.md's "Test cases"
 * table) -- PHPStan CI (#3540) and the README/live-API verification
 * (#3541) are separate fast-follow issues, not this test file's concern.
 */
final class EnumsTest extends TestCase
{
    protected function tearDown(): void
    {
        CurlStub::reset();
    }

    /**
     * One row per affected method/field, pairing an enum case with its
     * byte-identical raw string.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function enumAndRawStringInputs(): array
    {
        return [
            'calculateVat mode' => [
                'calculateVat',
                ['amount' => 100_000, 'mode' => VatMode::Inclusive],
                ['amount' => 100_000, 'mode' => 'inclusive'],
            ],
            'calculateWht transactionType and mode' => [
                'calculateWht',
                [
                    'transactionType' => WhtTransactionType::ProfessionalFees,
                    'amount' => 1_000_000,
                    'mode' => WhtAmountMode::Gross,
                ],
                ['transactionType' => 'professionalFees', 'amount' => 1_000_000, 'mode' => 'gross'],
            ],
            'calculateCgt taxpayerType, assetType and digitalAssetCategory' => [
                'calculateCgt',
                [
                    'taxpayerType' => CgtTaxpayerType::Individual,
                    'assetType' => CgtAssetType::DigitalAsset,
                    'disposalProceeds' => 50_000_000,
                    'costBase' => 30_000_000,
                    'digitalAssetCategory' => DigitalAssetCategory::Crypto,
                ],
                [
                    'taxpayerType' => 'individual',
                    'assetType' => 'digital-asset',
                    'disposalProceeds' => 50_000_000,
                    'costBase' => 30_000_000,
                    'digitalAssetCategory' => 'crypto',
                ],
            ],
            'calculateStampDuty instrumentType' => [
                'calculateStampDuty',
                ['instrumentType' => StampDutyInstrumentType::Tenancy, 'amount' => 12_000_000],
                ['instrumentType' => 'tenancy', 'amount' => 12_000_000],
            ],
            'calculateImportDuty band' => [
                'calculateImportDuty',
                [
                    'fob' => 5_000_000,
                    'freight' => 300_000,
                    'insurance' => 100_000,
                    'band' => ImportDutyBand::Twenty,
                ],
                ['fob' => 5_000_000, 'freight' => 300_000, 'insurance' => 100_000, 'band' => '20'],
            ],
            'calculateDirectAssessment capitalAllowanceAssetClass' => [
                'calculateDirectAssessment',
                [
                    'turnover' => 10_000_000,
                    'allowableExpenses' => 3_000_000,
                    'capitalAllowanceAssetClass' => CapitalAllowanceAssetClass::MotorVehicleSoftware,
                ],
                [
                    'turnover' => 10_000_000,
                    'allowableExpenses' => 3_000_000,
                    'capitalAllowanceAssetClass' => 'motorVehicleSoftware',
                ],
            ],
        ];
    }

    /** @dataProvider enumAndRawStringInputs */
    public function testAnEnumCaseRequestValueProducesTheIdenticalJsonBodyAsTheEquivalentRawString(
        string $method,
        array $enumInput,
        array $rawStringInput,
    ): void {
        CurlStub::respond(200, '{}');
        call_user_func([TaxLane::class, $method], $enumInput);
        $enumBody = CurlStub::request()['body'];

        CurlStub::reset();

        CurlStub::respond(200, '{}');
        call_user_func([TaxLane::class, $method], $rawStringInput);
        $rawStringBody = CurlStub::request()['body'];

        $this->assertSame($rawStringBody, $enumBody);
    }

    /** @dataProvider enumAndRawStringInputs */
    public function testTheRawStringFormIsStillAcceptedUnchangedForBackwardCompatibility(
        string $method,
        array $enumInput,
        array $rawStringInput,
    ): void {
        CurlStub::respond(200, '{}');

        call_user_func([TaxLane::class, $method], $rawStringInput);

        $this->assertSame($rawStringInput, json_decode(CurlStub::request()['body'], true));
    }

    /**
     * Every case of all 9 new enums, keyed `EnumClass::CaseName` for a
     * readable dataset name.
     *
     * @return array<string, array{0: \UnitEnum&\BackedEnum}>
     */
    public static function everyEnumCase(): array
    {
        $cases = [];
        foreach ([
            VatMode::class,
            WhtAmountMode::class,
            WhtTransactionType::class,
            CgtTaxpayerType::class,
            CgtAssetType::class,
            DigitalAssetCategory::class,
            StampDutyInstrumentType::class,
            ImportDutyBand::class,
            CapitalAllowanceAssetClass::class,
        ] as $enumClass) {
            foreach ($enumClass::cases() as $case) {
                $cases["{$enumClass}::{$case->name}"] = [$case];
            }
        }
        return $cases;
    }

    /** @dataProvider everyEnumCase */
    public function testEveryEnumCaseJsonEncodesToItsScalarBackingValueNotAnObjectOrArray(
        \BackedEnum $case,
    ): void {
        $this->assertSame(json_encode($case->value), json_encode($case));
    }
}
