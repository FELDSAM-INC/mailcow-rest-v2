<?php

namespace App\Services\Quarantine;

use App\Exceptions\ProblemException;
use App\Support\Http\ProblemType;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * The throttling of the notification links' public operations: previews and confirmations share
 * one limit per client address (`restv2:throttle:quarantine-link:<sha256(ip)>`, 60 a minute). Every
 * attempt with a well-formed secret counts, whether the link exists or not, so the links cannot be
 * guessed at speed; above the limit the answer is `429` with `Retry-After`.
 */
class QuarantineLinkThrottle
{
    private readonly RateLimiter $limiter;

    public function __construct(CacheFactory $cache)
    {
        $this->limiter = new RateLimiter($cache->store('restv2'));
    }

    /**
     * Counts an attempt, or refuses it when the address reached the limit.
     *
     * @throws ProblemException too-many-requests
     */
    public function attempt(string $ip): void
    {
        $key = 'throttle:quarantine-link:'.hash('sha256', $ip);
        $max = max(1, (int) config('restv2.quarantine.link_max_attempts', 60));

        if ($this->limiter->tooManyAttempts($key, $max)) {
            $retryAfter = max(1, $this->limiter->availableIn($key));

            throw new ProblemException(ProblemType::TooManyRequests, 'Too many requests. Try again later.', ['retryAfter' => $retryAfter], ['Retry-After' => (string) $retryAfter]);
        }

        $this->limiter->hit($key, max(1, (int) config('restv2.quarantine.link_window', 60)));
    }
}
