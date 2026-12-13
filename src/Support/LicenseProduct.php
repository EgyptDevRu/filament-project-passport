<?php

namespace EgyptDevRu\FilamentProjectPassport\Support;

/**
 * Builds license product identifiers for API requests.
 *
 * Uses `config('app.developer_product_name')` when set; otherwise `config('app.name')`.
 * Optional `config('app.developer_product_key')` (UUID) produces a license proof via HMAC.
 */
final class LicenseProduct
{
    /**
     * Resolve the configured product source for the license request.
     */
    public static function prepare(): string
    {
        $normalized = self::normalizedSourceName();

        if ($normalized === '') {
            return '';
        }

        return base64_encode($normalized);
    }

    /**
     * HMAC proof when developer_product_key is a UUID (Full Ownership path).
     * Empty / non-UUID → default IP + domain auth (most projects).
     *
     * Formula: hash_hmac('sha256', normalizedProductName, strtolower(uuid))
     * — UUID is the secret key; product name is the message.
     */
    public static function prepareLicenseKey(): string
    {
        $rawKey = trim((string) config('app.developer_product_key', ''));

        if ($rawKey === '' || ! self::isUuid($rawKey)) {
            return '';
        }

        $material = self::normalizedSourceName();

        if ($material === '') {
            return '';
        }

        return hash_hmac('sha256', $material, strtolower($rawKey));
    }

    public static function fromAppName(?string $name = null): string
    {
        $normalized = self::normalizeDisplayName($name !== null
            ? $name
            : (string) config('app.name', ''));

        if ($normalized === '') {
            return '';
        }

        return base64_encode($normalized);
    }

    public static function normalizedSourceName(): string
    {
        $developerProductName = trim((string) config('app.developer_product_name', ''));

        if ($developerProductName !== '') {
            $normalized = self::normalizeDisplayName($developerProductName);

            if ($normalized !== '') {
                return $normalized;
            }
        }

        return self::normalizeDisplayName((string) config('app.name', ''));
    }

    public static function isUuid(string $value): bool
    {
        $value = trim($value);

        if ($value === '') {
            return false;
        }

        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value
        ) === 1;
    }

    private static function normalizeDisplayName(string $raw): string
    {
        $lettersOnly = preg_replace('/[^A-Za-z]+/', '', $raw) ?? '';

        return strtoupper($lettersOnly);
    }
}
