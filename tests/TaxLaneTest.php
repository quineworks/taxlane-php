<?php

declare(strict_types=1);

namespace TaxLane\Tests;

use PHPUnit\Framework\TestCase;
use TaxLane\CurlStub;
use TaxLane\TaxLane;
use TaxLane\TaxLaneApiException;
use TaxLane\TaxLaneConnectionException;
use TaxLane\TaxLaneException;
use TaxLane\TaxLaneFakeNotConfiguredException;
use TaxLane\TaxLaneRateLimitException;

final class TaxLaneTest extends TestCase
{
    protected function tearDown(): void
    {
        CurlStub::reset();
        TaxLane::resetFake();
        TaxLane::setBaseUrl(null);
        putenv('TAXLANE_BASE_URL');
    }

    /**
     * One row per DEVELOPER_API_TOC endpoint (web/src/lib/content/
     * developersContent.tsx), matching the JS/Python SDKs' own endpoint
     * table -- deliberately 13, no more no less, since PHP's
     * associative-array-pass-through design (docs/product/
     * developer-api-php-sdk.md) needs no per-endpoint field-mapping
     * verification the way the Python SDK's kwarg-mapping table does.
     * `calculateCapitalAllowances` is exercised separately below: unlike
     * every other method here, it flattens its nested `capitalAllowances`
     * input before posting rather than passing `$input` straight through,
     * so it doesn't fit this table's pass-through-unmodified assertion.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function endpoints(): array
    {
        return [
            'calculatePaye' => ['calculatePaye', '/v1/paye', ['grossAnnualIncome' => 6_000_000]],
            'calculatePayrollBatch' => [
                'calculatePayrollBatch',
                '/v1/payroll/batch',
                ['employees' => [['grossAnnualIncome' => 6_000_000]]],
            ],
            'calculateVat' => ['calculateVat', '/v1/vat', ['amount' => 100_000, 'mode' => 'exclusive']],
            'calculatePresumptive' => ['calculatePresumptive', '/v1/presumptive', ['turnover' => 20_000_000]],
            'calculateDirectAssessment' => [
                'calculateDirectAssessment',
                '/v1/direct-assessment',
                ['turnover' => 10_000_000, 'allowableExpenses' => 3_000_000],
            ],
            'calculateCit' => [
                'calculateCit',
                '/v1/cit',
                ['turnover' => 30_000_000, 'fixedAssets' => 100_000_000, 'isProfessionalServices' => false],
            ],
            'calculateWht' => [
                'calculateWht',
                '/v1/wht',
                ['transactionType' => 'professionalFees', 'amount' => 1_000_000, 'mode' => 'gross'],
            ],
            'calculateEmployerCost' => [
                'calculateEmployerCost',
                '/v1/employer-cost',
                ['annualBasicSalary' => 6_000_000, 'annualHousingAllowance' => 1_000_000],
            ],
            'calculateCgt' => [
                'calculateCgt',
                '/v1/cgt',
                [
                    'taxpayerType' => 'individual',
                    'assetType' => 'property',
                    'disposalProceeds' => 50_000_000,
                    'costBase' => 30_000_000,
                ],
            ],
            'calculateStampDuty' => [
                'calculateStampDuty',
                '/v1/stamp-duty',
                ['instrumentType' => 'tenancy', 'amount' => 12_000_000],
            ],
            'calculateImportDuty' => [
                'calculateImportDuty',
                '/v1/import-duty',
                ['fob' => 5_000_000, 'freight' => 300_000, 'insurance' => 100_000, 'band' => '20'],
            ],
            'calculateNhfContribution' => [
                'calculateNhfContribution',
                '/v1/nhf-contribution',
                ['annualBasicSalary' => 3_000_000],
            ],
            'calculatePensionContribution' => [
                'calculatePensionContribution',
                '/v1/pension-contribution',
                ['annualBasicSalary' => 3_000_000, 'yearsToProject' => 10],
            ],
        ];
    }

    /** @dataProvider endpoints */
    public function testPostsJsonToApiBaseUrlPlusPathWithTheExactBodyPassed(
        string $method,
        string $path,
        array $input,
    ): void {
        CurlStub::respond(200, '{}');

        call_user_func([TaxLane::class, $method], $input);

        $request = CurlStub::request();
        $this->assertNotNull($request);
        $this->assertSame(TaxLane::API_BASE_URL . $path, $request['url']);
        $this->assertSame($input, json_decode($request['body'], true));
    }

    /** @dataProvider endpoints */
    public function testResolvesWithDataWrappingTheParsedJsonBodyOnA200Response(
        string $method,
        string $path,
        array $input,
    ): void {
        $body = ['taxableIncome' => 6_000_000, 'payeTax' => 870_000];
        CurlStub::respond(200, json_encode($body));

        $response = call_user_func([TaxLane::class, $method], $input);

        $this->assertSame($body, $response['data']);
        $this->assertSame(['limit' => 50, 'remaining' => 49, 'reset' => 1_757_750_400], $response['rateLimit']);
    }

    /** @dataProvider endpoints */
    public function testParsesTheRateLimitHeadersOffTheTwoHundredResponse(
        string $method,
        string $path,
        array $input,
    ): void {
        CurlStub::respond(200, '{}', [
            'X-RateLimit-Limit' => '50',
            'X-RateLimit-Remaining' => '12',
            'X-RateLimit-Reset' => '1757750461',
        ]);

        $response = call_user_func([TaxLane::class, $method], $input);

        $this->assertSame(['limit' => 50, 'remaining' => 12, 'reset' => 1_757_750_461], $response['rateLimit']);
    }

    public function testParsesTheRateLimitHeadersCaseInsensitively(): void
    {
        CurlStub::respond(200, '{}', [
            'x-ratelimit-limit' => '50',
            'X-Ratelimit-Remaining' => '7',
            'X-RATELIMIT-RESET' => '1757750500',
        ]);

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(['limit' => 50, 'remaining' => 7, 'reset' => 1_757_750_500], $response['rateLimit']);
    }

    public function testParsesTheRequestIdOffTheTwoHundredResponse(): void
    {
        CurlStub::respond(200, '{}', ['apigw-requestid' => 'IB1uHjZEoAMEJjw=']);

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame('IB1uHjZEoAMEJjw=', $response['requestId']);
    }

    public function testRequestIdIsNullOnAResponseThatDoesNotSendTheHeader(): void
    {
        CurlStub::respond(200, '{}');

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertNull($response['requestId']);
    }

    /** @dataProvider endpoints */
    public function testThrowsTaxLaneApiExceptionWithTheApiMessageAndStatusOnA400Response(
        string $method,
        string $path,
        array $input,
    ): void {
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']));

        try {
            call_user_func([TaxLane::class, $method], $input);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame('grossAnnualIncome is required and must be a number', $exception->getMessage());
            $this->assertSame(400, $exception->getCode());
            $this->assertNull($exception->getRetryAfter());
        }
    }

    public function testPopulatesRetryAfterFromTheHeaderOnA429Response(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '1']);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame(429, $exception->getCode());
            $this->assertSame(1, $exception->getRetryAfter());
        }
    }

    public function testPopulatesGetRateLimitOnA429ResponseAlongsideTheUnchangedRetryAfter(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), [
            'Retry-After' => '1',
            'X-RateLimit-Limit' => '50',
            'X-RateLimit-Remaining' => '0',
            'X-RateLimit-Reset' => '1757750400',
        ]);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneRateLimitException to be thrown.');
        } catch (TaxLaneRateLimitException $exception) {
            $this->assertSame(['limit' => 50, 'remaining' => 0, 'reset' => 1_757_750_400], $exception->getRateLimit());
            $this->assertSame(1, $exception->getRetryAfter());
        }
    }

    public function testPopulatesGetRequestIdOnA429ResponseViaTheInheritedAccessor(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), [
            'Retry-After' => '1',
            'apigw-requestid' => 'IB1vTjS8IAMEJaQ=',
        ]);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneRateLimitException to be thrown.');
        } catch (TaxLaneRateLimitException $exception) {
            $this->assertSame('IB1vTjS8IAMEJaQ=', $exception->getRequestId());
            $this->assertSame(1, $exception->getRetryAfter());
        }
    }

    public function testPopulatesGetRequestIdOnAPlainFourHundredResponse(): void
    {
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']), [
            'apigw-requestid' => 'IB1vTjS8IAMEJaQ=',
        ]);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame('IB1vTjS8IAMEJaQ=', $exception->getRequestId());
        }
    }

    public function testGetRequestIdIsNullWhenTheHeaderIsMissingFromAnErrorResponse(): void
    {
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']));

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertNull($exception->getRequestId());
        }
    }

    public function testTaxLaneConnectionExceptionHasNoGetRequestIdMethod(): void
    {
        $this->assertFalse(method_exists(TaxLaneConnectionException::class, 'getRequestId'));
    }

    public function testPopulatesGetRateLimitOnAPlainFourHundredResponseNotJustOnA429(): void
    {
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']), [
            'X-RateLimit-Limit' => '50',
            'X-RateLimit-Remaining' => '49',
            'X-RateLimit-Reset' => '1757750400',
        ]);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame(['limit' => 50, 'remaining' => 49, 'reset' => 1_757_750_400], $exception->getRateLimit());
        }
    }

    public function testGetRateLimitIsNullWhenTheHeadersAreMissingFromAnErrorResponse(): void
    {
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']), [
            'X-RateLimit-Limit' => null,
            'X-RateLimit-Remaining' => null,
            'X-RateLimit-Reset' => null,
        ]);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertNull($exception->getRateLimit());
        }
    }

    public function testAFailedCallsGetRateLimitMatchesASuccessfulCallsRateLimitKeyOnTheSameStubbedHeaders(): void
    {
        CurlStub::respond(200, '{}');
        $successResponse = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        CurlStub::reset();
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']));

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame($successResponse['rateLimit'], $exception->getRateLimit());
        }
    }

    public function testThrowsTaxLaneRateLimitExceptionSpecificallyOnA429Response(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '1']);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneRateLimitException to be thrown.');
        } catch (TaxLaneRateLimitException $exception) {
            $this->assertSame(429, $exception->getCode());
            $this->assertSame(1, $exception->getRetryAfter());
        }
    }

    public function testA400ResponseThrowsTheBaseApiExceptionNotTheRateLimitSubtype(): void
    {
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']));

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertNotInstanceOf(TaxLaneRateLimitException::class, $exception);
        }
    }

    public function testA429FollowedByA200RetriesOnceAndReturnsTheSecondAttemptsData(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '2']);
        CurlStub::respond(200, json_encode(['payeTax' => 123]));

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(['payeTax' => 123], $response['data']);
        $this->assertSame([2_000_000], CurlStub::usleepCalls());
    }

    public function testTwoConsecutive429sThrowAfterTheSecondAttemptWithoutARetryAfterThat(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), [
            'Retry-After' => '1',
            'X-RateLimit-Remaining' => '0',
        ]);
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), [
            'Retry-After' => '3',
            'X-RateLimit-Remaining' => '0',
        ]);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneRateLimitException to be thrown.');
        } catch (TaxLaneRateLimitException $exception) {
            $this->assertSame(3, $exception->getRetryAfter());
            $this->assertSame(['limit' => 50, 'remaining' => 0, 'reset' => 1_757_750_400], $exception->getRateLimit());
        }

        // Only one retry attempted -- a single usleep() call for the first
        // 429, not a second one for the (never made) third attempt.
        $this->assertSame([1_000_000], CurlStub::usleepCalls());
    }

    public function testA429WithARetryAfterOverFiveSecondsIsCappedAtFiveSeconds(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '30']);
        CurlStub::respond(200, '{}');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame([5_000_000], CurlStub::usleepCalls());
    }

    public function testA429FollowedByA500RetriesBothPerTheirOwnIndependentBudgets(): void
    {
        // The 429 retries once per the existing rate-limit budget; the 500
        // that follows then retries per this spec's separate transient
        // budget instead of being thrown immediately -- proving the two
        // retry dimensions compose rather than share a counter. The final
        // (third) queued response is what the call ultimately returns.
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '1']);
        CurlStub::respond(500, json_encode(['error' => 'Internal Server Error']));
        CurlStub::respond(200, json_encode(['payeTax' => 123]));

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(['payeTax' => 123], $response['data']);
        $this->assertCount(2, CurlStub::usleepCalls());
        $this->assertSame(1_000_000, CurlStub::usleepCalls()[0]);
        $this->assertGreaterThanOrEqual(0, CurlStub::usleepCalls()[1]);
        $this->assertLessThanOrEqual(250_000, CurlStub::usleepCalls()[1]);
    }

    /** @dataProvider firstResponseStatusesThatMustNotRetry */
    public function testANonRateLimitedFirstResponseNeverCallsUsleep(int $status, string $body): void
    {
        CurlStub::respond($status, $body);
        CurlStub::respond($status, $body);
        CurlStub::respond($status, $body);

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
        } catch (TaxLaneApiException $exception) {
            // Expected for the 400/500 cases -- the point of this test is
            // the usleep() assertion below, not the exception itself.
        }

        $this->assertSame([], CurlStub::usleepCalls());
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function firstResponseStatusesThatMustNotRetry(): array
    {
        return [
            '200' => [200, '{}'],
            '400' => [400, json_encode(['error' => 'grossAnnualIncome is required and must be a number'])],
        ];
    }

    public function testA400NeverRetriesEvenAcrossMultipleTransientAttemptBudget(): void
    {
        CurlStub::respond(400, json_encode(['error' => 'grossAnnualIncome is required and must be a number']));

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame(400, $exception->getCode());
        }

        $this->assertSame([], CurlStub::usleepCalls());
    }

    public function testACurlFailureThrowsTaxLaneConnectionExceptionSpecifically(): void
    {
        CurlStub::fail('Could not resolve host: api.taxlane.ng');

        $this->expectException(TaxLaneConnectionException::class);
        $this->expectExceptionMessage('Could not resolve host: api.taxlane.ng');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
    }

    public function testAConnectionFailureFollowedByASuccessRetriesOnceAndReturnsTheSecondAttemptsData(): void
    {
        CurlStub::fail('Could not resolve host: api.taxlane.ng');
        CurlStub::respond(200, json_encode(['payeTax' => 123]));

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(['payeTax' => 123], $response['data']);
        $this->assertCount(1, CurlStub::usleepCalls());
        $this->assertGreaterThanOrEqual(0, CurlStub::usleepCalls()[0]);
        $this->assertLessThanOrEqual(250_000, CurlStub::usleepCalls()[0]);
    }

    public function testThreeConsecutiveConnectionFailuresThrowAfterTheThirdAttemptWithoutARetryAfterThat(): void
    {
        CurlStub::fail('Could not resolve host: api.taxlane.ng');
        CurlStub::fail('Could not resolve host: api.taxlane.ng');
        CurlStub::fail('Could not resolve host: api.taxlane.ng');

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneConnectionException to be thrown.');
        } catch (TaxLaneConnectionException $exception) {
            // Two retries attempted (3 attempts total) -- no fourth call.
            $this->assertCount(2, CurlStub::usleepCalls());
        }
    }

    public function testA502FollowedByA200RetriesOnceAndReturnsTheSecondAttemptsData(): void
    {
        CurlStub::respond(502, json_encode(['error' => 'Bad Gateway']));
        CurlStub::respond(200, json_encode(['payeTax' => 123]));

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(['payeTax' => 123], $response['data']);
        $this->assertCount(1, CurlStub::usleepCalls());
        $this->assertGreaterThanOrEqual(0, CurlStub::usleepCalls()[0]);
        $this->assertLessThanOrEqual(250_000, CurlStub::usleepCalls()[0]);
    }

    public function testThreeConsecutiveFiveHundredsThrowTaxLaneApiExceptionAfterTheThirdAttempt(): void
    {
        CurlStub::respond(500, json_encode(['error' => 'Internal Server Error']));
        CurlStub::respond(500, json_encode(['error' => 'Internal Server Error']));
        CurlStub::respond(500, json_encode(['error' => 'Internal Server Error']));

        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertNotInstanceOf(TaxLaneRateLimitException::class, $exception);
            $this->assertSame(500, $exception->getCode());
        }

        $this->assertCount(2, CurlStub::usleepCalls());
    }

    public function testTransientBackoffDoublesBetweenTheFirstAndSecondRetry(): void
    {
        CurlStub::respond(500, json_encode(['error' => 'Internal Server Error']));
        CurlStub::respond(500, json_encode(['error' => 'Internal Server Error']));
        CurlStub::respond(200, json_encode(['payeTax' => 123]));

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $usleepCalls = CurlStub::usleepCalls();
        $this->assertCount(2, $usleepCalls);
        $this->assertGreaterThanOrEqual(0, $usleepCalls[0]);
        $this->assertLessThanOrEqual(250_000, $usleepCalls[0]);
        $this->assertGreaterThanOrEqual(0, $usleepCalls[1]);
        $this->assertLessThanOrEqual(500_000, $usleepCalls[1]);
    }

    public function testASuccessfulFirstAttemptNeverCallsUsleep(): void
    {
        CurlStub::respond(200, json_encode(['payeTax' => 123]));

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame([], CurlStub::usleepCalls());
    }

    public function testASingleCatchTaxLaneExceptionBlockCatchesBothTheRateLimitAndConnectionFailureCases(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '1']);
        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected a TaxLaneException to be thrown.');
        } catch (TaxLaneException $exception) {
            $this->assertInstanceOf(TaxLaneRateLimitException::class, $exception);
        }

        CurlStub::reset();

        CurlStub::fail('Could not resolve host: api.taxlane.ng');
        try {
            TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
            $this->fail('Expected a TaxLaneException to be thrown.');
        } catch (TaxLaneException $exception) {
            $this->assertInstanceOf(TaxLaneConnectionException::class, $exception);
        }
    }

    public function testSetsAConnectAndReadTimeoutOnEveryRequest(): void
    {
        CurlStub::respond(200, '{}');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $options = CurlStub::options();
        $this->assertNotNull($options);
        $this->assertSame(5, $options[\CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(30, $options[\CURLOPT_TIMEOUT]);
    }

    public function testSendsADefaultUserAgentOnEveryRequest(): void
    {
        CurlStub::respond(200, '{}');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $options = CurlStub::options();
        $this->assertNotNull($options);
        $this->assertSame(
            'quineworks-taxlane-php/' . TaxLane::VERSION . ' PHP/' . \PHP_VERSION,
            $options[\CURLOPT_USERAGENT],
        );
    }

    public function testBaseUrlOverridesTheProductionDefault(): void
    {
        CurlStub::respond(200, '{}');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000], 'http://localhost:3000');

        $this->assertSame('http://localhost:3000/v1/paye', CurlStub::request()['url']);
    }

    public function testARequestKeyNotInTheOptionalFieldsIsPassedStraightThroughUnmodified(): void
    {
        CurlStub::respond(200, '{}');

        $input = ['grossAnnualIncome' => 6_000_000, 'notARealField' => 'passed through'];
        TaxLane::calculatePaye($input);

        $this->assertSame($input, json_decode(CurlStub::request()['body'], true));
    }

    public function testANetworkFailureThrowsTheUnderlyingTransportErrorNotSwallowed(): void
    {
        // Still passes via the bare \RuntimeException catch type --
        // TaxLaneConnectionException extends it -- backward-compat check.
        CurlStub::fail('Could not resolve host: api.taxlane.ng');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not resolve host: api.taxlane.ng');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
    }

    public function testExportsExactlyTheFourteenMethodsMatchingTheJsSdkOneToOnePlusCalculateMany(): void
    {
        // calculateMany() is deliberately the one calculate*-prefixed
        // method with no JS SDK equivalent -- a PHP-only bounded-
        // concurrency batching helper, not a /v1/* endpoint wrapper (see
        // its own docblock) -- so it's listed separately rather than
        // folded into $expected's endpoint-mirroring list above it.
        $expected = [
            'calculatePaye',
            'calculatePayrollBatch',
            'calculateVat',
            'calculatePresumptive',
            'calculateDirectAssessment',
            'calculateCit',
            'calculateWht',
            'calculateEmployerCost',
            'calculateCgt',
            'calculateStampDuty',
            'calculateImportDuty',
            'calculateNhfContribution',
            'calculatePensionContribution',
            'calculateCapitalAllowances',
            'calculateMany',
        ];

        $methods = array_values(array_filter(
            get_class_methods(TaxLane::class),
            static fn(string $name): bool => str_starts_with($name, 'calculate'),
        ));

        $this->assertCount(15, $methods);
        $this->assertSame($expected, $methods);
    }

    public function testCalculateCapitalAllowancesFlattensTheNestedInputToTheNineWireFields(): void
    {
        CurlStub::respond(200, '{}');

        TaxLane::calculateCapitalAllowances([
            'assessableProfit' => 20_000_000,
            'broughtForwardLossRelief' => 3_000_000,
            'capitalAllowances' => [
                'rate10' => ['qualifyingExpenditure' => 10_000_000],
                'rate25' => ['qualifyingExpenditure' => 6_000_000],
            ],
        ]);

        $this->assertSame([
            'assessableProfit' => 20_000_000,
            'broughtForwardLossRelief' => 3_000_000,
            'broughtForwardUnclaimedCapitalAllowance' => 0,
            'rate10QualifyingExpenditure' => 10_000_000,
            'rate10BroughtForwardWrittenDownValue' => 0,
            'rate20QualifyingExpenditure' => 0,
            'rate20BroughtForwardWrittenDownValue' => 0,
            'rate25QualifyingExpenditure' => 6_000_000,
            'rate25BroughtForwardWrittenDownValue' => 0,
        ], json_decode(CurlStub::request()['body'], true));
    }

    public function testCalculateCapitalAllowancesPostsToTheCapitalAllowancesPath(): void
    {
        CurlStub::respond(200, '{"taxableProfit": 14500000}');

        $response = TaxLane::calculateCapitalAllowances(['assessableProfit' => 20_000_000]);

        $this->assertSame(TaxLane::API_BASE_URL . '/v1/capital-allowances', CurlStub::request()['url']);
        $this->assertSame(['taxableProfit' => 14_500_000], $response['data']);
    }

    public function testCalculateCapitalAllowancesThrowsTaxLaneApiExceptionOnA400Response(): void
    {
        CurlStub::respond(400, json_encode(['error' => 'assessableProfit is required and must be a number']));

        try {
            TaxLane::calculateCapitalAllowances([]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame('assessableProfit is required and must be a number', $exception->getMessage());
            $this->assertSame(400, $exception->getCode());
        }
    }

    public function testExactlyOneThousandEmployeesMakesASingleRequestRegressionBoundary(): void
    {
        $employees = array_fill(0, 1_000, ['grossAnnualIncome' => 6_000_000]);
        $results = array_map(static fn (int $i): array => ['taxableIncome' => $i], range(0, 999));
        CurlStub::respond(200, json_encode(['results' => $results]));

        $response = TaxLane::calculatePayrollBatch(['employees' => $employees]);

        $this->assertCount(1, CurlStub::requests());
        $this->assertSame(['employees' => $employees], json_decode(CurlStub::requests()[0]['body'], true));
        $this->assertSame($results, $response['data']['results']);
    }

    public function testFifteenHundredEmployeesMakesExactlyTwoRequestsAndStitchesResultsInOrder(): void
    {
        $employees = array_map(static fn (int $i): array => ['grossAnnualIncome' => $i], range(0, 1_499));
        $firstChunkResults = array_map(static fn (int $i): array => ['taxableIncome' => $i], range(0, 999));
        $secondChunkResults = array_map(static fn (int $i): array => ['taxableIncome' => $i], range(1_000, 1_499));

        CurlStub::respond(200, json_encode(['results' => $firstChunkResults]));
        CurlStub::respond(200, json_encode(['results' => $secondChunkResults]));

        $response = TaxLane::calculatePayrollBatch(['employees' => $employees]);

        $requests = CurlStub::requests();
        $this->assertCount(2, $requests);
        $this->assertSame(['employees' => array_slice($employees, 0, 1_000)], json_decode($requests[0]['body'], true));
        $this->assertSame(['employees' => array_slice($employees, 1_000, 500)], json_decode($requests[1]['body'], true));
        $this->assertSame(array_merge($firstChunkResults, $secondChunkResults), $response['data']['results']);
    }

    public function testTwentyFiveHundredEmployeesMakesExactlyThreeRequestsAndStitchesResultsInOrder(): void
    {
        $employees = array_map(static fn (int $i): array => ['grossAnnualIncome' => $i], range(0, 2_499));
        $expectedResults = array_map(static fn (int $i): array => ['taxableIncome' => $i], range(0, 2_499));

        CurlStub::respond(200, json_encode(['results' => array_slice($expectedResults, 0, 1_000)]));
        CurlStub::respond(200, json_encode(['results' => array_slice($expectedResults, 1_000, 1_000)]));
        CurlStub::respond(200, json_encode(['results' => array_slice($expectedResults, 2_000, 500)]));

        $response = TaxLane::calculatePayrollBatch(['employees' => $employees]);

        $this->assertCount(3, CurlStub::requests());
        $this->assertSame($expectedResults, $response['data']['results']);
    }

    public function testAChunkLocalValidationErrorIsRewrittenToTheCallersOriginalIndex(): void
    {
        $employees = array_map(static fn (int $i): array => ['grossAnnualIncome' => $i], range(0, 2_499));

        CurlStub::respond(200, json_encode(['results' => array_fill(0, 1_000, ['taxableIncome' => 0])]));
        CurlStub::respond(400, json_encode(['error' => 'employees[3].grossAnnualIncome is required and must be a number']));

        try {
            TaxLane::calculatePayrollBatch(['employees' => $employees]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame(
                'employees[1003].grossAnnualIncome is required and must be a number',
                $exception->getMessage()
            );
            $this->assertSame(400, $exception->getCode());
        }

        // The whole call is all-or-nothing -- the third chunk never gets a
        // chance once the second one 400s.
        $this->assertCount(2, CurlStub::requests());
    }

    public function testATaxLaneConnectionExceptionOnAnyChunkPropagatesUnmodified(): void
    {
        $employees = array_map(static fn (int $i): array => ['grossAnnualIncome' => $i], range(0, 1_499));

        CurlStub::respond(200, json_encode(['results' => array_fill(0, 1_000, ['taxableIncome' => 0])]));
        CurlStub::fail('Could not resolve host: api.taxlane.ng');

        $this->expectException(TaxLaneConnectionException::class);
        $this->expectExceptionMessage('TaxLane request failed: Could not resolve host: api.taxlane.ng');

        TaxLane::calculatePayrollBatch(['employees' => $employees]);
    }

    public function testAChunkedCallsRateLimitReflectsTheLastChunksReadingNotTheFirsts(): void
    {
        $employees = array_map(static fn (int $i): array => ['grossAnnualIncome' => $i], range(0, 1_499));

        CurlStub::respond(200, json_encode(['results' => array_fill(0, 1_000, ['taxableIncome' => 0])]), [
            'X-RateLimit-Limit' => '50',
            'X-RateLimit-Remaining' => '30',
            'X-RateLimit-Reset' => '1757750400',
        ]);
        CurlStub::respond(200, json_encode(['results' => array_fill(0, 500, ['taxableIncome' => 0])]), [
            'X-RateLimit-Limit' => '50',
            'X-RateLimit-Remaining' => '29',
            'X-RateLimit-Reset' => '1757750461',
        ]);

        $response = TaxLane::calculatePayrollBatch(['employees' => $employees]);

        $this->assertSame(['limit' => 50, 'remaining' => 29, 'reset' => 1_757_750_461], $response['rateLimit']);
    }

    public function testAChunkedCallsRequestIdReflectsTheLastChunksReadingNotTheFirsts(): void
    {
        $employees = array_map(static fn (int $i): array => ['grossAnnualIncome' => $i], range(0, 1_499));

        CurlStub::respond(200, json_encode(['results' => array_fill(0, 1_000, ['taxableIncome' => 0])]), [
            'apigw-requestid' => 'req-chunk-1',
        ]);
        CurlStub::respond(200, json_encode(['results' => array_fill(0, 500, ['taxableIncome' => 0])]), [
            'apigw-requestid' => 'req-chunk-2',
        ]);

        $response = TaxLane::calculatePayrollBatch(['employees' => $employees]);

        $this->assertSame('req-chunk-2', $response['requestId']);
    }

    public function testZeroOrOneEmployeesMakesASingleRequestUnchangedFromToday(): void
    {
        CurlStub::respond(200, json_encode(['results' => []]));
        TaxLane::calculatePayrollBatch(['employees' => []]);
        $this->assertCount(1, CurlStub::requests());

        CurlStub::reset();
        CurlStub::respond(200, json_encode(['results' => [['taxableIncome' => 1]]]));
        $response = TaxLane::calculatePayrollBatch(['employees' => [['grossAnnualIncome' => 6_000_000]]]);

        $this->assertCount(1, CurlStub::requests());
        $this->assertSame([['taxableIncome' => 1]], $response['data']['results']);
    }

    public function testA429OnTheFirstChunkRetriesSuccessfullyAndComposesWithTheSecondChunk(): void
    {
        $employees = array_map(static fn (int $i): array => ['grossAnnualIncome' => $i], range(0, 1_499));

        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '1']);
        CurlStub::respond(200, json_encode(['results' => array_fill(0, 1_000, ['taxableIncome' => 0])]));
        CurlStub::respond(200, json_encode(['results' => array_fill(0, 500, ['taxableIncome' => 1])]));

        $response = TaxLane::calculatePayrollBatch(['employees' => $employees]);

        // Chunk 1 took two attempts (429 then 200, the existing per-chunk
        // 429 retry budget); chunk 2 succeeded first try -- proving
        // chunking composes with the existing retry loop rather than
        // bypassing it.
        $this->assertSame([1_000_000], CurlStub::usleepCalls());
        $this->assertCount(1_500, $response['data']['results']);
    }

    public function testFakeReturnsTheConfiguredDataWithASynthesizedRateLimitAndMakesNoNetworkCall(): void
    {
        TaxLane::fake(['calculatePaye' => ['payeTax' => 1]]);

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(['payeTax' => 1], $response['data']);
        $this->assertSame(50, $response['rateLimit']['limit']);
        $this->assertSame(49, $response['rateLimit']['remaining']);
        $this->assertGreaterThanOrEqual(time(), $response['rateLimit']['reset']);
        // A faked response has no real HTTP response to parse a request ID
        // from -- defaults to null, same as an unconfigured rateLimit key
        // would synthesize rather than omit.
        $this->assertNull($response['requestId']);
        // Regression proof that no network call -- real or stubbed-curl --
        // happened at all.
        $this->assertNull(CurlStub::request());
    }

    public function testFakeUsesTheFullDataAndRateLimitShapeVerbatimButDefaultsRequestIdToNullWhenAbsent(): void
    {
        TaxLane::fake([
            'calculatePaye' => [
                'data' => ['payeTax' => 1],
                'rateLimit' => ['limit' => 10, 'remaining' => 0, 'reset' => 1_000],
            ],
        ]);

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(
            [
                'data' => ['payeTax' => 1],
                'rateLimit' => ['limit' => 10, 'remaining' => 0, 'reset' => 1_000],
                'requestId' => null,
            ],
            $response,
        );
    }

    public function testFakeUsesAnExplicitRequestIdVerbatimWhenTheFullShapeSuppliesOne(): void
    {
        TaxLane::fake([
            'calculatePaye' => [
                'data' => ['payeTax' => 1],
                'rateLimit' => ['limit' => 10, 'remaining' => 0, 'reset' => 1_000],
                'requestId' => 'test-123',
            ],
        ]);

        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(
            [
                'data' => ['payeTax' => 1],
                'rateLimit' => ['limit' => 10, 'remaining' => 0, 'reset' => 1_000],
                'requestId' => 'test-123',
            ],
            $response,
        );
    }

    public function testFakeErrorThrowsTheBaseApiExceptionForANonFourTwentyNineStatus(): void
    {
        TaxLane::fake(['calculateVat' => TaxLane::fakeError(400, 'amount is required')]);

        try {
            TaxLane::calculateVat(['amount' => 100_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertNotInstanceOf(TaxLaneRateLimitException::class, $exception);
            $this->assertSame(400, $exception->getCode());
            $this->assertSame('amount is required', $exception->getMessage());
        }
    }

    public function testFakeErrorThrowsTheRateLimitSubtypeForA429AndDoesNotRetry(): void
    {
        TaxLane::fake(['calculateWht' => TaxLane::fakeError(429, 'Too Many Requests', retryAfter: 2)]);

        try {
            TaxLane::calculateWht(['transactionType' => 'professionalFees', 'amount' => 1_000_000, 'mode' => 'gross']);
            $this->fail('Expected TaxLaneRateLimitException to be thrown.');
        } catch (TaxLaneRateLimitException $exception) {
            $this->assertSame(2, $exception->getRetryAfter());
        }

        // Fake mode bypasses post()'s retry loop entirely -- a single
        // throw, not two attempts.
        $this->assertSame([], CurlStub::usleepCalls());
    }

    public function testFakeThrowsFakeNotConfiguredForAMethodMissingFromTheResponsesMap(): void
    {
        TaxLane::fake(['calculatePaye' => ['payeTax' => 1]]);

        try {
            TaxLane::calculateVat(['amount' => 100_000]);
            $this->fail('Expected TaxLaneFakeNotConfiguredException to be thrown.');
        } catch (TaxLaneFakeNotConfiguredException $exception) {
            $this->assertStringContainsString('calculateVat', $exception->getMessage());
            // Still catchable as any other SDK-thrown failure.
            $this->assertInstanceOf(TaxLaneException::class, $exception);
        }
    }

    public function testFakeRecordsEveryCallInOrderWithItsExactInput(): void
    {
        TaxLane::fake(['calculatePaye' => ['payeTax' => 1]]);

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
        TaxLane::calculatePaye(['grossAnnualIncome' => 900_000]);

        $calls = TaxLane::recorded();
        $this->assertCount(2, $calls);
        $this->assertSame('calculatePaye', $calls[0]['method']);
        $this->assertSame(['grossAnnualIncome' => 6_000_000], $calls[0]['input']);
        $this->assertSame('calculatePaye', $calls[1]['method']);
        $this->assertSame(['grossAnnualIncome' => 900_000], $calls[1]['input']);
    }

    public function testResetFakeRestoresTheRealNetworkPathAndClearsRecorded(): void
    {
        TaxLane::fake(['calculatePaye' => ['payeTax' => 1]]);
        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        TaxLane::resetFake();
        $this->assertSame([], TaxLane::recorded());

        CurlStub::respond(200, json_encode(['payeTax' => 870_000]));
        $response = TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertNotNull(CurlStub::request());
        $this->assertSame(['payeTax' => 870_000], $response['data']);
    }

    public function testFakeWithAnEmptyArrayThrowsFakeNotConfiguredForAnyCall(): void
    {
        TaxLane::fake();

        $this->expectException(TaxLaneFakeNotConfiguredException::class);

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);
    }

    public function testCalculateManyReturnsEveryItemsSuccessShapeInOriginalOrder(): void
    {
        CurlStub::respond(200, json_encode(['net' => 100, 'vat' => 7, 'gross' => 107]));
        CurlStub::respond(200, json_encode(['net' => 200, 'vat' => 14, 'gross' => 214]));
        CurlStub::respond(200, json_encode(['net' => 300, 'vat' => 21, 'gross' => 321]));

        $results = TaxLane::calculateMany('calculateVat', [
            ['amount' => 100, 'mode' => 'exclusive'],
            ['amount' => 200, 'mode' => 'exclusive'],
            ['amount' => 300, 'mode' => 'exclusive'],
        ]);

        $this->assertCount(3, $results);
        $this->assertSame(['net' => 100, 'vat' => 7, 'gross' => 107], $results[0]['data']);
        $this->assertSame(['net' => 200, 'vat' => 14, 'gross' => 214], $results[1]['data']);
        $this->assertSame(['net' => 300, 'vat' => 21, 'gross' => 321], $results[2]['data']);
    }

    public function testCalculateManyKeepsEachItemsOwnRequestIdIndependentNotSwappedOrShared(): void
    {
        CurlStub::respond(200, json_encode(['net' => 100, 'vat' => 7, 'gross' => 107]), ['apigw-requestid' => 'req-a']);
        CurlStub::respond(400, json_encode(['error' => 'amount must be positive']), ['apigw-requestid' => 'req-b']);

        $results = TaxLane::calculateMany('calculateVat', [
            ['amount' => 100, 'mode' => 'exclusive'],
            ['amount' => -5, 'mode' => 'exclusive'],
        ]);

        $this->assertSame('req-a', $results[0]['requestId']);
        $this->assertInstanceOf(TaxLaneApiException::class, $results[1]);
        $this->assertSame('req-b', $results[1]->getRequestId());
    }

    public function testCalculateManyIsolatesOneItemsFailureWithoutAffectingItsNeighbors(): void
    {
        CurlStub::respond(200, json_encode(['net' => 100, 'vat' => 7, 'gross' => 107]));
        CurlStub::respond(400, json_encode(['error' => 'amount must be positive']));
        CurlStub::respond(200, json_encode(['net' => 300, 'vat' => 21, 'gross' => 321]));

        $results = TaxLane::calculateMany('calculateVat', [
            ['amount' => 100, 'mode' => 'exclusive'],
            ['amount' => -5, 'mode' => 'exclusive'],
            ['amount' => 300, 'mode' => 'exclusive'],
        ]);

        $this->assertCount(3, $results);
        $this->assertSame(['net' => 100, 'vat' => 7, 'gross' => 107], $results[0]['data']);
        $this->assertInstanceOf(TaxLaneApiException::class, $results[1]);
        $this->assertSame(400, $results[1]->getCode());
        $this->assertSame(['net' => 300, 'vat' => 21, 'gross' => 321], $results[2]['data']);
    }

    public function testCalculateManyRetriesA429OncePerItemComposingWithWaveBasedBatching(): void
    {
        CurlStub::respond(429, json_encode(['error' => 'Too Many Requests']), ['Retry-After' => '1']);
        CurlStub::respond(200, json_encode(['net' => 100, 'vat' => 7, 'gross' => 107]));

        $results = TaxLane::calculateMany('calculateVat', [['amount' => 100, 'mode' => 'exclusive']]);

        $this->assertSame(['net' => 100, 'vat' => 7, 'gross' => 107], $results[0]['data']);
        $this->assertSame([1_000_000], CurlStub::usleepCalls());
    }

    public function testCalculateManyNeverDispatchesMoreThanBatchConcurrencyHandlesAtOnce(): void
    {
        CurlStub::respond(200, json_encode(['net' => 1, 'vat' => 1, 'gross' => 1]));

        $inputs = array_map(static fn (int $i): array => ['amount' => $i, 'mode' => 'exclusive'], range(1, 7));
        $results = TaxLane::calculateMany('calculateVat', $inputs);

        $this->assertCount(7, $results);
        $this->assertSame(5, CurlStub::maxConcurrentHandles());
    }

    public function testCalculateManyWithCalculatePayrollBatchThrowsInvalidArgumentWithNoNetworkCall(): void
    {
        try {
            TaxLane::calculateMany('calculatePayrollBatch', [['employees' => []]]);
            $this->fail('Expected \InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            // expected
        }

        $this->assertNull(CurlStub::request());
    }

    public function testCalculateManyWithAnUnknownMethodThrowsInvalidArgumentWithNoNetworkCall(): void
    {
        try {
            TaxLane::calculateMany('notAMethod', [['foo' => 'bar']]);
            $this->fail('Expected \InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            // expected
        }

        $this->assertNull(CurlStub::request());
    }

    public function testCalculateManyWithEmptyInputsReturnsEmptyArrayWithNoNetworkCall(): void
    {
        $results = TaxLane::calculateMany('calculateVat', []);

        $this->assertSame([], $results);
        $this->assertNull(CurlStub::request());
        $this->assertSame(0, CurlStub::maxConcurrentHandles());
    }

    public function testCalculateManyInFakeModeResolvesEachItemInOrderWithNoNetworkCalls(): void
    {
        TaxLane::fake(['calculateVat' => ['net' => 100_000, 'vat' => 7_500, 'gross' => 107_500]]);

        $results = TaxLane::calculateMany('calculateVat', [
            ['amount' => 100_000, 'mode' => 'exclusive'],
            ['amount' => 200_000, 'mode' => 'exclusive'],
        ]);

        $this->assertSame(['net' => 100_000, 'vat' => 7_500, 'gross' => 107_500], $results[0]['data']);
        $this->assertSame(['net' => 100_000, 'vat' => 7_500, 'gross' => 107_500], $results[1]['data']);

        $calls = TaxLane::recorded();
        $this->assertCount(2, $calls);
        $this->assertSame('calculateVat', $calls[0]['method']);
        $this->assertSame(['amount' => 100_000, 'mode' => 'exclusive'], $calls[0]['input']);
        $this->assertSame('calculateVat', $calls[1]['method']);
        $this->assertSame(['amount' => 200_000, 'mode' => 'exclusive'], $calls[1]['input']);

        $this->assertNull(CurlStub::request());
    }

    public function testCalculateManyInFakeModeIsolatesAFakeErrorPerItem(): void
    {
        TaxLane::fake(['calculateVat' => TaxLane::fakeError(400, 'amount is required')]);

        $results = TaxLane::calculateMany('calculateVat', [
            ['amount' => 100_000, 'mode' => 'exclusive'],
            ['amount' => -1, 'mode' => 'exclusive'],
        ]);

        $this->assertInstanceOf(TaxLaneApiException::class, $results[0]);
        $this->assertSame(400, $results[0]->getCode());
        $this->assertInstanceOf(TaxLaneApiException::class, $results[1]);
        $this->assertSame(400, $results[1]->getCode());
    }

    public function testCalculateManyWithEveryItemExhaustingTheTransientRetryBudgetThrowsTheSameTerminalShapePostDoes(): void
    {
        // A single queued 500 repeats for every handle (CurlStub's
        // documented "last entry repeats" convention), so every item in
        // this two-item batch independently exhausts MAX_TRANSIENT_RETRIES
        // across 3 waves -- the identical stub sequence
        // testThreeConsecutiveFiveHundredsThrowTaxLaneApiExceptionAfterTheThirdAttempt
        // already proves terminates post() the same way for one request.
        CurlStub::respond(500, json_encode(['error' => 'Internal Server Error']));

        $results = TaxLane::calculateMany('calculateVat', [
            ['amount' => 100, 'mode' => 'exclusive'],
            ['amount' => 200, 'mode' => 'exclusive'],
        ]);

        foreach ($results as $result) {
            $this->assertInstanceOf(TaxLaneApiException::class, $result);
            $this->assertSame(500, $result->getCode());
        }
    }

    public function testWithNoSetBaseUrlNoEnvVarNoExplicitArgumentTheDefaultIsUnchanged(): void
    {
        CurlStub::respond(200, '{}');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertStringStartsWith(TaxLane::API_BASE_URL, CurlStub::request()['url']);
    }

    public function testAnExplicitBaseUrlArgumentWinsOverSetBaseUrlEvenWhenBothAreSet(): void
    {
        CurlStub::respond(200, '{}');
        TaxLane::setBaseUrl('http://configured.example');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000], 'http://explicit.example');

        $this->assertSame('http://explicit.example/v1/paye', CurlStub::request()['url']);
    }

    public function testSetBaseUrlIsUsedWhenNoExplicitArgumentIsPassed(): void
    {
        CurlStub::respond(200, '{}');
        TaxLane::setBaseUrl('http://staging.example');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame('http://staging.example/v1/paye', CurlStub::request()['url']);
    }

    public function testSetBaseUrlWinsOverTheEnvVarWhenNoExplicitArgumentIsPassed(): void
    {
        CurlStub::respond(200, '{}');
        putenv('TAXLANE_BASE_URL=http://env.example');
        TaxLane::setBaseUrl('http://staging.example');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame('http://staging.example/v1/paye', CurlStub::request()['url']);
    }

    public function testTheEnvVarIsUsedWhenNoSetBaseUrlAndNoExplicitArgumentArePresent(): void
    {
        CurlStub::respond(200, '{}');
        putenv('TAXLANE_BASE_URL=http://ci.internal');

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame('http://ci.internal/v1/paye', CurlStub::request()['url']);
    }

    public function testSetBaseUrlNullClearsTheOverrideBackToTheProductionDefault(): void
    {
        CurlStub::respond(200, '{}');
        TaxLane::setBaseUrl('http://staging.example');
        TaxLane::setBaseUrl(null);

        TaxLane::calculatePaye(['grossAnnualIncome' => 6_000_000]);

        $this->assertSame(TaxLane::API_BASE_URL . '/v1/paye', CurlStub::request()['url']);
    }

    public function testCalculateManysBatchedPathInheritsASetBaseUrlOverrideWithNoMethodSpecificChanges(): void
    {
        CurlStub::respond(200, json_encode(['net' => 100, 'vat' => 7, 'gross' => 107]));
        TaxLane::setBaseUrl('http://staging.example');

        TaxLane::calculateMany('calculateVat', [['amount' => 100, 'mode' => 'exclusive']]);

        $this->assertSame('http://staging.example/v1/vat', CurlStub::request()['url']);
    }

    public function testCalculatePayrollBatchsChunkedPathInheritsASetBaseUrlOverrideWithNoMethodSpecificChanges(): void
    {
        CurlStub::respond(200, json_encode(['results' => array_fill(0, 1_000, ['taxableIncome' => 1])]));
        CurlStub::respond(200, json_encode(['results' => [['taxableIncome' => 1]]]));
        TaxLane::setBaseUrl('http://staging.example');

        $employees = array_fill(0, 1_001, ['grossAnnualIncome' => 6_000_000]);
        TaxLane::calculatePayrollBatch(['employees' => $employees]);

        foreach (CurlStub::requests() as $request) {
            $this->assertStringStartsWith('http://staging.example', $request['url']);
        }
    }

    public function testFakeModeIsEntirelyUnaffectedByASetBaseUrlOrEnvVarOverride(): void
    {
        putenv('TAXLANE_BASE_URL=http://env.example');
        TaxLane::setBaseUrl('http://staging.example');
        TaxLane::fake(['calculateVat' => ['net' => 100, 'vat' => 7, 'gross' => 107]]);

        $response = TaxLane::calculateVat(['amount' => 100, 'mode' => 'exclusive']);

        $this->assertSame(['net' => 100, 'vat' => 7, 'gross' => 107], $response['data']);
        $this->assertNull(CurlStub::request());
    }

    /**
     * A deterministic, strictly-increasing-above-the-cliff fake tax
     * function for solveGrossFromNetPaye() tests below -- not a port of
     * the real PAYE bands (that's calculatePaye()'s own forward
     * correctness, already covered above and by this SDK's live
     * evidence), just a stand-in realistic enough to exercise this
     * method's own bisection logic: zero tax at or below the minimum-wage
     * cliff (net == gross there, same as the real API), a flat 10% rate
     * on taxable income above it, and an `annualRentPaid`-driven relief
     * (capped) so the reliefs-honored test case below has something real
     * to assert on. `grossAnnualIncome` and `secondaryAnnualIncome`
     * combine into one taxable income, matching calculatePaye()'s own
     * `income = grossAnnualIncome + secondaryAnnualIncome` treatment.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function fakeNetToGrossTax(array $body): array
    {
        $income = max(0.0, (float) ($body['grossAnnualIncome'] ?? 0))
            + max(0.0, (float) ($body['secondaryAnnualIncome'] ?? 0));

        if ($income <= 840_000.0) {
            return ['annualTax' => 0];
        }

        $rentRelief = min(max(0.0, (float) ($body['annualRentPaid'] ?? 0)) * 0.2, 500_000.0);
        $taxable = max(0.0, $income - $rentRelief);

        return ['annualTax' => $taxable * 0.1, 'taxableIncome' => $taxable];
    }

    public function testSolveGrossFromNetPayeBelowTheMinimumWageCliffSolvesGrossEqualToTheTargetExactly(): void
    {
        CurlStub::respondComputed(self::fakeNetToGrossTax(...));

        $response = TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 500_000]);

        $this->assertEqualsWithDelta(500_000, $response['data']['grossAnnualIncome'], 1.0);
        $this->assertSame(['annualTax' => 0], $response['data']['result']);
    }

    public function testSolveGrossFromNetPayeAboveTheCliffSolvesAGrossThatNetsWithinToleranceOfTheTarget(): void
    {
        CurlStub::respondComputed(self::fakeNetToGrossTax(...));

        $response = TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 5_000_000]);

        $gross = $response['data']['grossAnnualIncome'];
        $net = $gross - $response['data']['result']['annualTax'];
        $this->assertEqualsWithDelta(5_000_000, $net, 1.0);
        // `result` is exactly what a direct calculatePaye() call on the
        // solved gross would itself return -- not re-derived from an
        // earlier bisection step's reading.
        $this->assertSame(self::fakeNetToGrossTax(['grossAnnualIncome' => $gross]), $response['data']['result']);
    }

    public function testSolveGrossFromNetPayeHonorsReliefsAtEveryTrialLoweringTheSolvedGross(): void
    {
        CurlStub::respondComputed(self::fakeNetToGrossTax(...));
        $withoutRelief = TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 5_000_000]);

        CurlStub::reset();
        CurlStub::respondComputed(self::fakeNetToGrossTax(...));
        $withRelief = TaxLane::solveGrossFromNetPaye([
            'targetAnnualNet' => 5_000_000,
            'annualRentPaid' => 1_000_000,
        ]);

        // More relief lowers tax at any given gross, so less gross is
        // needed to net the same target -- every trial request carries
        // the relief field unchanged (asserted via the computed fake
        // tax's own consistency), not just the final one.
        $this->assertLessThan(
            $withoutRelief['data']['grossAnnualIncome'],
            $withRelief['data']['grossAnnualIncome']
        );
        foreach (CurlStub::requests() as $request) {
            $this->assertSame(1_000_000, json_decode($request['body'], true)['annualRentPaid']);
        }
    }

    public function testSolveGrossFromNetPayeHoldsSecondaryAnnualIncomeFixedAndAddsItToTheSolvedPrimaryGross(): void
    {
        CurlStub::respondComputed(self::fakeNetToGrossTax(...));
        $withoutSecondary = TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 5_000_000]);

        CurlStub::reset();
        CurlStub::respondComputed(self::fakeNetToGrossTax(...));
        $withSecondary = TaxLane::solveGrossFromNetPaye([
            'targetAnnualNet' => 5_000_000,
            'secondaryAnnualIncome' => 2_000_000,
        ]);

        // Tax is computed on the combined income, but the target net is
        // just the solved primary gross minus that tax -- so adding a
        // fixed secondary income requires *more* primary gross to net
        // the same target, not less.
        $this->assertGreaterThan(
            $withoutSecondary['data']['grossAnnualIncome'],
            $withSecondary['data']['grossAnnualIncome']
        );
        foreach (CurlStub::requests() as $request) {
            $this->assertSame(2_000_000, json_decode($request['body'], true)['secondaryAnnualIncome']);
        }
    }

    public function testSolveGrossFromNetPayeWithATargetOfZeroSolvesGrossZeroWithAtMostOneNetworkCall(): void
    {
        CurlStub::respondComputed(self::fakeNetToGrossTax(...));

        $response = TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 0]);

        $this->assertSame(0.0, $response['data']['grossAnnualIncome']);
        $this->assertLessThanOrEqual(1, count(CurlStub::requests()));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidTargetAnnualNets(): array
    {
        return [
            'missing' => [null],
            'negative' => [-1],
            'non-numeric string' => ['5000000'],
            'bool' => [true],
            'array' => [[5_000_000]],
        ];
    }

    /** @dataProvider invalidTargetAnnualNets */
    public function testSolveGrossFromNetPayeWithAnInvalidTargetAnnualNetThrowsInvalidArgumentWithNoNetworkCall(
        mixed $invalidTarget
    ): void {
        $input = $invalidTarget === null ? [] : ['targetAnnualNet' => $invalidTarget];

        try {
            TaxLane::solveGrossFromNetPaye($input);
            $this->fail('Expected \InvalidArgumentException to be thrown.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('targetAnnualNet', $exception->getMessage());
        }

        $this->assertSame([], CurlStub::requests());
    }

    public function testSolveGrossFromNetPayeAnApiExceptionMidBisectionPropagatesUnmodified(): void
    {
        // The first call (netIncomeAt the minimum-wage cliff) succeeds and
        // is low enough to route into the above-the-cliff branch; the
        // second call (the first real trial in that branch) throws.
        CurlStub::respond(200, json_encode(['annualTax' => 0]));
        CurlStub::respond(400, json_encode(['error' => 'boom']));

        try {
            TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 5_000_000]);
            $this->fail('Expected TaxLaneApiException to be thrown.');
        } catch (TaxLaneApiException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertCount(2, CurlStub::requests());
    }

    public function testSolveGrossFromNetPayeInFakeModeTreatsTheCannedAnnualTaxAsAConstantAndStillConverges(): void
    {
        TaxLane::fake(['calculatePaye' => ['annualTax' => 500_000]]);

        $response = TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 5_000_000]);

        // netIncomeAt(gross) = gross - 500_000 is still strictly
        // increasing, so the bisection still converges deterministically
        // -- just not to a value reflecting real progressive-band tax
        // behavior (see this method's own docblock).
        $this->assertEqualsWithDelta(5_500_000, $response['data']['grossAnnualIncome'], 1.0);
        $this->assertSame([], CurlStub::requests());
        $this->assertNotEmpty(TaxLane::recorded());
        foreach (TaxLane::recorded() as $call) {
            $this->assertSame('calculatePaye', $call['method']);
        }
    }

    public function testSolveGrossFromNetPayeReturnedEnvelopeReflectsTheFinalCallsRateLimitAndRequestId(): void
    {
        CurlStub::respond(200, json_encode(['annualTax' => 0]), ['apigw-requestid' => 'final-request-id']);

        $response = TaxLane::solveGrossFromNetPaye(['targetAnnualNet' => 500_000]);

        $this->assertSame('final-request-id', $response['requestId']);
        $this->assertSame(['limit' => 50, 'remaining' => 49, 'reset' => 1757750400], $response['rateLimit']);
    }
}
