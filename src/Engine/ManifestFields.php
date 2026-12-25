<?php

/**
 * This file is part of Milpa Resolver — the architecture resolver for the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/resolver
 */

declare(strict_types=1);

namespace Milpa\Resolver\Engine;

use Milpa\Resolver\Manifest\ContractManifest;
use Milpa\Resolver\Manifest\HostProfile;
use Milpa\Resolver\Manifest\VersionManifest;

/**
 * Read the raw declaration formats shared by matching, surface checks and boot ordering.
 *
 * @internal
 */
final class ManifestFields
{
    /**
     * Read a nested list under $key from a manifest sub-map, tolerating a missing or non-array value.
     *
     * @param array<string, mixed> $map
     *
     * @return list<mixed>
     */
    public static function rawList(array $map, string $key): array
    {
        $value = $map[$key] ?? null;

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * The id of a capability manifest entry: the string itself for a bare FQCN, or the `id` key for a
     * structured record.
     */
    public static function entryId(mixed $entry): ?string
    {
        if (is_string($entry)) {
            $entry = trim($entry);

            return $entry === '' ? null : $entry;
        }
        if (is_array($entry) && isset($entry['id']) && is_scalar($entry['id'])) {
            $id = trim((string) $entry['id']);

            return $id === '' ? null : $id;
        }

        return null;
    }

    /**
     * Split an `id@constraint` string; a bare id defaults the constraint to `*`.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitConstraint(string $entry): array
    {
        [$id, $constraint] = self::splitImplementation($entry);

        return [$id, $constraint ?? '*'];
    }

    /**
     * Split an `id@version` implementation string. A bare id yields a NULL version — not `0.0.0`,
     * which is a real version meaning "too old" rather than "nobody declared one".
     *
     * @return array{0: string, 1: string|null}
     */
    public static function splitImplementation(string $entry): array
    {
        $at = strpos($entry, '@');
        if ($at === false) {
            return [trim($entry), null];
        }

        $id = trim(substr($entry, 0, $at));
        $version = trim(substr($entry, $at + 1));

        return [$id, $version === '' ? null : $version];
    }

    /** Identify the shape set by the legacy manifest loader. */
    public static function isLegacy(VersionManifest $manifest): bool
    {
        return ($manifest->metadata['shape'] ?? null) === 'legacy-contracts';
    }

    /** Identify the host as the source of a requirement. */
    public static function hostLabel(HostProfile $host): string
    {
        return sprintf('hostProfile:%s@%s', $host->name, $host->version);
    }

    /** Identify the contract contributing a capability or a surface requirement. */
    public static function contractLabel(ContractManifest $contract): string
    {
        return sprintf('contract:%s@%s', $contract->id, $contract->version);
    }
}
