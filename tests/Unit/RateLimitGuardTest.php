<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Exceptions\TooManyRequestsException;
use DreamFactory\Core\Semantic\RateLimitGuard;
use PHPUnit\Framework\TestCase;

class RateLimitGuardTest extends TestCase
{
    protected function setUp(): void
    {
        FakeCheckOnlyLimiter::$refuse = false;
        FakeEnforcingLimiter::$calls = 0;
    }

    public function testRefusalFromCheckReachesTheCallerAs429(): void
    {
        // df-ai's check() throws AiProviderException (a RuntimeException,
        // code 429), which DF's REST handler would answer with HTTP 500.
        FakeCheckOnlyLimiter::$refuse = true;
        try {
            RateLimitGuard::apply(FakeCheckOnlyLimiter::class, 7, 'anthropic');
            $this->fail('An over-limit draft must be refused.');
        } catch (TooManyRequestsException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertStringContainsString('rate limited', $e->getMessage());
        }
    }

    public function testUnderTheLimitPasses(): void
    {
        RateLimitGuard::apply(FakeCheckOnlyLimiter::class, 7, 'anthropic');
        $this->addToAssertionCount(1);
    }

    public function testOtherErrorsAreNotTurnedInto429(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(500);
        RateLimitGuard::apply(FakeFailingLimiter::class, 7, 'anthropic');
    }

    public function testEnforceIsPreferredWhenDfAiHasIt(): void
    {
        RateLimitGuard::apply(FakeEnforcingLimiter::class, 7, 'anthropic');
        $this->assertSame(1, FakeEnforcingLimiter::$calls);
    }

    public function testMissingDfAiIsANoOp(): void
    {
        RateLimitGuard::apply('DreamFactory\\Core\\AI\\Services\\NoSuchLimiter', 7, 'anthropic');
        $this->addToAssertionCount(1);
    }
}

final class FakeCheckOnlyLimiter
{
    public static bool $refuse = false;

    public static function check(int $serviceId, string $providerName): void
    {
        if (self::$refuse) {
            throw new \RuntimeException("$providerName: rate limited (429). Retry after 60 seconds.", 429);
        }
    }
}

final class FakeFailingLimiter
{
    public static function check(int $serviceId, string $providerName): void
    {
        throw new \RuntimeException('cache down', 500);
    }
}

final class FakeEnforcingLimiter
{
    public static int $calls = 0;

    public static function enforce(int $serviceId, string $providerName): void
    {
        self::$calls++;
    }

    public static function check(int $serviceId, string $providerName): void
    {
        throw new \LogicException('check() must not be called when enforce() exists');
    }
}
