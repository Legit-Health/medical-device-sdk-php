<?php

declare(strict_types=1);

namespace LegitHealth\MedicalDevice\Response\Value;

use UnexpectedValueException;

/**
 * @internal typed access to decoded JSON, used to read `patientManagement`
 */
final class Json
{
    /**
     * @param array<mixed> $json
     */
    public static function float(array $json, string $key): float
    {
        $value = $json[$key] ?? null;
        if (!\is_int($value) && !\is_float($value)) {
            throw self::unexpected($key, 'a number');
        }

        return (float) $value;
    }

    /**
     * @param array<mixed> $json
     */
    public static function optionalFloat(array $json, string $key): ?float
    {
        return ($json[$key] ?? null) === null ? null : self::float($json, $key);
    }

    /**
     * @param array<mixed> $json
     */
    public static function bool(array $json, string $key): bool
    {
        $value = $json[$key] ?? null;
        if (!\is_bool($value)) {
            throw self::unexpected($key, 'a boolean');
        }

        return $value;
    }

    /**
     * @param array<mixed> $json
     * @return array<string, mixed>
     */
    public static function object(array $json, string $key): array
    {
        $value = $json[$key] ?? null;
        if (!\is_array($value)) {
            throw self::unexpected($key, 'an object');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<mixed> $json
     * @return array<string, mixed>|null
     */
    public static function optionalObject(array $json, string $key): ?array
    {
        return ($json[$key] ?? null) === null ? null : self::object($json, $key);
    }

    public static function unexpected(string $key, string $expected): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf('Unexpected response from the medical device: "%s" should be %s', $key, $expected));
    }
}
