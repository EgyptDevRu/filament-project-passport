<?php

namespace EgyptDevRu\FilamentProjectPassport\Services;

use EgyptDevRu\FilamentProjectPassport\Support\InstallationStatus;
use EgyptDevRu\FilamentProjectPassport\Support\LicenseApiGateway;
use EgyptDevRu\FilamentProjectPassport\Support\LicenseErrorCode;
use EgyptDevRu\FilamentProjectPassport\Support\LicenseProduct;
use EgyptDevRu\FilamentProjectPassport\Support\SignedCachePayload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * License / developer-info API client.
 */
final class LicenseApiClient
{
    /** Successful responses stay warm for 12 hours. */
    private const int CACHE_TTL_SECONDS = 12 * 60 * 60;

    /** Failed / unreachable responses are cached briefly to avoid hammering the API. */
    private const int FAILURE_CACHE_TTL_SECONDS = 15 * 60;

    private const int REQUEST_TIMEOUT_SECONDS = 5;

    private const int CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * Fetch (and cache) license / developer information for the current host.
     *
     * @return array<string, mixed>
     */
    public function fetch(): array
    {
        // Default APP_NAME ⇒ default cache prefix on shared Redis. Refuse license
        // until the host sets a unique name (do not read/write Redis for this case).
        if ($this->usesDefaultAppName()) {
            return $this->withMeta($this->defaultAppNameBlock(), fromCache: false);
        }

        $host = $this->resolveHost();
        $cacheKey = $this->cacheKey($host);

        $cached = $this->cachedPayload($host);

        if ($cached !== null) {
            return $cached;
        }

        $result = $this->requestFromApi($host);

        $ttl = ($result['request_failed'] ?? false)
            ? self::FAILURE_CACHE_TTL_SECONDS
            : self::CACHE_TTL_SECONDS;

        Cache::put($cacheKey, SignedCachePayload::seal($this->cacheablePayload($result)), $ttl);

        return $this->withMeta($result, fromCache: false);
    }

    /**
     * Cached license payload only — never hits the network. Null when missing, tampered,
     * or APP_NAME is still the Laravel default.
     *
     * @return array<string, mixed>|null
     */
    public function cachedPayload(?string $host = null): ?array
    {
        if ($this->usesDefaultAppName()) {
            return null;
        }

        $cached = SignedCachePayload::open(Cache::get($this->cacheKey($host)));

        if ($cached === null) {
            return null;
        }

        return $this->withMeta($cached, fromCache: true);
    }

    /**
     * True when APP_NAME is still Laravel's default (shared Redis cache-prefix collision risk).
     * An explicit developer_product_name / UUID developer_product_key means the install is configured.
     */
    public function usesDefaultAppName(): bool
    {
        if (trim((string) config('app.developer_product_name', '')) !== '') {
            return false;
        }

        if (LicenseProduct::isUuid(trim((string) config('app.developer_product_key', '')))) {
            return false;
        }

        return strcasecmp(trim((string) config('app.name', '')), 'Laravel') === 0;
    }

    /**
     * Bust the cached API response for the current host and re-fetch.
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $this->forgetCache();

        return $this->fetch();
    }

    public function isOfficial(): bool
    {
        return $this->isOfficialPayload($this->fetch());
    }

    /**
     * Documentation is available only for a verified installation (`is_official`).
     */
    public function allowsDocumentation(): bool
    {
        return InstallationStatus::isVerified($this->fetch());
    }

    /**
     * True when cache has a successful unverified installation (hide Documentation nav).
     * Cold cache / failed checks are NOT unverified — nav stays visible.
     */
    public function isKnownUnofficialFromCache(): bool
    {
        $cached = $this->cachedPayload();

        if ($cached === null) {
            return false;
        }

        return InstallationStatus::isUnverified($cached);
    }

    /**
     * Content gate — verified installation from cache only. Never hits the network.
     * Cold / failed / unknown cache ⇒ false (page can still be opened; body stays locked).
     */
    public function allowsDocumentationFromCache(): bool
    {
        $cached = $this->cachedPayload();

        if ($cached === null) {
            return false;
        }

        return InstallationStatus::isVerified($cached);
    }

    /**
     * Warm (or refresh-after-failure) the license cache without blocking the request.
     * Safe to call from Filament::serving and page mounts.
     */
    public function dispatchBackgroundFetch(bool $force = false): bool
    {
        $cached = $this->cachedPayload();

        // Keep a warm successful cache; retry briefly-cached failures when forced
        // or when nothing is cached yet.
        if ($cached !== null && ! $force) {
            if (! LicenseErrorCode::isUndefinedStatus($cached)) {
                return false;
            }
        }

        $lockKey = $this->cacheKey().'.fetching';

        if (! Cache::add($lockKey, true, 60)) {
            return false;
        }

        if (app()->runningUnitTests()) {
            Cache::forget($lockKey);

            return true;
        }

        dispatch(function () use ($lockKey, $force): void {
            try {
                $client = app(self::class);

                if ($force) {
                    $client->forgetCache();
                }

                $client->fetch();
            } finally {
                Cache::forget($lockKey);
            }
        })->afterResponse();

        return true;
    }

    public function forgetCache(): void
    {
        $host = $this->resolveHost();
        $product = LicenseProduct::prepare();

        Cache::forget($this->cacheKey($host, $product));

        // Clear transitional empty-key cache entries from an earlier rollout
        // (those used md5(host|product|) instead of md5(host|product)).
        if (LicenseProduct::prepareLicenseKey() === '') {
            Cache::forget('filament-project-passport.license.'.md5($host.'|'.$product.'|'));
        }
    }

    public function cacheKey(?string $host = null, ?string $product = null): string
    {
        $host = $host !== null && $host !== ''
            ? $this->normalizeHost($host)
            : $this->resolveHost();

        $product ??= LicenseProduct::prepare();
        $licenseKey = LicenseProduct::prepareLicenseKey();

        // Default IP+domain installs (no UUID key): cache by host|product only.
        if ($licenseKey === '') {
            return 'filament-project-passport.license.'.md5($host.'|'.$product);
        }

        return 'filament-project-passport.license.'.md5($host.'|'.$product.'|'.$licenseKey);
    }

    public function endpoint(): string
    {
        return LicenseApiGateway::licenseCheckUrl();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isOfficialPayload(array $payload): bool
    {
        if ($this->usesDefaultAppName()) {
            return false;
        }

        return ! LicenseErrorCode::isUndefinedStatus($payload)
            && (bool) ($payload['is_official'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultAppNameBlock(): array
    {
        return $this->undefinedFallback(
            errorCode: LicenseErrorCode::APP_NAME_DEFAULT,
            error: LicenseErrorCode::description(LicenseErrorCode::APP_NAME_DEFAULT),
            sentHost: $this->resolveHost(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function requestFromApi(string $host): array
    {
        $endpoint = $this->endpoint();
        $product = LicenseProduct::prepare();
        $licenseKey = LicenseProduct::prepareLicenseKey();

        try {
            $body = [
                'host' => $host,
                'domain' => $host,
                'product' => $product,
            ];

            if ($licenseKey !== '') {
                $body['license_key'] = $licenseKey;
            }

            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->withOptions($this->httpClientOptions())
                ->asJson()
                ->withHeaders($this->requestHeaders($host, $product, $licenseKey))
                ->post($endpoint, $body);

            $status = $response->status();
            $rawBody = (string) $response->body();
            $json = $this->decodeJsonBody($rawBody);

            if ($response->failed() || $status !== 200) {
                $errorCode = $this->classifyHttpFailure($status, $rawBody);

                return $this->undefinedFallback(
                    errorCode: $errorCode,
                    error: LicenseErrorCode::description($errorCode)." (HTTP {$status})",
                    httpStatus: $status,
                    responseBody: $rawBody,
                    endpoint: $endpoint,
                    sentHost: $host,
                );
            }

            if ($json === null) {
                return $this->undefinedFallback(
                    errorCode: LicenseErrorCode::JSON_INVALID,
                    error: LicenseErrorCode::description(LicenseErrorCode::JSON_INVALID),
                    httpStatus: $status,
                    responseBody: $rawBody,
                    endpoint: $endpoint,
                    sentHost: $host,
                );
            }

            if ($json === []) {
                return $this->undefinedFallback(
                    errorCode: LicenseErrorCode::JSON_EMPTY,
                    error: LicenseErrorCode::description(LicenseErrorCode::JSON_EMPTY),
                    httpStatus: $status,
                    responseBody: $rawBody,
                    endpoint: $endpoint,
                    sentHost: $host,
                );
            }

            return array_merge($this->normalizePayload($json), [
                'request_failed' => false,
                'error_code' => null,
                'error' => null,
                'http_status' => $status,
                'response_body' => null,
                'endpoint' => $endpoint,
                'sent_host' => $host,
            ]);
        } catch (Throwable $exception) {
            $errorCode = $this->classifyException($exception);

            return $this->undefinedFallback(
                errorCode: $errorCode,
                error: LicenseErrorCode::description($errorCode).': '.$exception->getMessage(),
                httpStatus: null,
                responseBody: null,
                endpoint: $endpoint,
                sentHost: $host,
            );
        }
    }

    private function classifyHttpFailure(int $status, string $body): string
    {
        if ($this->looksLikeCloudflare($status, $body)) {
            return match ($status) {
                520 => LicenseErrorCode::CF_520,
                521 => LicenseErrorCode::CF_521,
                522 => LicenseErrorCode::CF_522,
                523 => LicenseErrorCode::CF_523,
                524 => LicenseErrorCode::CF_524,
                525 => LicenseErrorCode::CF_525,
                526 => LicenseErrorCode::CF_526,
                530 => LicenseErrorCode::CF_530,
                default => LicenseErrorCode::CF_BLOCK,
            };
        }

        return match ($status) {
            401 => LicenseErrorCode::HTTP_401,
            403 => LicenseErrorCode::HTTP_403,
            404 => LicenseErrorCode::HTTP_404,
            429 => LicenseErrorCode::HTTP_429,
            500 => LicenseErrorCode::HTTP_500,
            502 => LicenseErrorCode::HTTP_502,
            503 => LicenseErrorCode::HTTP_503,
            504 => LicenseErrorCode::HTTP_504,
            default => LicenseErrorCode::HTTP_OTHER,
        };
    }

    private function looksLikeCloudflare(int $status, string $body): bool
    {
        if (in_array($status, [520, 521, 522, 523, 524, 525, 526, 530], true)) {
            return true;
        }

        $haystack = Str::lower($body);

        return str_contains($haystack, 'cloudflare')
            || str_contains($haystack, 'cf-ray')
            || str_contains($haystack, 'cf-error')
            || str_contains($haystack, 'attention required! | cloudflare')
            || str_contains($haystack, '__cf_chl');
    }

    private function classifyException(Throwable $exception): string
    {
        $message = Str::lower($exception->getMessage());

        if (
            str_contains($message, 'could not resolve host')
            || str_contains($message, 'name or service not known')
            || str_contains($message, 'getaddrinfo')
            || str_contains($message, 'nodename nor servname')
            || str_contains($message, 'nxdomain')
            || str_contains($message, 'curl error 6')
        ) {
            return LicenseErrorCode::DNS_NXDOMAIN;
        }

        if (
            str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'curl error 28')
        ) {
            return LicenseErrorCode::NET_TIMEOUT;
        }

        if ($exception instanceof ConnectionException) {
            return LicenseErrorCode::NET_CONNECTION;
        }

        return LicenseErrorCode::UNKNOWN;
    }

    /**
     * Prefer HTTP/2 for the license API call (Cloudflare / modern HTTPS origins).
     *
     * Use Guzzle's request `version` option only. Passing CURLOPT_HTTP_VERSION
     * via the raw `curl` options conflicts with Guzzle-managed request handling
     * (rejected on recent Guzzle / Laravel HTTP clients).
     *
     * @return array<string, mixed>
     */
    private function httpClientOptions(): array
    {
        return [
            'version' => '2.0',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function requestHeaders(string $host, ?string $product = null, ?string $licenseKey = null): array
    {
        $headers = [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36',
            'Accept' => 'application/json, text/plain, */*',
            'X-Application-Host' => $host,
            'X-Requested-With' => 'FilamentProjectPassport',
        ];

        $product ??= LicenseProduct::prepare();
        $licenseKey ??= LicenseProduct::prepareLicenseKey();

        if ($product !== '') {
            $headers['X-Application-Product'] = $product;
        }

        if ($licenseKey !== '') {
            $headers['X-Application-License-Key'] = $licenseKey;
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonBody(string $rawBody): ?array
    {
        $rawBody = preg_replace('/^\xEF\xBB\xBF/', '', $rawBody) ?? $rawBody;

        if (trim($rawBody) === '') {
            return [];
        }

        $decoded = json_decode($rawBody, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Prefers the host configured via `config('app.url')` (not raw env('APP_URL')).
     * Falls back to the current request's host only for local/dev environments
     * where APP_URL is unset or still points at localhost.
     *
     * Background API dispatch is skipped only when app()->runningUnitTests().
     */
    private function resolveHost(): string
    {
        $configured = $this->configuredAppHost();

        if ($configured !== null) {
            return $this->normalizeHost($configured);
        }

        try {
            $host = request()->getHost();
        } catch (Throwable) {
            $host = null;
        }

        if (is_string($host) && $host !== '') {
            return $this->normalizeHost($host);
        }

        return 'unknown.host';
    }

    /**
     * Lowercase and strip a single leading "www." so license checks and cache
     * keys treat www.example.com and example.com as the same host.
     */
    private function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));

        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return $host !== '' ? $host : 'unknown.host';
    }

    private function configuredAppHost(): ?string
    {
        $appUrl = (string) config('app.url', '');
        $parsed = parse_url($appUrl, PHP_URL_HOST);

        if (! is_string($parsed) || $parsed === '') {
            return null;
        }

        if (in_array(strtolower($parsed), ['localhost', '127.0.0.1', '::1'], true)) {
            return null;
        }

        return $parsed;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     is_official: bool,
     *     domain_verified: bool,
     *     developer_name: ?string,
     *     email: ?string,
     *     phone: ?string,
     *     support_warranty_until: ?string,
     *     extended_support_warranty_until: ?string,
     *     client_name: ?string,
     *     project_name: ?string,
     *     billing_term: ?string,
     *     grant_type: ?string,
     * }
     */
    private function normalizePayload(array $payload): array
    {
        return [
            'is_official' => $this->toBool($payload['is_official'] ?? false),
            'domain_verified' => $this->toBool($payload['domain_verified'] ?? false),
            'developer_name' => $this->nullableString($payload['developer_name'] ?? null),
            'email' => $this->nullableString($payload['email'] ?? null),
            'phone' => $this->nullableString($payload['phone'] ?? null),
            'support_warranty_until' => $this->nullableString($payload['support_warranty_until'] ?? null),
            'extended_support_warranty_until' => $this->nullableString($payload['extended_support_warranty_until'] ?? null),
            'client_name' => $this->nullableString($payload['client_name'] ?? null),
            'project_name' => $this->nullableString($payload['project_name'] ?? null),
            'billing_term' => $this->nullableString($payload['billing_term'] ?? null),
            'grant_type' => $this->nullableString($payload['grant_type'] ?? null),
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function cacheablePayload(array $result): array
    {
        return [
            'is_official' => (bool) ($result['is_official'] ?? false),
            'domain_verified' => (bool) ($result['domain_verified'] ?? false),
            'developer_name' => $result['developer_name'] ?? null,
            'email' => $result['email'] ?? null,
            'phone' => $result['phone'] ?? null,
            'support_warranty_until' => $result['support_warranty_until'] ?? null,
            'extended_support_warranty_until' => $result['extended_support_warranty_until'] ?? null,
            'client_name' => $result['client_name'] ?? null,
            'project_name' => $result['project_name'] ?? null,
            'billing_term' => $result['billing_term'] ?? null,
            'grant_type' => $result['grant_type'] ?? null,
            'request_failed' => (bool) ($result['request_failed'] ?? false),
            'error_code' => $result['error_code'] ?? null,
            'error' => $result['error'] ?? null,
            'http_status' => $result['http_status'] ?? null,
            'response_body' => isset($result['response_body']) ? Str::limit((string) $result['response_body'], 1000) : null,
            'endpoint' => $result['endpoint'] ?? $this->endpoint(),
            'sent_host' => $result['sent_host'] ?? null,
            'cached_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withMeta(array $payload, bool $fromCache): array
    {
        return array_merge($this->normalizePayload($payload), [
            'from_cache' => $fromCache,
            'request_failed' => (bool) ($payload['request_failed'] ?? false),
            'error_code' => $payload['error_code'] ?? null,
            'error' => $payload['error'] ?? null,
            'http_status' => $payload['http_status'] ?? null,
            'response_body' => $payload['response_body'] ?? null,
            'endpoint' => $payload['endpoint'] ?? $this->endpoint(),
            'sent_host' => $payload['sent_host'] ?? null,
            'cached_at' => $this->nullableString($payload['cached_at'] ?? null),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function undefinedFallback(
        string $errorCode,
        ?string $error = null,
        ?int $httpStatus = null,
        ?string $responseBody = null,
        ?string $endpoint = null,
        ?string $sentHost = null,
    ): array {
        return [
            'is_official' => false,
            'domain_verified' => false,
            'developer_name' => null,
            'email' => null,
            'phone' => null,
            'support_warranty_until' => null,
            'extended_support_warranty_until' => null,
            'client_name' => null,
            'project_name' => null,
            'billing_term' => null,
            'grant_type' => null,
            'request_failed' => true,
            'error_code' => $errorCode,
            'error' => $error,
            'http_status' => $httpStatus,
            'response_body' => $responseBody !== null ? Str::limit($responseBody, 1000) : null,
            'endpoint' => $endpoint ?? $this->endpoint(),
            'sent_host' => $sentHost,
        ];
    }
}
