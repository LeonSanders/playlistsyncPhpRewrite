<?php

namespace App\Services;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class TidalThrottler
{
    private const MIN_GAP_MS = 600;
    private const MAX_RETRIES = 5;

    private float $lastCall = 0.0;

    /**
     * Executes $call with rate-limiting (min 600ms gap) and automatic 429 retry
     * using exponential backoff (2s, 4s, 8s, 16s, 32s).
     */
    public function execute(callable $call): ResponseInterface
    {
        $delay = 2000;

        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            $since = (microtime(true) * 1000) - $this->lastCall;
            if ($since < self::MIN_GAP_MS) {
                usleep((int) ((self::MIN_GAP_MS - $since) * 1000));
            }

            $response = $call();
            $this->lastCall = microtime(true) * 1000;

            if ($response->getStatusCode() !== 429) {
                return $response;
            }

            $retryAfter = $delay;
            if ($response->hasHeader('Retry-After')) {
                $retryAfter = (int) ((float) $response->getHeaderLine('Retry-After') * 1000);
            }

            $wait = max($retryAfter, $delay);
            usleep($wait * 1000);

            $delay = min($delay * 2, 32000);
        }

        throw new RuntimeException('Tidal API rate limit exceeded after maximum retries');
    }
}
