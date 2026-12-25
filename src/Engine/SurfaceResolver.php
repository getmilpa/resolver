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

use Milpa\Resolver\Capability\RequirementLevel;
use Milpa\Resolver\Input\ResolutionInput;
use Milpa\Resolver\Manifest\ContractManifest;
use Milpa\Resolver\Manifest\VersionManifest;

/**
 * Resolve enabled surfaces and warn about inactive surfaces expected by matched contracts.
 *
 * @internal
 */
final class SurfaceResolver
{
    private const CODE_SURFACE_REQUIREMENT_UNMET = 'MILPA_SURFACE_REQUIREMENT_UNMET';
    private const CODE_SURFACE_NOT_ENABLED = 'MILPA_SURFACE_NOT_ENABLED';

    /**
     * Resolve each active surface's capability requirements (from the surface definitions carried in
     * `environment.surfaces`) and carry its declared warnings; contract-declared surface needs that the
     * host has not enabled become non-blocking warnings.
     *
     * @param list<ContractManifest> $contracts
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    public function resolve(ResolutionInput $input, CapabilityProviders $providers, array $contracts): array
    {
        $host = $input->hostProfile;
        $active = $this->activeSurfaces($input);
        $definitions = $this->surfaceDefinitions($input);
        $supports = $this->surfaceSupportIndex($input->versionManifests);

        $missing = [];
        $warnings = [];
        $resolved = [];

        foreach ($active as $surface) {
            $definition = $definitions[$surface] ?? ['requires' => [], 'warnings' => []];
            $closed = true;

            foreach ($definition['requires'] as $capabilityId) {
                if ($providers->exact($capabilityId) === []) {
                    $closed = false;
                    $missing[] = [
                        'kind' => 'surface-requirement',
                        'id' => $capabilityId,
                        'constraint' => '*',
                        'level' => RequirementLevel::Required->value,
                        'requiredBy' => sprintf('surface:%s', $surface),
                        'surface' => $surface,
                        'code' => self::CODE_SURFACE_REQUIREMENT_UNMET,
                        'reason' => sprintf(
                            'Active surface "%s" requires the capability "%s", which no provider offers.',
                            $surface,
                            $capabilityId,
                        ),
                    ];
                }
            }

            foreach ($definition['warnings'] as $warning) {
                $code = is_string($warning['code'] ?? null) ? $warning['code'] : 'HTTP_SURFACE_WARNING';
                $message = is_string($warning['message'] ?? null) ? $warning['message'] : '';
                $warnings[] = [
                    'kind' => 'surface',
                    'id' => $surface,
                    'surface' => $surface,
                    'code' => $code,
                    'requiredBy' => sprintf('surface:%s', $surface),
                    'fallback' => null,
                    'message' => $message,
                ];
            }

            if ($closed) {
                $resolved[] = [
                    'kind' => 'surface',
                    'id' => $surface,
                    'constraint' => '*',
                    'level' => RequirementLevel::Required->value,
                    'requiredBy' => ManifestFields::hostLabel($host),
                    'providedBy' => $supports[$surface] ?? 'host',
                    'via' => 'direct',
                ];
            }
        }

        foreach ($contracts as $contract) {
            $label = ManifestFields::contractLabel($contract);
            foreach ($contract->surfaceRequirements as $surface) {
                if (in_array($surface, $active, true)) {
                    continue;
                }
                $warnings[] = [
                    'kind' => 'surface',
                    'id' => $surface,
                    'surface' => $surface,
                    'code' => self::CODE_SURFACE_NOT_ENABLED,
                    'requiredBy' => $label,
                    'fallback' => null,
                    'message' => sprintf(
                        'Contract %s expects surface "%s", which the host has not enabled.',
                        $label,
                        $surface,
                    ),
                ];
            }
        }

        return [$missing, $warnings, $resolved];
    }

    /**
     * The surfaces to check: the runtime-active set unioned with the host's enabled surfaces.
     *
     * @return list<string>
     */
    private function activeSurfaces(ResolutionInput $input): array
    {
        $active = [];
        foreach ([...$input->activeSurfaces, ...$input->hostProfile->enabledSurfaces] as $surface) {
            if (!in_array($surface, $active, true)) {
                $active[] = $surface;
            }
        }
        sort($active);

        return $active;
    }

    /**
     * Surface definitions carried in `environment.surfaces` (spec §18): each names the capabilities the
     * surface requires and the warnings it declares.
     *
     * @return array<string, array{requires: list<string>, warnings: list<array<string, mixed>>}>
     */
    private function surfaceDefinitions(ResolutionInput $input): array
    {
        $raw = $input->environment['surfaces'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $surface = $definition['surface'] ?? null;
            if (!is_string($surface) || $surface === '') {
                continue;
            }

            $requires = [];
            foreach (ManifestFields::rawList($definition, 'requires') as $entry) {
                if (is_string($entry) && $entry !== '') {
                    $requires[] = $entry;
                }
            }

            $warnings = [];
            foreach (ManifestFields::rawList($definition, 'warnings') as $entry) {
                if (is_array($entry)) {
                    /** @var array<string, mixed> $entry */
                    $warnings[] = $entry;
                }
            }

            $out[$surface] = ['requires' => $requires, 'warnings' => $warnings];
        }

        return $out;
    }

    /**
     * Map each surface to the first version manifest that declares support for it (`surfaces.supports`).
     *
     * @param list<VersionManifest> $manifests
     *
     * @return array<string, string>
     */
    private function surfaceSupportIndex(array $manifests): array
    {
        $index = [];
        foreach ($manifests as $manifest) {
            $package = sprintf('%s@%s', $manifest->package, $manifest->version);
            foreach (ManifestFields::rawList($manifest->surfaces, 'supports') as $entry) {
                if (is_string($entry) && $entry !== '' && !isset($index[$entry])) {
                    $index[$entry] = $package;
                }
            }
        }

        return $index;
    }
}
