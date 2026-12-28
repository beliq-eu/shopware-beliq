<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests;

use Beliq\Shopware\Exception\BeliqApiException;
use Beliq\Shopware\Exception\BeliqTransportException;
use Beliq\Shopware\Retry\RetrySchedule;
use Beliq\Shopware\Retry\RetryState;
use PHPUnit\Framework\TestCase;

/**
 * Which failures of an automatic invoice are tried again later, and when. The
 * classes follow the beliq SDKs: an outage a wait can outlast is retried through
 * the whole window, a failure that may repeat work on beliq's side at most three
 * times inside the first 15 minutes, and anything that sends the same wrong body
 * again never.
 */
final class RetryScheduleTest extends TestCase
{
    private const T0 = 1_800_000_000;

    /** @return iterable<string, array{\Throwable, bool, string}> */
    public static function classes(): iterable
    {
        yield 'database outage' => [self::api(503, 'DATABASE_UNAVAILABLE'), true, RetrySchedule::WINDOW];
        yield '502 from the edge, no beliq code' => [self::api(502, 'HTTP_502'), true, RetrySchedule::WINDOW];
        yield '503 from the edge, no beliq code' => [self::api(503, 'HTTP_503'), false, RetrySchedule::WINDOW];
        yield 'engine unavailable' => [self::api(503, 'ENGINE_UNAVAILABLE'), true, RetrySchedule::COUNT];
        yield 'engine unavailable as a 502' => [self::api(502, 'ENGINE_UNAVAILABLE'), true, RetrySchedule::COUNT];
        yield 'throttled' => [self::api(429, 'RATE_LIMITED'), true, RetrySchedule::COUNT];
        yield 'quota gone' => [self::api(429, 'QUOTA_EXCEEDED'), true, RetrySchedule::NONE];
        yield 'extra-document ceiling reached' => [self::api(429, 'DOCUMENT_CEILING_REACHED'), true, RetrySchedule::NONE];
        yield 'the order data is wrong' => [self::api(422, 'INVALID_INVOICE'), true, RetrySchedule::NONE];
        yield 'no key' => [self::api(401, 'AUTHENTICATION_REQUIRED'), true, RetrySchedule::NONE];
        yield 'key revoked' => [self::api(403, 'INVALID_API_KEY'), true, RetrySchedule::NONE];
        yield 'engine timeout' => [self::api(504, 'ENGINE_UNAVAILABLE'), true, RetrySchedule::NONE];
        yield 'connection refused' => [new BeliqTransportException(BeliqTransportException::CONNECT_FAILED, 'x'), false, RetrySchedule::WINDOW];
        yield 'connect timeout' => [new BeliqTransportException(BeliqTransportException::CONNECT_TIMEOUT, 'x'), false, RetrySchedule::WINDOW];
        // The named departure: the order request's own 30 s can be shorter than
        // beliq's own deadlines, so it starts the later attempts, as a request
        // that may have run.
        yield "the order request's own timeout" => [new BeliqTransportException(BeliqTransportException::TIMEOUT, 'x'), true, RetrySchedule::COUNT];
        yield "a later attempt's own timeout" => [new BeliqTransportException(BeliqTransportException::TIMEOUT, 'x'), false, RetrySchedule::NONE];
        yield 'connection lost after the send' => [new BeliqTransportException(BeliqTransportException::CONNECTION_LOST, 'x'), true, RetrySchedule::COUNT];
        yield 'TLS failure' => [new BeliqTransportException(BeliqTransportException::TLS, 'x'), true, RetrySchedule::NONE];
        yield 'a wrong base URL' => [new BeliqTransportException(BeliqTransportException::CONFIGURATION, 'x'), true, RetrySchedule::NONE];
        yield 'a mapping error' => [new \RuntimeException('Order has no billing address.'), true, RetrySchedule::NONE];
    }

    /** @dataProvider classes */
    #[\PHPUnit\Framework\Attributes\DataProvider('classes')]
    public function testClassifiesEachFailure(\Throwable $failure, bool $firstAttempt, string $expected): void
    {
        self::assertSame($expected, RetrySchedule::classify($failure, $firstAttempt));
    }

    public function testAnOutageIsTriedAtTheSixSlotsThenGivenUp(): void
    {
        $state = RetrySchedule::start(self::T0);
        self::assertSame(self::T0 + 120, $state->nextAttemptAt);

        $times = [];
        $now = self::T0;
        while (true) {
            $state = RetrySchedule::afterFailure($state, self::api(503, 'DATABASE_UNAVAILABLE'), $now);
            if ($state === null) {
                break;
            }
            $times[] = $state->nextAttemptAt - self::T0;
            $now = $state->nextAttemptAt;
            $state = RetrySchedule::claim($state, $now);
        }

        self::assertSame([120, 300, 600, 840, 1800, 3600], $times);
    }

    public function testRetryAfterLongerThanTheSlotPushesTheAttempt(): void
    {
        $failure = self::api(503, 'DATABASE_UNAVAILABLE', retryAfter: 400);

        $state = RetrySchedule::afterFailure(RetrySchedule::start(self::T0), $failure, self::T0 + 1);

        self::assertNotNull($state);
        self::assertSame(self::T0 + 401, $state->nextAttemptAt);
    }

    public function testRetryAfterShorterThanTheSlotKeepsTheSlot(): void
    {
        $failure = self::api(503, 'DATABASE_UNAVAILABLE', retryAfter: 30);

        $state = RetrySchedule::afterFailure(RetrySchedule::start(self::T0), $failure, self::T0 + 1);

        self::assertNotNull($state);
        self::assertSame(self::T0 + 120, $state->nextAttemptAt);
    }

    public function testSlotsThatPassedDuringALongRetryAfterAreSkipped(): void
    {
        $state = RetrySchedule::afterFailure(
            RetrySchedule::start(self::T0),
            self::api(503, 'DATABASE_UNAVAILABLE', retryAfter: 2400),
            self::T0,
        );
        self::assertNotNull($state);
        self::assertSame(self::T0 + 2400, $state->nextAttemptAt);

        $now = $state->nextAttemptAt;
        $state = RetrySchedule::afterFailure(RetrySchedule::claim($state, $now), self::api(503, 'DATABASE_UNAVAILABLE'), $now);

        // Not 300, 600 and 840 one after another: the next slot still ahead.
        self::assertNotNull($state);
        self::assertSame(self::T0 + 3600, $state->nextAttemptAt);
    }

    public function testARetryAfterPastTheWindowEndsTheRetries(): void
    {
        self::assertNull(RetrySchedule::afterFailure(
            RetrySchedule::start(self::T0),
            self::api(503, 'DATABASE_UNAVAILABLE', retryAfter: 86_400),
            self::T0,
        ));
    }

    public function testACountClassRetryExpiresAfterItsFifteenMinutes(): void
    {
        $state = RetrySchedule::afterFailure(RetrySchedule::start(self::T0), self::api(503, 'ENGINE_UNAVAILABLE'), self::T0);
        self::assertNotNull($state);
        self::assertSame(self::T0 + RetrySchedule::COUNT_CLASS_WINDOW_SECONDS, $state->notAfter);

        self::assertFalse(RetrySchedule::expired($state, self::T0 + 120));
        self::assertTrue(RetrySchedule::expired($state, self::T0 + 901));

        $outage = RetrySchedule::afterFailure(RetrySchedule::start(self::T0), self::api(503, 'DATABASE_UNAVAILABLE'), self::T0);
        self::assertNotNull($outage);
        self::assertFalse(RetrySchedule::expired($outage, self::T0 + 3000));
    }

    public function testCountClassStopsAfterThreeRetries(): void
    {
        $state = RetrySchedule::start(self::T0);
        $now = self::T0;
        $retries = 0;
        while (($state = RetrySchedule::afterFailure($state, self::api(503, 'ENGINE_UNAVAILABLE'), $now)) !== null) {
            $retries++;
            $now = $state->nextAttemptAt;
            $state = RetrySchedule::claim($state, $now);
        }

        self::assertSame(3, $retries);
    }

    public function testCountClassNeverSchedulesPastTheFirstFifteenMinutes(): void
    {
        // A window-class failure first, then the late slots: a count-class failure
        // at minute 14 would be retried at minute 30, outside the uncharged window.
        $state = new RetryState(self::T0, laterAttempts: 4, countRetries: 0, nextAttemptAt: self::T0 + 1800);

        self::assertNull(RetrySchedule::afterFailure($state, self::api(429, 'RATE_LIMITED'), self::T0 + 845));
    }

    public function testAQuotaRefusalEndsTheRetriesEvenWhenItsWaitIsShort(): void
    {
        // beliq's Retry-After on both runs to the end of the billing window, so a
        // short one means the window turns within minutes. A throttle with the
        // same wait is retried after it; a quota refusal is not retried at all.
        $throttled = RetrySchedule::afterFailure(RetrySchedule::start(self::T0), self::api(429, 'RATE_LIMITED', retryAfter: 300), self::T0);
        self::assertNotNull($throttled);
        self::assertSame(self::T0 + 300, $throttled->nextAttemptAt);

        foreach (['QUOTA_EXCEEDED', 'DOCUMENT_CEILING_REACHED'] as $code) {
            self::assertNull(
                RetrySchedule::afterFailure(RetrySchedule::start(self::T0), self::api(429, $code, retryAfter: 300), self::T0),
                $code,
            );
        }
    }

    public function testAClaimLeasesTheAttemptPastItsOwnTimeout(): void
    {
        // An attempt run late, at minute 9, would otherwise leave the next slot
        // (minute 10) due while it is still running, and a second runner would
        // start a parallel call for the same order.
        $state = new RetryState(self::T0, laterAttempts: 2, countRetries: 0, nextAttemptAt: self::T0 + 300);

        $claimed = RetrySchedule::claim($state, self::T0 + 540);

        self::assertSame(3, $claimed->laterAttempts);
        self::assertGreaterThanOrEqual(self::T0 + 540 + RetrySchedule::ATTEMPT_LEASE_SECONDS, $claimed->nextAttemptAt);
        self::assertGreaterThan(RetrySchedule::LATER_ATTEMPT_TIMEOUT_SECONDS, RetrySchedule::ATTEMPT_LEASE_SECONDS);
    }

    public function testDescribesTheFailureForTheOrder(): void
    {
        self::assertSame(
            'DATABASE_UNAVAILABLE (HTTP 503): The database is unavailable',
            RetrySchedule::describe(new BeliqApiException('The database is unavailable.', 'DATABASE_UNAVAILABLE', 503)),
        );
        self::assertSame('connection: connect_timeout', RetrySchedule::describe(new BeliqTransportException(BeliqTransportException::CONNECT_TIMEOUT, 'x')));
        self::assertSame('Order has no billing address.', RetrySchedule::describe(new \RuntimeException('Order has no billing address.')));
    }

    public function testARefusalSaysWhatTheApiSaid(): void
    {
        $refusal = new BeliqApiException(
            'roundingAmount (BT-114) has no slot in the Factur-X basicwl profile, and without it the amount due cannot satisfy BR-CO-16; use the EN16931 or EXTENDED profile, or leave the rounding out',
            'VALIDATION_ERROR',
            400,
        );

        self::assertSame(
            'VALIDATION_ERROR (HTTP 400): roundingAmount (BT-114) has no slot in the Factur-X basicwl profile, and without it the amount due cannot satisfy BR-CO-16; use the EN16931 or EXTENDED profile, or leave the rounding out',
            RetrySchedule::describe($refusal),
        );
    }

    public function testARejectedInvoiceNamesEachRuleItFailedOnce(): void
    {
        $details = ['validationResult' => [
            'valid' => false,
            'errors' => [
                ['ruleId' => 'BR-CO-25', 'severity' => 'fatal', 'message' => 'a'],
                ['ruleId' => 'BR-FXEXT-S-09b', 'severity' => 'fatal', 'message' => 'b'],
                ['ruleId' => 'BR-CO-25', 'severity' => 'fatal', 'message' => 'c'],
            ],
            'warnings' => [['ruleId' => 'BR-W-1', 'severity' => 'warning', 'message' => 'd']],
        ]];

        self::assertSame(
            'INVALID_INVOICE (HTTP 422): Generated invoice failed validation (BR-CO-25, BR-FXEXT-S-09b)',
            RetrySchedule::describe(new BeliqApiException('Generated invoice failed validation', 'INVALID_INVOICE', 422, $details)),
        );
    }

    public function testTheDescriptionIsCutAt255Characters(): void
    {
        $description = RetrySchedule::describe(new BeliqApiException(str_repeat('ü', 300), 'VALIDATION_ERROR', 400));

        self::assertSame(255, mb_strlen($description));
        self::assertStringStartsWith('VALIDATION_ERROR (HTTP 400): üü', $description);
    }

    private static function api(int $status, string $code, ?int $retryAfter = null): BeliqApiException
    {
        return new BeliqApiException('failed', $code, $status, null, $retryAfter);
    }
}
