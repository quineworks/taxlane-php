<?php

declare(strict_types=1);

namespace TaxLane;

/**
 * Official PHP SDK for TaxLane's free Developer API (tax-lane#1722, spec
 * docs/product/developer-api-php-sdk.md). One static method per /v1/*
 * endpoint, matching the JS/TS SDK's (sdk/) 13 function names 1:1 in
 * camelCase form -- see README.md for a quickstart per endpoint.
 *
 * A static facade rather than an instantiated client is the deliberate
 * PHP-idiomatic choice here (see the spec's "What ships"): this API has no
 * API key/config to hold as instance state, and TaxLane::calculatePaye(...)
 * reads as idiomatic to a Laravel developer without any actual Laravel
 * coupling.
 *
 * Every method takes the request body as a single associative array (the
 * real camelCase JSON keys, no snake_case translation layer) plus an
 * optional trailing $baseUrl, and returns
 * ['data' => <parsed JSON response>, 'rateLimit' => ['limit' => int,
 * 'remaining' => int, 'reset' => int]] -- 'data' is a plain associative
 * array, not a generated class/DTO, since PHP has no structural-typing
 * import across a package boundary to generate one from without a second
 * schema to drift from (tax-lane#1889). Each method's docblock documents
 * 'data''s top-level keys, sourced from developersContent.tsx's
 * *_RESPONSE examples.
 *
 * Unknown/misspelled request keys are passed straight through to the API
 * and surfaced via that endpoint's existing 400 validation, not caught
 * client-side.
 *
 * @phpstan-type TaxLanePayeResult array{
 *     taxableIncome: int|float,
 *     payeTax: int|float,
 *     annualTax: int|float,
 *     monthlyTax: int|float,
 *     reliefs: array{
 *         rentRelief: int|float,
 *         pensionRelief: int|float,
 *         nhfRelief: int|float,
 *         nhisRelief: int|float,
 *         lifeAssurancePremiumRelief: int|float,
 *         housingLoanInterestRelief: int|float,
 *         minimumWageExempt: bool,
 *         taxableTerminationBenefit: int|float,
 *     },
 *     bandBreakdown: list<array{from: int|float, to: int|float, rate: float, taxInBand: int|float}>,
 * }
 */
final class TaxLane
{
    // Matches web/src/lib/api/config.ts's production default -- not
    // imported from there directly since that constant lives in the web
    // app's own build, not this standalone package (mirrors
    // sdk/src/client.ts's and sdk-python's own comment).
    public const API_BASE_URL = 'https://api.taxlane.ng';

    // Sent as the User-Agent below -- bumped automatically by
    // sdk-php-auto-tag.yml as part of the commit it tags (tax-lane#3495
    // review), so this always matches the tag a consumer actually
    // installed. Needed here, unlike the JS/Python SDKs: ext-curl sends no
    // User-Agent at all by default, where fetch/urllib both already send a
    // non-blank one.
    public const VERSION = '0.1.118';

    private function __construct()
    {
        // Static-only facade -- no instance state, see class docblock.
    }

    /** @var string|null null means no global override is configured; see setBaseUrl(). */
    private static ?string $configuredBaseUrl = null;

    /**
     * Sets a global base-URL override applied to every subsequent call --
     * takes precedence over the TAXLANE_BASE_URL environment variable, but
     * still loses to an explicit per-call $baseUrl argument. Pass null to
     * clear it, falling back to TAXLANE_BASE_URL / self::API_BASE_URL
     * again. Useful for an application bootstrap (a Laravel
     * AppServiceProvider::boot()) or a test suite's setUp() that wants to
     * point every call at a staging/local API without threading $baseUrl
     * through every call site -- see README.md's "Base URL" section.
     */
    public static function setBaseUrl(?string $baseUrl): void
    {
        self::$configuredBaseUrl = $baseUrl;
    }

    /**
     * Resolves the base URL for one call, highest precedence first: the
     * explicit per-call $baseUrl argument, self::$configuredBaseUrl (set
     * via setBaseUrl()), the TAXLANE_BASE_URL environment variable (read
     * fresh via getenv() on every call, never cached, so a test's
     * putenv() takes effect immediately), then self::API_BASE_URL. Shared
     * by attempt() (single request) and runWave() (calculateMany()'s
     * batched path) so both honor the same precedence.
     */
    private static function resolveBaseUrl(?string $explicit): string
    {
        if ($explicit !== null) {
            return $explicit;
        }
        if (self::$configuredBaseUrl !== null) {
            return self::$configuredBaseUrl;
        }
        $env = getenv('TAXLANE_BASE_URL');
        if ($env !== false && $env !== '') {
            return $env;
        }
        return self::API_BASE_URL;
    }

    /**
     * Calculates PAYE tax exactly the way POST /v1/paye does. Only
     * `grossAnnualIncome` is required -- every other field defaults to 0.
     *
     * @param array<string, mixed> $input `grossAnnualIncome`,
     *     `secondaryAnnualIncome`, `annualRentPaid`, `terminationBenefit`,
     *     `pensionContribution`, `nhfContribution`, `nhisContribution`,
     *     `lifeAssurancePremiumContribution`.
     * @return array{data: TaxLanePayeResult, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     *     `data` has `taxableIncome`, `payeTax`, `annualTax`, `monthlyTax`,
     *     a `reliefs` breakdown, and a `bandBreakdown` array.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculatePaye(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/paye', $input, $baseUrl);
    }

    /**
     * Finds the `grossAnnualIncome` that nets exactly `$input['targetAnnualNet']`
     * after PAYE, by bisecting against self::calculatePaye() itself -- never a
     * second, hand-derived inverse formula, so this can never disagree with
     * the forward calculation (same reasoning web/src/lib/tax/paye.ts's
     * solveGrossFromNet() already documents for itself, which this ports --
     * docs/product/php-sdk-net-to-gross-paye-solver.md in the taxlane-php
     * mirror, taxlane-php#64).
     *
     * `secondaryAnnualIncome`, if present, is held fixed and added on top of
     * the solved primary gross at every trial evaluation -- calculatePaye()
     * itself already combines `grossAnnualIncome + secondaryAnnualIncome` for
     * its tax calculation, so passing it through unchanged on every trial
     * gets this right for free, matching web/src/lib/tax/paye.ts's own
     * `ReliefInputs` treatment.
     *
     * Every evaluation inside the bisection is a real self::calculatePaye()
     * call (reusing post()/attempt() unchanged, including their existing
     * 429/5xx/connection retry budgets) -- typically a few dozen round-trips
     * per call, so don't call this in a loop over many employees at once;
     * see README.md's "Rate limits" section.
     *
     * `targetAnnualNet` is marked optional (`?:`) in the shape below, even
     * though it's documented and enforced as required above, so PHPStan
     * doesn't treat the runtime presence/type check right below as
     * always-true dead code -- an actual caller is untyped PHP, not bound
     * by this docblock.
     *
     * @param array{targetAnnualNet?: float|int, secondaryAnnualIncome?: float|int, annualRentPaid?: float|int, terminationBenefit?: float|int, pensionContribution?: float|int, nhfContribution?: float|int, nhisContribution?: float|int, lifeAssurancePremiumContribution?: float|int} $input
     * @return array{data: array{grossAnnualIncome: float, result: TaxLanePayeResult}, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     * @throws \InvalidArgumentException if `targetAnnualNet` is missing,
     *     non-numeric, or negative -- caught client-side, before any network
     *     call (same posture calculateMany()'s assertBatchable() already
     *     takes for a programmer error this SDK can validate locally).
     * @throws TaxLaneApiException|TaxLaneConnectionException from whichever
     *     underlying calculatePaye() call fails -- a solve in progress does
     *     not swallow a real error.
     */
    public static function solveGrossFromNetPaye(array $input, ?string $baseUrl = null): array
    {
        $targetAnnualNet = $input['targetAnnualNet'] ?? null;
        if (!is_int($targetAnnualNet) && !is_float($targetAnnualNet)) {
            throw new \InvalidArgumentException(
                'TaxLane::solveGrossFromNetPaye() requires a numeric "targetAnnualNet".'
            );
        }
        if ($targetAnnualNet < 0) {
            throw new \InvalidArgumentException(
                'TaxLane::solveGrossFromNetPaye() requires a non-negative "targetAnnualNet".'
            );
        }

        $reliefInputs = $input;
        unset($reliefInputs['targetAnnualNet']);

        if ($targetAnnualNet === 0 || $targetAnnualNet === 0.0) {
            return self::solvedGrossFromNetResponse(0.0, $reliefInputs, $baseUrl);
        }

        if (self::netIncomeAtPaye((float) self::MIN_WAGE_ANNUAL_THRESHOLD, $reliefInputs, $baseUrl) >= $targetAnnualNet) {
            $gross = self::bisectGrossFromNet(
                0.0,
                (float) self::MIN_WAGE_ANNUAL_THRESHOLD,
                (float) $targetAnnualNet,
                $reliefInputs,
                $baseUrl
            );
        } else {
            $hi = (float) $targetAnnualNet;
            while (self::netIncomeAtPaye($hi, $reliefInputs, $baseUrl) < $targetAnnualNet) {
                if ($hi >= self::GROSS_SEARCH_CEILING) {
                    // web/src/lib/tax/paye.ts's solveGrossFromNet() returns
                    // Infinity here (an in-process JS evaluation tolerates
                    // it fine); every evaluation here is a real network call
                    // instead, and Infinity isn't valid JSON -- clamp to the
                    // ceiling rather than letting json_encode() throw on the
                    // next calculatePaye() call. Unreachable for any
                    // realistic target: it requires PAYE on a
                    // ₦1-trillion/yr gross to still net less than the
                    // target.
                    $hi = (float) self::GROSS_SEARCH_CEILING;
                    break;
                }
                $hi = min($hi * 2, self::GROSS_SEARCH_CEILING);
            }
            $gross = self::bisectGrossFromNet(0.0, $hi, (float) $targetAnnualNet, $reliefInputs, $baseUrl);
        }

        return self::solvedGrossFromNetResponse($gross, $reliefInputs, $baseUrl);
    }

    // Ported from web/src/lib/tax/paye.ts's identically-named/-valued
    // constants -- see solveGrossFromNetPaye()'s own docblock.
    private const MIN_WAGE_ANNUAL_THRESHOLD = 840_000;
    private const GROSS_SEARCH_CEILING = 1_000_000_000_000;
    private const BISECTION_MAX_ITERATIONS = 60;
    private const BISECTION_TOLERANCE = 1;

    /**
     * One bisection step's net-income reading -- a real self::calculatePaye()
     * call, never a hand-derived formula (see solveGrossFromNetPaye()'s own
     * docblock).
     *
     * @param array<string, mixed> $reliefInputs
     */
    private static function netIncomeAtPaye(float $gross, array $reliefInputs, ?string $baseUrl): float
    {
        $response = self::calculatePaye(['grossAnnualIncome' => $gross] + $reliefInputs, $baseUrl);
        return $gross - (float) $response['data']['annualTax'];
    }

    /**
     * Assumes netIncomeAtPaye() is non-decreasing across [$lo, $hi] (true
     * within a single branch either side of the minimum-wage cliff -- see
     * solveGrossFromNetPaye()'s own docblock) and converges toward the
     * smallest gross whose net meets $targetAnnualNet.
     *
     * @param array<string, mixed> $reliefInputs
     */
    private static function bisectGrossFromNet(
        float $lo,
        float $hi,
        float $targetAnnualNet,
        array $reliefInputs,
        ?string $baseUrl
    ): float {
        for ($i = 0; $i < self::BISECTION_MAX_ITERATIONS && $hi - $lo >= self::BISECTION_TOLERANCE; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::netIncomeAtPaye($mid, $reliefInputs, $baseUrl) < $targetAnnualNet) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        return $lo;
    }

    /**
     * Builds the final `{grossAnnualIncome, result}` pair (and envelope)
     * from a solved gross, via one last self::calculatePaye() call -- so
     * `result` is always exactly what calling calculatePaye() on the solved
     * gross would itself return, never re-derived from an earlier
     * bisection step's reading.
     *
     * @param array<string, mixed> $reliefInputs
     * @return array{data: array{grossAnnualIncome: float, result: array<string, mixed>}, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     */
    private static function solvedGrossFromNetResponse(float $gross, array $reliefInputs, ?string $baseUrl): array
    {
        $response = self::calculatePaye(['grossAnnualIncome' => $gross] + $reliefInputs, $baseUrl);
        return [
            'data' => ['grossAnnualIncome' => $gross, 'result' => $response['data']],
            'rateLimit' => $response['rateLimit'],
            'requestId' => $response['requestId'],
        ];
    }

    /**
     * Calculates PAYE for any number of employees -- `results[i]` is
     * exactly what calculatePaye() would return for `employees[i]`, in the
     * same order, regardless of how many requests it took server-side. An
     * invalid item throws, prefixed `employees[i].` (always your original
     * array's index, not a chunk-local one) so you can find the failing
     * row; there is no partial-success mode.
     *
     * More than self::MAX_PAYROLL_BATCH_SIZE employees are transparently
     * split into sequential self::MAX_PAYROLL_BATCH_SIZE-sized requests
     * and stitched back into one `results` array -- the API itself rejects
     * a single request over that size outright (tax-lane:backend/src/
     * api-lambda.ts, docs/product/php-sdk-payroll-batch-auto-chunking.md
     * in the taxlane-php mirror). `rateLimit` reflects the last chunk's
     * reading; a `rateLimit` has no single meaning across several
     * requests. Each chunk gets its own independent 429/5xx/connection
     * retry budget via the unchanged post() below. A ≤self::
     * MAX_PAYROLL_BATCH_SIZE call takes the exact same single-request path
     * as before this method existed -- byte-for-byte unchanged.
     *
     * @param array{employees?: array<int, array<string, mixed>>} $input
     * @return array{data: array{results: list<TaxLanePayeResult>}, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculatePayrollBatch(array $input, ?string $baseUrl = null): array
    {
        $employees = $input['employees'] ?? [];
        if (count($employees) <= self::MAX_PAYROLL_BATCH_SIZE) {
            return self::post('/v1/payroll/batch', $input, $baseUrl);
        }

        $results = [];
        $rateLimit = null;
        $requestId = null;
        foreach (array_chunk($employees, self::MAX_PAYROLL_BATCH_SIZE, true) as $chunk) {
            $offset = (int) array_key_first($chunk);
            try {
                $response = self::post('/v1/payroll/batch', ['employees' => array_values($chunk)], $baseUrl);
            } catch (TaxLaneApiException $e) {
                throw self::reindexBatchError($e, $offset);
            }
            $results = array_merge($results, $response['data']['results']);
            $rateLimit = $response['rateLimit']; // the last chunk's reading is the current one
            $requestId = $response['requestId']; // same convention -- the last chunk's reading is the current one
        }

        return ['data' => ['results' => $results], 'rateLimit' => $rateLimit, 'requestId' => $requestId];
    }

    // The API's own hard per-request cap (tax-lane:backend/src/
    // api-lambda.ts) -- calculatePayrollBatch() above chunks by exactly
    // this, not a smaller/configurable size (no reason to send fewer than
    // the server's own maximum per request, docs/product/
    // php-sdk-payroll-batch-auto-chunking.md).
    private const MAX_PAYROLL_BATCH_SIZE = 1000;

    /**
     * Rewrites a chunk-local `employees[N].`-prefixed message back to the
     * caller's original array index (chunk 2's local `employees[3]`
     * becomes `employees[1003]` for a chunk starting at offset 1000) --
     * every other exception (a non-`employees[N].`-prefixed
     * TaxLaneApiException, or a TaxLaneConnectionException, which isn't a
     * TaxLaneApiException at all) passes through calculatePayrollBatch()
     * untouched, since this is only ever called on one already caught as a
     * TaxLaneApiException.
     */
    private static function reindexBatchError(TaxLaneApiException $exception, int $offset): TaxLaneApiException
    {
        if (!preg_match('/^employees\[(\d+)\]\./', $exception->getMessage(), $matches)) {
            return $exception;
        }

        $message = preg_replace(
            '/^employees\[\d+\]\./',
            'employees[' . ((int) $matches[1] + $offset) . '].',
            $exception->getMessage()
        );

        $class = get_class($exception);
        return new $class(
            $message,
            $exception->getCode(),
            $exception->getRetryAfter(),
            $exception->getRateLimit(),
            $exception->getRequestId()
        );
    }

    /**
     * Calculates VAT exactly the way POST /v1/vat does, at the standard
     * 7.5% rate.
     *
     * @param array<string, mixed> $input `amount`, `mode`
     *     (`TaxLane\Enums\VatMode`, or the raw string
     *     "exclusive"|"inclusive"), `zeroRated`.
     * @return array{
     *     data: array{net: int|float, vat: int|float, gross: int|float},
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `net`, `vat`, `gross`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateVat(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/vat', $input, $baseUrl);
    }

    /**
     * Calculates Presumptive Tax exactly the way POST /v1/presumptive
     * does. `turnover` is the only field.
     *
     * @param array<string, mixed> $input `turnover`.
     * @return array{
     *     data: array{
     *         turnover: int|float,
     *         taxOwed: int|float,
     *         belowFloor: bool,
     *         monthlySetAside: int|float,
     *         turnoverToFloor: int|float,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `turnover`, `taxOwed`, `belowFloor`, `monthlySetAside`,
     *     `turnoverToFloor`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculatePresumptive(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/presumptive', $input, $baseUrl);
    }

    /**
     * Calculates Direct Assessment tax exactly the way POST
     * /v1/direct-assessment does. `turnover` and `allowableExpenses` are
     * required; capital allowance fields default to no capital
     * expenditure.
     *
     * @param array<string, mixed> $input `turnover`, `allowableExpenses`,
     *     `qualifyingCapitalExpenditure`, `capitalAllowanceAssetClass`
     *     (`TaxLane\Enums\CapitalAllowanceAssetClass`, or the equivalent
     *     raw string).
     * @return array{
     *     data: array{
     *         turnover: int|float,
     *         allowableExpenses: int|float,
     *         capitalAllowance: int|float,
     *         taxableProfit: int|float,
     *         taxOwed: int|float,
     *         effectiveRate: float,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `turnover`, `allowableExpenses`, `capitalAllowance`,
     *     `taxableProfit`, `taxOwed`, `effectiveRate`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateDirectAssessment(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/direct-assessment', $input, $baseUrl);
    }

    /**
     * Calculates Companies Income Tax exactly the way POST /v1/cit does.
     * `standardRate` is included only when `taxableProfit` is sent;
     * `developmentLevy` is included only when `assessableProfit` is sent --
     * the three are independently computed, not a single pipeline.
     *
     * @param array<string, mixed> $input `turnover`, `fixedAssets`,
     *     `isProfessionalServices`, `taxableProfit`, `assessableProfit`.
     * @return array{
     *     data: array{
     *         eligibility: array{
     *             turnover: int|float,
     *             fixedAssets: int|float,
     *             isProfessionalServices: bool,
     *             turnoverEligible: bool,
     *             fixedAssetsEligible: bool,
     *             eligible: bool,
     *             rate?: float,
     *         },
     *         standardRate?: array{taxableProfit: int|float, annualTax: int|float},
     *         developmentLevy?: array{assessableProfit: int|float, developmentLevy: int|float},
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `eligibility` always; `standardRate` and
     *     `developmentLevy` only when their triggering field was sent.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateCit(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/cit', $input, $baseUrl);
    }

    /**
     * Calculates Withholding Tax exactly the way POST /v1/wht does. Set
     * `mode` to "gross" if `amount` is the invoice figure, or "net" if
     * `amount` is the figure the payee should receive after withholding.
     *
     * @param array<string, mixed> $input `transactionType`
     *     (`TaxLane\Enums\WhtTransactionType`, or the equivalent raw
     *     string), `amount`, `mode` (`TaxLane\Enums\WhtAmountMode`, or
     *     the raw string "gross"|"net").
     * @return array{
     *     data: array{
     *         transactionType: string,
     *         mode: string,
     *         amount: int|float,
     *         rate: float,
     *         gross: int|float,
     *         withheld: int|float,
     *         net: int|float,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `transactionType`, `mode`, `amount`, `rate`, `gross`,
     *     `withheld`, `net`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateWht(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/wht', $input, $baseUrl);
    }

    /**
     * Calculates total employer cost exactly the way POST
     * /v1/employer-cost does. Only `annualBasicSalary` is required --
     * every allowance defaults to 0.
     *
     * @param array<string, mixed> $input `annualBasicSalary`,
     *     `annualHousingAllowance`, `annualTransportAllowance`,
     *     `annualOtherAllowances`, `annualRentPaid`.
     * @return array{
     *     data: array{
     *         annualGrossPay: int|float,
     *         pensionablePay: int|float,
     *         employerPensionContribution: int|float,
     *         employerNhisContribution: int|float,
     *         employerNsitfContribution: int|float,
     *         employerItfContribution: int|float,
     *         totalStatutoryEmployerCost: int|float,
     *         employeePaye: TaxLanePayeResult,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `annualGrossPay`, `pensionablePay`, the four statutory
     *     employer contributions, `totalStatutoryEmployerCost`, and a
     *     nested `employeePaye` object (the same shape calculatePaye()'s
     *     `data` returns, informational only).
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateEmployerCost(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/employer-cost', $input, $baseUrl);
    }

    /**
     * Calculates Capital Gains Tax exactly the way POST /v1/cgt does.
     * `digitalAssetCategory` is required when `assetType` is
     * "digital-asset", and ignored otherwise -- every other conditional
     * field is optional and only applies to its matching
     * `assetType`/`taxpayerType`.
     *
     * @param array<string, mixed> $input `taxpayerType`
     *     (`TaxLane\Enums\CgtTaxpayerType`, or the equivalent raw
     *     string), `assetType` (`TaxLane\Enums\CgtAssetType`, or the
     *     equivalent raw string), `disposalProceeds`, `costBase`,
     *     `isPrincipalPrivateResidence`,
     *     `isFullyReinvestedInNigerianShares`,
     *     `isRegulatedSecuritiesLendingTransfer`, `digitalAssetCategory`
     *     (`TaxLane\Enums\DigitalAssetCategory`, or the equivalent raw
     *     string), `otherAnnualTaxableIncome`, `isSmallCompany`.
     * @return array{
     *     data: array{
     *         chargeableGain: int|float,
     *         exempt: bool,
     *         exemptReason?: string,
     *         cgtLiability: int|float,
     *         vaWithholdingEstimate?: int|float,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `chargeableGain`, `exempt`, `exemptReason` (only when
     *     exempt), `cgtLiability`, and `vaWithholdingEstimate` (digital
     *     assets only, categories with a 1% disposal withholding).
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateCgt(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/cgt', $input, $baseUrl);
    }

    /**
     * Calculates Stamp Duty exactly the way POST /v1/stamp-duty does.
     *
     * @param array<string, mixed> $input `instrumentType`
     *     (`TaxLane\Enums\StampDutyInstrumentType`, or the equivalent
     *     raw string), `amount`.
     * @return array{
     *     data: array{
     *         instrumentType: string,
     *         amount: int|float,
     *         rate: float|null,
     *         duty: int|float,
     *         exempt: bool,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `instrumentType`, `amount`, `rate` (null for the two
     *     fixed-fee instrument types), `duty`, `exempt`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateStampDuty(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/stamp-duty', $input, $baseUrl);
    }

    /**
     * Calculates import duty and landed cost exactly the way POST
     * /v1/import-duty does. Pass `freight`/`insurance` as 0 (their
     * default) if you already have a combined CIF value in `fob`.
     *
     * @param array<string, mixed> $input `fob`, `freight`, `insurance`,
     *     `band` (`TaxLane\Enums\ImportDutyBand`, or the equivalent raw
     *     string), `customDutyRatePercent`.
     * @return array{
     *     data: array{
     *         fob: int|float,
     *         freight: int|float,
     *         insurance: int|float,
     *         cif: int|float,
     *         band: string,
     *         dutyRate: float,
     *         duty: int|float,
     *         surcharge: int|float,
     *         etls: int|float,
     *         fcs: int|float,
     *         vat: int|float,
     *         totalLandedCost: int|float,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `fob`, `freight`, `insurance`, `cif`, `band`,
     *     `dutyRate`, `duty`, `surcharge`, `etls`, `fcs`, `vat`,
     *     `totalLandedCost`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateImportDuty(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/import-duty', $input, $baseUrl);
    }

    /**
     * Calculates the employee NHF (National Housing Fund) contribution
     * exactly the way POST /v1/nhf-contribution does. `annualBasicSalary`
     * is the only field.
     *
     * @param array<string, mixed> $input `annualBasicSalary`.
     * @return array{
     *     data: array{
     *         annualBasicSalary: int|float,
     *         annualNhfContribution: int|float,
     *         monthlyNhfContribution: int|float,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `annualBasicSalary`, `annualNhfContribution`,
     *     `monthlyNhfContribution`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateNhfContribution(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/nhf-contribution', $input, $baseUrl);
    }

    /**
     * Calculates pension (RSA) contributions and a balance projection
     * exactly the way POST /v1/pension-contribution does. Only
     * `annualBasicSalary` is required -- every other field defaults as
     * documented below.
     *
     * @param array<string, mixed> $input `annualBasicSalary`,
     *     `annualHousingAllowance`, `annualTransportAllowance`,
     *     `voluntaryContribution`, `currentRsaBalance`, `yearsToProject`
     *     (defaults to 10, clamped to 50), `assumedAnnualGrowthRate`
     *     (defaults to 0.07).
     * @return array{
     *     data: array{
     *         pensionablePay: int|float,
     *         employeeContribution: int|float,
     *         employerContribution: int|float,
     *         voluntaryContribution: int|float,
     *         totalAnnualContribution: int|float,
     *         projection: list<array{year: int, balance: int|float}>,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `pensionablePay`, `employeeContribution`,
     *     `employerContribution`, `voluntaryContribution`,
     *     `totalAnnualContribution`, and `projection` (an array of
     *     `{year, balance}`).
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculatePensionContribution(array $input, ?string $baseUrl = null): array
    {
        return self::post('/v1/pension-contribution', $input, $baseUrl);
    }

    /**
     * Derives taxable profit from assessable profit exactly the way POST
     * /v1/capital-allowances does. Only `assessableProfit` is required --
     * every other field, including each rate class's sub-fields, defaults
     * to 0.
     *
     * Takes the same nested `capitalAllowances` shape the underlying
     * calculator uses (keyed `rate10`/`rate20`/`rate25`, each with
     * `qualifyingExpenditure`/`broughtForwardWrittenDownValue`) and flattens
     * it to the API's nine flat wire fields internally -- the API has never
     * accepted a nested request body.
     *
     * @param array{
     *     assessableProfit?: int|float,
     *     broughtForwardLossRelief?: int|float,
     *     broughtForwardUnclaimedCapitalAllowance?: int|float,
     *     capitalAllowances?: array<string, array{qualifyingExpenditure?: int|float, broughtForwardWrittenDownValue?: int|float}>
     * } $input
     * @return array{
     *     data: array{
     *         assessableProfit: int|float,
     *         lossReliefApplied: int|float,
     *         lossReliefCarriedForward: int|float,
     *         capitalAllowanceApplied: int|float,
     *         capitalAllowanceCarriedForward: int|float,
     *         taxableProfit: int|float,
     *     },
     *     rateLimit: array{limit: int, remaining: int, reset: int},
     *     requestId: ?string,
     * }
     *     `data` has `assessableProfit`, `lossReliefApplied`,
     *     `lossReliefCarriedForward`, `capitalAllowanceApplied`,
     *     `capitalAllowanceCarriedForward`, `taxableProfit`.
     * @throws TaxLaneApiException on a non-200 response.
     */
    public static function calculateCapitalAllowances(array $input, ?string $baseUrl = null): array
    {
        $rateClasses = $input['capitalAllowances'] ?? [];
        $body = [
            // No `?? 0` default here, unlike every other field below --
            // `assessableProfit` is the one required field, so a missing key
            // must reach the API as `null` and get its own 400, not silently
            // become 0 client-side.
            'assessableProfit' => $input['assessableProfit'] ?? null,
            'broughtForwardLossRelief' => $input['broughtForwardLossRelief'] ?? 0,
            'broughtForwardUnclaimedCapitalAllowance' => $input['broughtForwardUnclaimedCapitalAllowance'] ?? 0,
        ];
        foreach (['rate10', 'rate20', 'rate25'] as $rateClass) {
            $body["{$rateClass}QualifyingExpenditure"] = $rateClasses[$rateClass]['qualifyingExpenditure'] ?? 0;
            $body["{$rateClass}BroughtForwardWrittenDownValue"] =
                $rateClasses[$rateClass]['broughtForwardWrittenDownValue'] ?? 0;
        }
        return self::post('/v1/capital-allowances', $body, $baseUrl);
    }

    /**
     * Batches any of the 13 single-item calculate*() methods above (not
     * calculatePayrollBatch(), which already has its own server-side batch
     * endpoint and a deliberately different, fail-fast failure model --
     * see this method's own docblock). $method is the public method name
     * (`'calculateVat'`, not `'/v1/vat'`), the same key space fake()'s
     * $responses map already uses.
     *
     * $results is always the same length as $inputs, in the same order:
     * $results[$i] is either that item's success shape (exactly what
     * calling the single-item method standalone would have returned) or
     * the TaxLaneApiException/TaxLaneConnectionException it would have
     * thrown -- never thrown out of calculateMany() itself, since each
     * $inputs entry is an independent business record (500 separate
     * invoices, 300 separate vendor payments) where one bad row aborting
     * every other one is almost never what a caller actually wants
     * (unlike calculatePayrollBatch()'s one logical payroll run, which
     * stays fail-fast). A caller who does want all-or-nothing gets it
     * back trivially:
     * `foreach ($results as $r) { if ($r instanceof \Throwable) throw $r; }`.
     *
     * Internally dispatches in fixed-size waves of self::BATCH_CONCURRENCY
     * via curl_multi_* (docs/product/
     * php-sdk-calculate-many-concurrent-batch.md in the taxlane-php
     * mirror -- the API's 50 req/sec Gateway ceiling is shared globally
     * across every caller, not per-caller, so this is deliberately not
     * configurable). Reuses post()'s own 429/5xx/connection retry decision
     * table (classifyRetry() below), batched once per wave rather than
     * independently per item: once every item in a wave has either
     * succeeded or failed terminally, calculateMany() sleeps once for
     * whichever retryable item needs the longest wait, then re-dispatches
     * only the items still owed a retry as the next wave.
     *
     * In fake mode (TaxLane::fake()), bypasses curl_multi_* and the real
     * network entirely, resolving each item through the same resolveFake()
     * path post() already uses, in order, so TaxLane::recorded() gets one
     * entry per item.
     *
     * @param list<array<string, mixed>> $inputs
     * @return list<array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}|TaxLaneApiException|TaxLaneConnectionException>
     * @throws \InvalidArgumentException if $method is "calculatePayrollBatch" or not one of the 13 batchable methods.
     */
    public static function calculateMany(string $method, array $inputs, ?string $baseUrl = null): array
    {
        $path = self::assertBatchable($method);

        if ($inputs === []) {
            return [];
        }

        if (self::$fakeResponses !== null) {
            return array_map(
                static fn (array $input): array|TaxLaneApiException => self::resolveFakeOne($path, $input),
                array_values($inputs)
            );
        }

        $pending = [];
        foreach (array_values($inputs) as $i => $input) {
            $pending[] = new BatchItem($i, $input);
        }

        $results = [];
        while ($pending !== []) {
            $wave = array_splice($pending, 0, self::BATCH_CONCURRENCY);
            $longestWait = 0.0;
            foreach (self::runWave($path, $wave, $baseUrl) as [$item, $outcome]) {
                if ($outcome instanceof TaxLaneException) {
                    [$shouldRetry, $wait] = self::classifyRetry($outcome, $item);
                    if ($shouldRetry) {
                        $pending[] = $item;
                        $longestWait = max($longestWait, $wait);
                        continue;
                    }
                }
                $results[$item->index] = $outcome;
            }
            if ($longestWait > 0.0) {
                usleep((int) ($longestWait * 1_000_000));
            }
        }

        ksort($results);
        return array_values($results);
    }

    // The fixed concurrency ceiling calculateMany() dispatches in -- not a
    // parameter (see that method's own docblock): a configurable knob is
    // also the most likely way a caller accidentally becomes a bad citizen
    // of the shared, not-per-caller rate limit this exists to respect.
    private const BATCH_CONCURRENCY = 5;

    /**
     * Validates $method is one of the 13 batchable calculate*() methods
     * and returns its REST path (looked up via METHOD_BY_PATH, the same
     * table resolveFake() already uses, rather than a second hand-written
     * map that could drift from it) -- throws \InvalidArgumentException
     * for "calculatePayrollBatch" (see calculateMany()'s own docblock) or
     * any other unrecognized name, before any network call.
     */
    private static function assertBatchable(string $method): string
    {
        $path = array_search($method, self::METHOD_BY_PATH, true);
        if ($path === false || $method === 'calculatePayrollBatch') {
            throw new \InvalidArgumentException(
                "TaxLane::calculateMany() doesn't support \"{$method}\" -- pass the name of one of the 13 "
                . 'single-item calculate*() methods (not calculatePayrollBatch, which has its own batch endpoint).'
            );
        }

        return $path;
    }

    /**
     * calculateMany()'s fake-mode path for one item -- isolates
     * resolveFake()'s throw per item instead of letting it abort the whole
     * batch, the same partial-success contract the real-network path
     * offers. TaxLaneFakeNotConfiguredException (a missing fake()
     * response, a test setup bug rather than a modeled API failure) is
     * deliberately NOT caught here -- it still aborts calculateMany()
     * immediately, same as it would for a single calculate*() call.
     *
     * @param array<string, mixed> $input
     * @return array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}|TaxLaneApiException
     */
    private static function resolveFakeOne(string $path, array $input): array|TaxLaneApiException
    {
        try {
            return self::resolveFake($path, $input);
        } catch (TaxLaneApiException $e) {
            return $e;
        }
    }

    /**
     * Dispatches up to self::BATCH_CONCURRENCY items at once via
     * curl_multi_*, waits for the whole wave to finish, then returns each
     * item paired with its outcome (the success shape, or the
     * TaxLaneApiException/TaxLaneConnectionException that item's call
     * would have thrown standalone) -- never throws itself, so one item's
     * failure can never abort its wave-mates. Shares curlOptions() and
     * resolveResponse() with attempt() below rather than duplicating the
     * cURL option construction or the status/header decision table a
     * second time.
     *
     * @param list<BatchItem> $wave
     * @return list<array{0: BatchItem, 1: array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}|TaxLaneApiException|TaxLaneConnectionException}>
     */
    private static function runWave(string $path, array $wave, ?string $baseUrl): array
    {
        $url = self::resolveBaseUrl($baseUrl) . $path;
        $mh = curl_multi_init();
        /** @var array<int|string, array{item: BatchItem, headers: array<string, string>}> */
        $byHandle = [];

        foreach ($wave as $item) {
            $json = json_encode($item->input, JSON_THROW_ON_ERROR);
            $ch = curl_init($url);
            $id = self::handleKey($ch);
            $byHandle[$id] = ['item' => $item, 'headers' => []];
            curl_setopt_array($ch, self::curlOptions(
                $json,
                static function ($curlHandle, string $header) use ($id, &$byHandle): int {
                    $parts = explode(':', $header, 2);
                    if (count($parts) === 2) {
                        $byHandle[$id]['headers'][strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($header);
                }
            ));
            curl_multi_add_handle($mh, $ch);
        }

        do {
            curl_multi_exec($mh, $stillRunning);
            if ($stillRunning > 0) {
                curl_multi_select($mh);
            }
        } while ($stillRunning > 0);

        $outcomes = [];
        while (($info = curl_multi_info_read($mh)) !== false) {
            $ch = $info['handle'];
            $id = self::handleKey($ch);
            $item = $byHandle[$id]['item'];
            $headers = $byHandle[$id]['headers'];

            if ($info['result'] !== \CURLE_OK) {
                $outcome = new TaxLaneConnectionException('TaxLane request failed: ' . curl_error($ch));
            } else {
                $body = (string) curl_multi_getcontent($ch);
                $status = (int) curl_getinfo($ch, \CURLINFO_HTTP_CODE);
                try {
                    $outcome = self::resolveResponse($status, $body, $headers);
                } catch (TaxLaneApiException $e) {
                    $outcome = $e;
                }
            }

            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $outcomes[] = [$item, $outcome];
        }

        curl_multi_close($mh);

        return $outcomes;
    }

    /**
     * A real curl_init()/curl_multi_info_read() handle is a \CurlHandle
     * object, which PHP (since 8.0) refuses as an array key -- see
     * php.watch/versions/8.0/resource-CurlHandle. spl_object_id() gives
     * runWave()'s $byHandle map a stable int key for it instead. Tests
     * stub curl_init() to return a plain string id rather than a real
     * \CurlHandle, which is already a valid array key, so it passes
     * through unchanged.
     */
    private static function handleKey(object|string $ch): int|string
    {
        return is_object($ch) ? spl_object_id($ch) : $ch;
    }

    /**
     * Mirrors post()'s own 429/5xx/connection retry decision table
     * exactly, for one calculateMany() item -- computed rather than slept
     * inline, since the wave loop needs to know *whether* and *how long*
     * to wait without sleeping immediately (every item in a wave is
     * classified first; the loop sleeps once for the longest wait among
     * them, not once per item). Mutates $item's own attempt counters,
     * independent of every other item's.
     *
     * @return array{0: bool, 1: float} [$shouldRetry, $waitSeconds]
     */
    private static function classifyRetry(TaxLaneException $e, BatchItem $item): array
    {
        if ($e instanceof TaxLaneRateLimitException) {
            if ($item->rateLimitAttempt >= self::MAX_RETRIES) {
                return [false, 0.0];
            }
            $item->rateLimitAttempt++;
            return [true, (float) min($e->getRetryAfter() ?? 1, self::MAX_RETRY_WAIT_SECONDS)];
        }

        $isTransient = $e instanceof TaxLaneConnectionException
            || ($e instanceof TaxLaneApiException && $e->getCode() >= 500);
        if (!$isTransient || $item->transientAttempt >= self::MAX_TRANSIENT_RETRIES) {
            return [false, 0.0];
        }

        $item->transientAttempt++;
        $base = min(
            self::TRANSIENT_BACKOFF_BASE_SECONDS * (2 ** ($item->transientAttempt - 1)),
            self::TRANSIENT_BACKOFF_CAP_SECONDS
        );
        return [true, random_int(0, (int) ($base * 1_000_000)) / 1_000_000];
    }

    // 1 retry => at most 2 attempts total; see post()'s docblock.
    private const MAX_RETRIES = 1;

    // Caps the wait even if a 429's Retry-After asks for longer -- same
    // "don't hang the calling process forever" reasoning as the hardcoded
    // cURL timeouts below.
    private const MAX_RETRY_WAIT_SECONDS = 5;

    // A separate, independent retry budget for a 5xx/connection failure --
    // 2 retries => at most 3 attempts total, bigger than the 429 budget
    // above because there's no Retry-After-equivalent signal to tell the
    // caller how long a genuinely transient blip needs (docs/product/
    // php-sdk-retry-5xx-connection-errors.md in the taxlane-php mirror).
    private const MAX_TRANSIENT_RETRIES = 2;

    // Doubles each retry (0.25s, 0.5s) before TRANSIENT_BACKOFF_CAP_SECONDS
    // caps it and full jitter is applied.
    private const TRANSIENT_BACKOFF_BASE_SECONDS = 0.25;

    // Ceiling on the backoff *before* jitter is applied -- same
    // "don't hang the calling process forever" reasoning as
    // MAX_RETRY_WAIT_SECONDS above.
    private const TRANSIENT_BACKOFF_CAP_SECONDS = 2.0;

    // Built once from the 14 existing self::post($path, ...) call sites
    // above -- lets resolveFake() translate the internal REST path back to
    // the public method name a fake()'d consumer actually called, without
    // threading a method name through every one of those 14 call sites
    // (docs/product/php-sdk-test-fake-mode.md).
    private const METHOD_BY_PATH = [
        '/v1/paye' => 'calculatePaye',
        '/v1/payroll/batch' => 'calculatePayrollBatch',
        '/v1/vat' => 'calculateVat',
        '/v1/presumptive' => 'calculatePresumptive',
        '/v1/direct-assessment' => 'calculateDirectAssessment',
        '/v1/cit' => 'calculateCit',
        '/v1/wht' => 'calculateWht',
        '/v1/employer-cost' => 'calculateEmployerCost',
        '/v1/cgt' => 'calculateCgt',
        '/v1/stamp-duty' => 'calculateStampDuty',
        '/v1/import-duty' => 'calculateImportDuty',
        '/v1/nhf-contribution' => 'calculateNhfContribution',
        '/v1/pension-contribution' => 'calculatePensionContribution',
        '/v1/capital-allowances' => 'calculateCapitalAllowances',
    ];

    /** @var array<string, array<string, mixed>|FakeErrorResponse>|null null means fake mode is off */
    private static ?array $fakeResponses = null;

    /** @var list<array{method: string, input: array<string, mixed>}> */
    private static array $recorded = [];

    /**
     * Turns on fake mode: every subsequent call to any `calculate*()`
     * method below returns a canned response (or throws, per fakeError())
     * instead of making a real network call, until resetFake() is called.
     * $responses is keyed by the public method name a consumer actually
     * calls (`calculatePaye`, not `/v1/paye`) -- see README.md's "Testing"
     * section for the full write-up and docs/product/
     * php-sdk-test-fake-mode.md for the spec this implements.
     *
     * A method call with no matching key in $responses throws
     * TaxLaneFakeNotConfiguredException rather than silently falling
     * through to the real network -- a half-configured fake that quietly
     * lets *some* calls reach production is a worse footgun than a hard
     * failure.
     *
     * @param array<string, array<string, mixed>|FakeErrorResponse> $responses
     */
    public static function fake(array $responses = []): void
    {
        self::$fakeResponses = $responses;
        self::$recorded = [];
    }

    /**
     * Turns fake mode back off -- every subsequent call hits the real
     * network again, today's unchanged behavior -- and clears recorded().
     * Call this in your test suite's tearDown()/afterEach, the same
     * convention tests/CurlStub::reset() already documents for itself.
     */
    public static function resetFake(): void
    {
        self::$fakeResponses = null;
        self::$recorded = [];
    }

    /**
     * Every call made since the last fake()/resetFake(), in order --
     * populated in fake mode only, so this never also logs real network
     * calls. Lets a consumer assert what their own code sent without
     * needing a mock framework.
     *
     * @return list<array{method: string, input: array<string, mixed>}>
     */
    public static function recorded(): array
    {
        return self::$recorded;
    }

    /**
     * A factory for use as a value inside fake()'s $responses map, in
     * place of a plain array, to make that method throw instead of
     * return. $status === 429 throws TaxLaneRateLimitException; anything
     * else throws the base TaxLaneApiException -- exactly the exception
     * type a consumer's own code would see from the real API. The
     * returned object is opaque: construct it only via this factory and
     * pass it straight into fake(), never inspect it directly.
     */
    public static function fakeError(int $status, string $message, ?int $retryAfter = null): object
    {
        return new FakeErrorResponse($status, $message, $retryAfter);
    }

    /**
     * Looks up self::METHOD_BY_PATH[$path], records
     * ['method' => ..., 'input' => $body] into $recorded, then returns the
     * canned success shape or throws per the mapped value. $baseUrl is
     * ignored by the caller below -- a faked call never touches any URL,
     * local or production, so there's nothing for it to do with it.
     *
     * @param array<string, mixed> $body
     * @return array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     */
    private static function resolveFake(string $path, array $body): array
    {
        $method = self::METHOD_BY_PATH[$path];
        self::$recorded[] = ['method' => $method, 'input' => $body];

        if (!array_key_exists($method, self::$fakeResponses)) {
            throw new TaxLaneFakeNotConfiguredException(
                "TaxLane::fake() has no response configured for \"{$method}\"."
            );
        }

        $response = self::$fakeResponses[$method];

        if ($response instanceof FakeErrorResponse) {
            throw $response->status === 429
                ? new TaxLaneRateLimitException($response->message, $response->status, $response->retryAfter)
                : new TaxLaneApiException($response->message, $response->status, $response->retryAfter);
        }

        // A plain array becomes `data` with a synthesized `rateLimit`,
        // unless it already has both a `data` and a `rateLimit` key, in
        // which case that shape is used verbatim (for the rare test that
        // cares about a specific `remaining`/`reset` value) -- `requestId`
        // defaults to null here too unless the caller's array already
        // supplies it explicitly, since a faked response has no real HTTP
        // response to parse one from.
        if (array_key_exists('data', $response) && array_key_exists('rateLimit', $response)) {
            /** @var array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId?: ?string} $response */
            return $response + ['requestId' => null];
        }

        return [
            'data' => $response,
            'rateLimit' => ['limit' => 50, 'remaining' => 49, 'reset' => time() + 60],
            'requestId' => null,
        ];
    }

    /**
     * No auth, no configurable retry/backoff -- the API has no auth to
     * work around and this SDK has no config surface (see the spec's
     * "Explicit non-goals"). A connect/read timeout is hardcoded below
     * (docs/product/php-sdk-exception-hierarchy-and-timeouts.md).
     *
     * Retries exactly once on a 429, honoring Retry-After (capped at
     * MAX_RETRY_WAIT_SECONDS, defaulting to 1s if the header is somehow
     * absent) -- safe to do automatically because every endpoint this SDK
     * calls is a pure, side-effect-free calculation (taxlane-php#41,
     * docs/product/php-sdk-auto-retry-429.md in that mirror repo).
     *
     * Also retries, via a second and independent budget (up to
     * MAX_TRANSIENT_RETRIES retries, capped-exponential backoff with full
     * jitter -- no Retry-After-equivalent exists for these), a
     * TaxLaneConnectionException or a TaxLaneApiException whose status is
     * >= 500: same side-effect-free reasoning applies identically to a
     * dropped connection or a transient 5xx as to a 429 (docs/product/
     * php-sdk-retry-5xx-connection-errors.md in that mirror repo). A plain
     * 4xx other than 429 still throws immediately, unchanged -- a
     * request-shape error produces the identical result on every retry.
     *
     * In fake mode (TaxLane::fake()), bypasses this retry loop -- and the
     * real network -- entirely; see resolveFake().
     *
     * @param array<string, mixed> $body
     * @return array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     */
    private static function post(string $path, array $body, ?string $baseUrl): array
    {
        if (self::$fakeResponses !== null) {
            return self::resolveFake($path, $body);
        }

        $rateLimitAttempt = 0;
        $transientAttempt = 0;
        while (true) {
            try {
                return self::attempt($path, $body, $baseUrl);
            } catch (TaxLaneRateLimitException $e) {
                if ($rateLimitAttempt >= self::MAX_RETRIES) {
                    throw $e;
                }
                $rateLimitAttempt++;
                $wait = min($e->getRetryAfter() ?? 1, self::MAX_RETRY_WAIT_SECONDS);
                usleep($wait * 1_000_000);
            } catch (TaxLaneConnectionException | TaxLaneApiException $e) {
                // A 429 is already handled above (it's a
                // TaxLaneRateLimitException, a TaxLaneApiException subtype)
                // -- this branch only ever sees a TaxLaneConnectionException
                // or a *non*-429 TaxLaneApiException.
                $isTransient = $e instanceof TaxLaneConnectionException || $e->getCode() >= 500;
                if (!$isTransient || $transientAttempt >= self::MAX_TRANSIENT_RETRIES) {
                    throw $e;
                }
                $transientAttempt++;
                $base = min(
                    self::TRANSIENT_BACKOFF_BASE_SECONDS * (2 ** ($transientAttempt - 1)),
                    self::TRANSIENT_BACKOFF_CAP_SECONDS
                );
                // Full jitter (AWS Builders' Library's recommended
                // default): a uniform random wait between 0 and $base, not
                // a fixed delay plus jitter -- avoids every caller hitting
                // a flaky endpoint at the same instant from retrying in
                // lockstep.
                $wait = random_int(0, (int) ($base * 1_000_000)) / 1_000_000;
                usleep((int) ($wait * 1_000_000));
            }
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     */
    private static function attempt(string $path, array $body, ?string $baseUrl): array
    {
        $url = self::resolveBaseUrl($baseUrl) . $path;
        $json = json_encode($body, JSON_THROW_ON_ERROR);

        /** @var array<string, string> $responseHeaders keyed by lowercase header name */
        $responseHeaders = [];

        // curl_* below are called unqualified so tests/CurlStub.php can
        // shadow them for this namespace only -- PHP resolves an
        // unqualified function call against the calling code's own
        // namespace first, falling back to the global namespace only if no
        // such function is defined there. See CurlStub.php's own docblock.
        $ch = curl_init($url);
        curl_setopt_array($ch, self::curlOptions(
            $json,
            static function ($ch, string $header) use (&$responseHeaders): int {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($header);
            }
        ));

        $responseBody = curl_exec($ch);
        if ($responseBody === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new TaxLaneConnectionException("TaxLane request failed: {$error}");
        }

        $status = (int) curl_getinfo($ch, \CURLINFO_HTTP_CODE);
        curl_close($ch);

        return self::resolveResponse($status, (string) $responseBody, $responseHeaders);
    }

    /**
     * The cURL options every request -- single (attempt()) or batched
     * (runWave()) -- sends, parameterized only by the JSON body and the
     * header callback (a single request's $responseHeaders local vs. a
     * batch wave's per-handle map -- see runWave()'s own comment on why
     * that callback can't just be this same closure reused across
     * handles).
     *
     * @return array<int, mixed>
     */
    private static function curlOptions(string $json, callable $onHeader): array
    {
        return [
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => $json,
            \CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_USERAGENT => 'quineworks-taxlane-php/' . self::VERSION . ' PHP/' . \PHP_VERSION,
            // Generous enough that a slow but healthy response never trips
            // it (this API's calculators are pure, synchronous, sub-second
            // server-side work), tight enough that a stalled connection
            // fails fast instead of hanging the calling process forever --
            // curl's own default is no timeout at all.
            \CURLOPT_CONNECTTIMEOUT => 5,
            \CURLOPT_TIMEOUT => 30,
            // Captured over CURLOPT_HEADER + CURLINFO_HEADER_SIZE splitting
            // since curl invokes this once per header line regardless of
            // casing on the wire -- lowercase the name here so lookups
            // below don't have to care that the Lambda/Gateway sends
            // `X-RateLimit-*` while curl could hand back any case.
            \CURLOPT_HEADERFUNCTION => $onHeader,
        ];
    }

    /**
     * The shared non-200/200 decision table both attempt() (single
     * request) and runWave() (one batched item) resolve a finished
     * request's status/body/headers through -- throws
     * TaxLaneRateLimitException/TaxLaneApiException on a non-200 exactly
     * as attempt() always has; runWave() catches that throw per item
     * instead of letting it propagate, so one item's failure can't abort
     * its wave-mates.
     *
     * @param array<string, string> $responseHeaders keyed by lowercase header name
     * @return array{data: array<string, mixed>, rateLimit: array{limit: int, remaining: int, reset: int}, requestId: ?string}
     * @throws TaxLaneApiException
     */
    private static function resolveResponse(int $status, string $responseBody, array $responseHeaders): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode($responseBody, true);

        // API Gateway sets this unconditionally on every response, success
        // or error (live-confirmed, docs/product/
        // php-sdk-request-id-for-support-correlation.md) -- read once here,
        // same as the rate-limit headers below, and threaded into both the
        // success return and the non-200 throw so a caller can hand TaxLane
        // support a precise handle on this exact request.
        $requestId = $responseHeaders['apigw-requestid'] ?? null;

        if ($status !== 200) {
            $message = (is_array($decoded) && isset($decoded['error']))
                ? (string) $decoded['error']
                : $responseBody;
            // Only the Lambda's own 429 sets this (`Retry-After: 1`, see
            // PR#1886) -- every other non-200 response has no such header.
            $retryAfter = isset($responseHeaders['retry-after']) ? (int) $responseHeaders['retry-after'] : null;
            // Guarded (rather than asserted always-present, like the 200
            // branch below) so a hypothetical non-200 response missing the
            // header -- e.g. a raw Gateway-level error that never reaches
            // the Lambda -- degrades to getRateLimit() === null instead of
            // a type error on a missing array key.
            $rateLimit = isset($responseHeaders['x-ratelimit-limit'])
                ? [
                    'limit' => (int) $responseHeaders['x-ratelimit-limit'],
                    'remaining' => (int) $responseHeaders['x-ratelimit-remaining'],
                    'reset' => (int) $responseHeaders['x-ratelimit-reset'],
                ]
                : null;
            throw $status === 429
                ? new TaxLaneRateLimitException($message, $status, $retryAfter, $rateLimit, $requestId)
                : new TaxLaneApiException($message, $status, $retryAfter, $rateLimit, $requestId);
        }

        // The three X-RateLimit-* headers are always present, on every
        // 200/400/404 response, per tax-lane#1884 -- no defaulting needed.
        return [
            'data' => is_array($decoded) ? $decoded : [],
            'rateLimit' => [
                'limit' => (int) $responseHeaders['x-ratelimit-limit'],
                'remaining' => (int) $responseHeaders['x-ratelimit-remaining'],
                'reset' => (int) $responseHeaders['x-ratelimit-reset'],
            ],
            'requestId' => $requestId,
        ];
    }
}

/**
 * One calculateMany() input's progress through the wave loop -- tracks its
 * own 429/transient retry-attempt counters independently of every other
 * item in the same batch, since one item's retry budget must never affect
 * another's (the whole reason this is a per-item object instead of the
 * single pair of counters post()'s own loop uses for its one request).
 */
final class BatchItem
{
    /** @param array<string, mixed> $input */
    public function __construct(
        public int $index,
        public array $input,
        public int $rateLimitAttempt = 0,
        public int $transientAttempt = 0,
    ) {
    }
}

/**
 * Opaque value object returned by TaxLane::fakeError() and consumed only by
 * TaxLane::resolveFake() -- construct it only via that factory, never
 * directly, and never inspect its properties from outside this file.
 */
final class FakeErrorResponse
{
    public function __construct(
        public int $status,
        public string $message,
        public ?int $retryAfter,
    ) {
    }
}
