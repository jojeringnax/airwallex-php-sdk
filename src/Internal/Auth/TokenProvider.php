<?php

declare(strict_types=1);

namespace Jojeringnax\Airwallex\Internal\Auth;

use Closure;
use DateTimeImmutable;
use Jojeringnax\Airwallex\Credentials;
use Jojeringnax\Airwallex\Environment;
use Jojeringnax\Airwallex\Exception\ConfigurationException;
use Jojeringnax\Airwallex\Exception\ProtocolException;
use Jojeringnax\Airwallex\Internal\Http\HttpExchange;
use Jojeringnax\Airwallex\Internal\Http\ResponseDecoder;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;

/** @internal Synchronous token reuse; PSR-16 does not provide a distributed lock. */
final class TokenProvider
{
    private const REFRESH_MARGIN_SECONDS = 60;

    /** @var array{token: string, expires_at: string, refresh_at?: int}|null */
    private ?array $memory = null;
    private readonly string $cacheKey;

    public function __construct(
        private readonly HttpExchange $exchange,
        private readonly ResponseDecoder $decoder,
        #[SensitiveParameter] private readonly Credentials $credentials,
        Environment $environment,
        #[SensitiveParameter] private readonly ?string $loginAccountId,
        #[SensitiveParameter] private readonly ?string $delegatedAccountId,
        private readonly ?CacheInterface $cache,
        private readonly Closure $clock,
    ) {
        $this->cacheKey = hash('sha256', implode('|', [
            'airwallex-sdk-token-v1', $environment->value, $credentials->fingerprint(),
            $loginAccountId === null ? '-' : strlen($loginAccountId) . ':' . $loginAccountId,
            $delegatedAccountId === null ? '-' : strlen($delegatedAccountId) . ':' . $delegatedAccountId,
        ]));
    }

    public function token(): string
    {
        $now = $this->now();
        if ($this->reusable($this->memory, $now)) {
            return $this->memory['token'];
        }
        if ($this->cache !== null) {
            $cached = $this->cached();
            if ($this->reusable($cached, $this->now())) {
                $this->memory = $cached;
                return $cached['token'];
            }
        }
        $headers = $this->credentials->headers() + ['x-api-version' => '2026-08-21', 'Accept' => 'application/json'];
        if ($this->loginAccountId !== null) {
            $headers['x-login-as'] = $this->loginAccountId;
        }
        $data = $this->decoder->decode(
            $this->exchange->send('POST', '/api/v1/authentication/login', $headers),
            sensitiveValues: array_values($headers),
        );
        $now = $this->now();
        if (!$this->validToken($data) || ($expiresAt = $this->expiry($data['expires_at'])) <= $now) {
            throw new ProtocolException('Airwallex login returned an invalid or expired token.');
        }
        $margin = min(self::REFRESH_MARGIN_SECONDS, intdiv($expiresAt - $now, 2));
        $refreshAt = $expiresAt - $margin;
        $record = ['token' => $data['token'], 'expires_at' => $data['expires_at'], 'refresh_at' => $refreshAt];
        if ($this->cache !== null) {
            try {
                $stored = $this->cache->set($this->cacheKey, $record, $refreshAt - $now);
            } catch (\Throwable) {
                throw new ConfigurationException('The configured token cache failed.');
            }
            if (!$stored) {
                throw new ConfigurationException('The configured token cache did not store the token.');
            }
        }
        $this->memory = $record;
        return $data['token'];
    }

    public function invalidate(#[SensitiveParameter] string $rejectedToken): void
    {
        if ($this->memory !== null && $this->memory['token'] === $rejectedToken) {
            $this->memory = null;
        }
        if ($this->cache === null || !$this->cachedTokenMatches($rejectedToken)) {
            return;
        }
        try {
            $deleted = $this->cache->delete($this->cacheKey);
        } catch (\Throwable) {
            throw new ConfigurationException('The configured token cache failed.');
        }
        if (!$deleted && $this->cachedTokenMatches($rejectedToken)) {
            throw new ConfigurationException('The configured token cache did not invalidate the token.');
        }
    }

    /** @phpstan-impure */
    private function cachedTokenMatches(#[SensitiveParameter] string $token): bool
    {
        $cached = $this->cached();
        return is_array($cached) && ($cached['token'] ?? null) === $token;
    }

    private function cached(): mixed
    {
        try {
            return $this->cache?->get($this->cacheKey);
        } catch (\Throwable) {
            throw new ConfigurationException('The configured token cache failed.');
        }
    }

    /** @return list<string> */
    public function sensitiveValues(): array
    {
        return [...array_values($this->credentials->headers()),
             ...($this->memory === null ? [] : [$this->memory['token']]),
             ...array_values(array_filter(
                 [$this->loginAccountId,
                 $this->delegatedAccountId],
                 static fn (?string $id): bool => $id !== null
             ))];
    }

    private function now(): int
    {
        try {
            $now = ($this->clock)();
        } catch (\Throwable) {
            throw new ConfigurationException('The configured clock failed.');
        }
        if (!is_int($now) || $now < 0) {
            throw new ConfigurationException('The clock must return Unix seconds as a non-negative integer.');
        }
        return $now;
    }

    /** @phpstan-assert-if-true array{token: string, expires_at: string, refresh_at?: int} $data */
    private function reusable(#[SensitiveParameter] mixed $data, int $now): bool
    {
        if (!$this->validToken($data)) {
            return false;
        }
        $expiresAt = $this->expiry($data['expires_at']);
        $refreshAt = array_key_exists('refresh_at', $data)
            ? $data['refresh_at'] : $expiresAt - self::REFRESH_MARGIN_SECONDS;
        return is_int($refreshAt) && $now < $refreshAt && $refreshAt <= $expiresAt;
    }

    /** @phpstan-assert-if-true array{token: string, expires_at: string, refresh_at?: mixed} $data */
    private function validToken(#[SensitiveParameter] mixed $data): bool
    {
        if (!is_array($data) || !is_string($data['token'] ?? null) || !is_string($data['expires_at'] ?? null)) {
            return false;
        }
        return $data['token'] !== '' && preg_match('/[\x00-\x20\x7f]/', $data['token']) !== 1;
    }

    private function expiry(string $timestamp): int
    {
        $pattern = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?'
            . '(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)$/D';
        if (preg_match($pattern, $timestamp) !== 1) {
            return 0;
        }
        try {
            $date = new DateTimeImmutable($timestamp);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                return 0;
            }
            return $date->getTimestamp();
        } catch (\Exception) {
            return 0;
        }
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]'];
    }

    /** @return array<string, never> */
    public function __serialize(): array
    {
        throw new ConfigurationException('Authentication state cannot be serialized.');
    }
}
