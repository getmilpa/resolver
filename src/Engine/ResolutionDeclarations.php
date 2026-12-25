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

use Milpa\Resolver\Input\ResolutionInput;
use Milpa\Resolver\Manifest\ContractManifest;
use Milpa\Resolver\Manifest\VersionManifest;
use Milpa\Services\CapabilityMatcher;

/**
 * Collect and attribute requirements, implementations, suggestions and deprecations for one input.
 *
 * @internal
 */
final readonly class ResolutionDeclarations
{
    public function __construct(private ResolutionInput $input, private CapabilityMatcher $matcher)
    {
    }

    /**
     * Required contracts: the host profile's, plus every version manifest's `contracts.requires`.
     *
     * @return list<array{id: string, constraint: string, requiredBy: string}>
     */
    public function contractRequirements(): array
    {
        $host = $this->input->hostProfile;
        $out = [];
        $seen = [];

        foreach ($host->requiredContracts as $entry) {
            [$id, $constraint] = ManifestFields::splitConstraint($entry);
            $out[] = $this->dedupeContractRequirement($seen, $id, $constraint, ManifestFields::hostLabel($host));
        }

        foreach ($this->input->versionManifests as $manifest) {
            $package = sprintf('%s@%s', $manifest->package, $manifest->version);
            foreach (ManifestFields::rawList($manifest->contracts, 'requires') as $entry) {
                if (!is_string($entry)) {
                    continue;
                }
                [$id, $constraint] = ManifestFields::splitConstraint($entry);
                $out[] = $this->dedupeContractRequirement($seen, $id, $constraint, $package);
            }
        }

        return array_values(array_filter($out, static fn (?array $req): bool => $req !== null));
    }

    /**
     * @param array<string, bool> $seen
     *
     * @return array{id: string, constraint: string, requiredBy: string}|null
     */
    private function dedupeContractRequirement(array &$seen, string $id, string $constraint, string $requiredBy): ?array
    {
        $key = $id . "\0" . $constraint . "\0" . $requiredBy;
        if (isset($seen[$key])) {
            return null;
        }
        $seen[$key] = true;

        return ['id' => $id, 'constraint' => $constraint, 'requiredBy' => $requiredBy];
    }

    /**
     * Every contract implementation the installed packages declare, parsed from `contracts.implements`.
     *
     * @return list<array{id: string, version: string|null, legacy: bool, package: string}>
     */
    public function contractCandidates(string $contractId): array
    {
        $wanted = $this->matcher->identitiesOffered($contractId);
        $out = [];
        foreach ($this->input->versionManifests as $manifest) {
            $legacy = ManifestFields::isLegacy($manifest);
            $package = sprintf('%s@%s', $manifest->package, $manifest->version);
            foreach (ManifestFields::rawList($manifest->contracts, 'implements') as $entry) {
                if (!is_string($entry)) {
                    continue;
                }
                [$id, $version] = ManifestFields::splitImplementation($entry);
                if (array_intersect($this->matcher->identitiesOffered($id), $wanted) !== []) {
                    $out[] = ['id' => $id, 'version' => $version, 'legacy' => $legacy, 'package' => $package];
                }
            }
        }

        return $out;
    }

    /**
     * Required capabilities: the host profile's, the typed requirements (attributed to their declaring
     * package where known), and the capabilities the resolved contracts require.
     *
     * @param list<ContractManifest> $contracts
     *
     * @return list<array{id: string, constraint: string, oneOf: list<string>, requiredBy: string}>
     */
    public function capabilityRequirements(array $contracts): array
    {
        $host = $this->input->hostProfile;
        $owners = $this->requirementOwnerIndex($this->input->versionManifests);
        $out = [];
        $seen = [];

        $add = function (string $id, string $constraint, array $oneOf, string $requiredBy) use (&$out, &$seen): void {
            /** @var list<string> $oneOf */
            $key = $id . "\0" . $constraint . "\0" . $requiredBy;
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $out[] = ['id' => $id, 'constraint' => $constraint, 'oneOf' => $oneOf, 'requiredBy' => $requiredBy];
        };

        foreach ($host->requiredCapabilities as $entry) {
            [$id, $constraint] = ManifestFields::splitConstraint($entry);
            $add($id, $constraint, [], ManifestFields::hostLabel($host));
        }

        foreach ($this->input->capabilityRequirements as $requirement) {
            $add(
                $requirement->id,
                $requirement->constraint,
                $requirement->oneOf,
                $owners[$requirement->id] ?? 'input',
            );
        }

        foreach ($contracts as $contract) {
            foreach ($contract->requiresCapabilities as $id) {
                $add($id, '*', [], ManifestFields::contractLabel($contract));
            }
        }

        return $out;
    }

    /**
     * Map each capability id a manifest declares in `capabilities.requires` to that manifest's label,
     * so a typed requirement can be attributed to the package that declares it.
     *
     * @param list<VersionManifest> $manifests
     *
     * @return array<string, string>
     */
    private function requirementOwnerIndex(array $manifests): array
    {
        $index = [];
        foreach ($manifests as $manifest) {
            $package = sprintf('%s@%s', $manifest->package, $manifest->version);
            foreach (ManifestFields::rawList($manifest->capabilities, 'requires') as $entry) {
                $id = ManifestFields::entryId($entry);
                if ($id !== null && !isset($index[$id])) {
                    $index[$id] = $package;
                }
            }
        }

        return $index;
    }

    /**
     * Suggested capabilities: every manifest's `capabilities.suggests` plus the resolved contracts'.
     * Each carries the `fallback` its suggestion record declares (the graceful-degradation path of
     * {@see \Milpa\ValueObjects\Capability\CapabilitySuggestion}) — `null` for a legacy bare-FQCN
     * suggestion and for contract-declared suggestions, which are plain ids.
     *
     * @param list<ContractManifest> $contracts
     *
     * @return list<array{id: string, requiredBy: string, fallback: string|null}>
     */
    public function suggestions(array $contracts): array
    {
        $out = [];
        $seen = [];

        $add = function (string $id, string $requiredBy, ?string $fallback) use (&$out, &$seen): void {
            $key = $id . "\0" . $requiredBy;
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $out[] = ['id' => $id, 'requiredBy' => $requiredBy, 'fallback' => $fallback];
        };

        foreach ($this->input->versionManifests as $manifest) {
            $package = sprintf('%s@%s', $manifest->package, $manifest->version);
            foreach (ManifestFields::rawList($manifest->capabilities, 'suggests') as $entry) {
                $id = ManifestFields::entryId($entry);
                if ($id !== null) {
                    $add($id, $package, $this->entryFallback($entry));
                }
            }
        }

        foreach ($contracts as $contract) {
            foreach ($contract->suggestsCapabilities as $id) {
                $add($id, ManifestFields::contractLabel($contract), null);
            }
        }

        return $out;
    }

    /**
     * The declared fallback of a `suggests` entry: the `fallback` key of a structured record,
     * TRIMMED, with a blank value meaning none. Deliberately stricter than
     * {@see \Milpa\ValueObjects\Capability\CapabilitySuggestion::fromArray()}, which keeps the
     * string verbatim: the engine trims so a whitespace-only fallback can never surface as a blank
     * degradation path on a warning or in a message (the trim is pinned in the suite). A legacy
     * bare-FQCN string declares no fallback.
     */
    private function entryFallback(mixed $entry): ?string
    {
        if (!is_array($entry) || !isset($entry['fallback']) || !is_scalar($entry['fallback'])) {
            return null;
        }
        $fallback = trim((string) $entry['fallback']);

        return $fallback === '' ? null : $fallback;
    }

    /**
     * Collect the deprecations every version manifest declares, attributed to its package label.
     *
     * @return list<array{id: string, requiredBy: string}>
     */
    public function deprecations(): array
    {
        $out = [];
        $seen = [];
        foreach ($this->input->versionManifests as $manifest) {
            $package = sprintf('%s@%s', $manifest->package, $manifest->version);
            foreach ($manifest->deprecations as $entry) {
                $id = ManifestFields::entryId($entry);
                if ($id === null) {
                    continue;
                }
                $key = $id . "\0" . $package;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = ['id' => $id, 'requiredBy' => $package];
            }
        }

        return $out;
    }
}
