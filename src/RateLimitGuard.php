<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Exceptions\TooManyRequestsException;

/**
 * Applies df-ai's per-connection rate limit to a drafting call and makes a
 * refusal reach the caller as HTTP 429.
 *
 * df-ai's RateLimiter::check() throws an AiProviderException, which DF's REST
 * error handler answers with HTTP 500. df-ai releases that have
 * RateLimiter::enforce() raise a TooManyRequestsException themselves; for
 * older ones the refusal (exception code 429) is converted here. df-ai is
 * optional, so the limiter class is passed in by name.
 */
final class RateLimitGuard
{
    /**
     * @param class-string|string $limiter df-ai's RateLimiter class
     *
     * @throws TooManyRequestsException when the connection is over its limit
     */
    public static function apply(string $limiter, int $serviceId, string $providerName): void
    {
        if (!class_exists($limiter)) {
            return;
        }
        if (method_exists($limiter, 'enforce')) {
            $limiter::enforce($serviceId, $providerName);

            return;
        }
        try {
            $limiter::check($serviceId, $providerName);
        } catch (\RuntimeException $e) {
            if ((int) $e->getCode() === 429) {
                throw new TooManyRequestsException($e->getMessage());
            }
            throw $e;
        }
    }
}
