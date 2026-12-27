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
use Milpa\Resolver\Contracts\ArchitectureResolver;
use Milpa\Resolver\Input\ResolutionInput;
use Milpa\Resolver\Manifest\ContractManifest;
use Milpa\Resolver\Manifest\HostProfile;
use Milpa\Resolver\Report\ResolutionReport;
use Milpa\Resolver\Report\ResolutionStatus;
use Milpa\Services\CapabilityMatcher;

/**
 * The engine — a pure function from a materialized {@see ResolutionInput} to a {@see ResolutionReport}.
 *
 * It runs the algorithm of spec §11 pasos 2-5: resolve required contracts against the implementations
 * declared by installed packages (semver-checked, legacy-aware), resolve required and suggested
 * capabilities against the available providers (constraint-checked, priority-ordered per spec §3.1,
 * honouring `oneOf` and detecting `exclusive` conflicts), resolve each active surface's requirements,
 * and classify the whole graph as
 * `valid`, `bootable_with_warnings`, `legacy_compatible`, or `blocked`. Error codes travel as plain
 * strings on the report entries; milpa/resolver's learnable-error catalog is layered on top of them.
 *
 * The report also ORDERS the boot: `loadOrder[]` is the topological sort of the version manifests
 * (Kahn's algorithm, absorbed from the legacy `Milpa\Plugin\ContractResolver`) over the exact-string
 * capability/contract ids they provide and require. A dependency cycle has no possible boot order —
 * nobody can go first — so it blocks as a learnable `conflicts[]` entry (`MILPA_DEPENDENCY_CYCLE`)
 * instead of throwing.
 *
 * Purity is a hard invariant: the engine reads only its input — no filesystem, no network, no clock,
 * no randomness — so the same input always yields a byte-identical report. Every report list is sorted
 * by a total key order for that determinism — except `loadOrder[]`, whose order is the payload itself
 * (still deterministic: a pure function of the input order).
 */
final class GraphResolver implements ArchitectureResolver
{
    private const CODE_CONTRACT_MISSING = 'MILPA_CONTRACT_MISSING';
    private const CODE_CONTRACT_VERSION_UNSUPPORTED = 'MILPA_CONTRACT_VERSION_UNSUPPORTED';
    private const CODE_CAPABILITY_MISSING = 'MILPA_CAPABILITY_MISSING';
    private const CODE_CAPABILITY_VERSION_UNSUPPORTED = 'MILPA_CAPABILITY_VERSION_UNSUPPORTED';
    private const CODE_LEGACY_CONTRACT_ACTIVE = 'MILPA_LEGACY_CONTRACT_ACTIVE';
    private const CODE_LEGACY_NOT_ALLOWED = 'MILPA_LEGACY_NOT_ALLOWED';
    private const CODE_DEPRECATED_CONTRACT_USED = 'MILPA_DEPRECATED_CONTRACT_USED';
    private const CODE_SUGGESTED_CAPABILITY_MISSING = 'MILPA_SUGGESTED_CAPABILITY_MISSING';

    /**
     * @param CapabilityMatcher $matcher The one identity-and-compatibility criterion. The engine used
     *                                   to carry its own —exact string equality on `id` alone— which
     *                                   made it disagree with the pre-boot check, the manifest
     *                                   validator and the inspector (`settlement-q-p17.md`).
     */
    public function __construct(private readonly CapabilityMatcher $matcher = new CapabilityMatcher())
    {
    }

    /**
     * Resolve the architecture described by the input into a report.
     */
    public function resolve(ResolutionInput $input): ResolutionReport
    {
        $host = $input->hostProfile;
        $metadata = [
            'hostProfile' => sprintf('%s@%s', $host->name, $host->version),
            'hostMetadata' => $host->metadata,
        ];
        $order = $this->independentOrder($input);
        if ($order !== null) {
            return new ResolutionReport(ResolutionStatus::Valid, loadOrder: $order, metadata: $metadata);
        }

        $declarations = new ResolutionDeclarations($input, $this->matcher);
        $providers = CapabilityProviders::fromInput($input, $this->matcher);

        // Only matched contracts contribute providers, requirements, suggestions and surfaces.
        $contracts = $this->resolveContracts($input, $declarations);
        $matched = $contracts['matched'];
        $providers = $providers->withContracts($matched);
        $capabilities = $this->resolveCapabilities($host, $providers, $declarations->capabilityRequirements($matched));
        [$suggested, $suggestionWarnings] = $this->resolveSuggestions($providers, $declarations->suggestions($matched));
        $cardinality = $providers->detectConflicts();
        [$surfaceMissing, $surfaceWarnings, $surfaceResolved] = (new SurfaceResolver())->resolve($input, $providers, $matched);
        [$loadOrder, $cycleConflicts] = (new PackageLoadOrder())->compute($input->versionManifests);

        $resolved = [...$contracts['resolved'], ...$capabilities['resolved'], ...$suggested, ...$surfaceResolved];
        $missing = [...$contracts['missing'], ...$capabilities['missing'], ...$surfaceMissing];
        $conflicts = [...$cardinality['conflicts'], ...$cycleConflicts];
        $legacy = [...$contracts['legacy'], ...$capabilities['legacy']];
        $migrationHints = [...$contracts['migrationHints'], ...$capabilities['migrationHints']];
        $learnLinks = $contracts['learnLinks'];
        $diagnostics = new ResolutionDiagnostics();
        $warnings = $diagnostics->applyAcceptedRisks(
            [
                ...$suggestionWarnings,
                ...$this->deprecationWarnings($declarations),
                ...$cardinality['warnings'],
                ...$surfaceWarnings,
            ],
            $host,
            $input->evaluatedAt,
        );

        // Deterministic ordering. loadOrder[] is deliberately EXEMPT: its order IS the payload — the
        // boot sequence the graph dictates — and it is already deterministic as a pure function of
        // the input order. Every other list is sorted by a total key order.
        $this->sortEntries($resolved, ['kind', 'id', 'requiredBy', 'providedBy']);
        $this->sortEntries($missing, ['kind', 'id', 'constraint', 'requiredBy']);
        $this->sortEntries($conflicts, ['id']);
        $this->sortEntries($warnings, ['kind', 'id', 'code', 'requiredBy']);
        $this->sortEntries($legacy, ['id', 'providedBy']);
        $this->sortEntries($migrationHints, ['id', 'from']);
        $this->sortEntries($learnLinks, ['id']);

        $status = $diagnostics->determineStatus($missing, $conflicts, $legacy, $warnings);
        $errors = $diagnostics->attachErrors($missing, $conflicts, $warnings, $legacy, $host, $capabilities['oneOfMissed']);

        return new ResolutionReport(
            status: $status,
            resolved: $resolved,
            loadOrder: $loadOrder,
            missing: $missing,
            conflicts: $conflicts,
            warnings: $warnings,
            legacy: $legacy,
            migrationHints: $migrationHints,
            learnLinks: $learnLinks,
            metadata: $metadata,
            errors: $errors,
        );
    }

    /**
     * With unique package names and no declarations, Kahn's initial FIFO is the entire
     * result. Any work, ambiguous identity or numeric PHP array key uses the full engine.
     *
     * @return list<array{name: string, version: string}>|null
     */
    private function independentOrder(ResolutionInput $input): ?array
    {
        $host = $input->hostProfile;
        if ($input->contractManifests !== [] || $input->capabilityProvisions !== [] || $input->capabilityRequirements !== []
            || $input->activeSurfaces !== [] || $input->environment !== [] || $host->requiredCapabilities !== []
            || $host->requiredContracts !== [] || $host->enabledSurfaces !== [] || $host->acceptedRisks !== []) {
            return null;
        }

        $order = [];
        $seen = [];
        foreach ($input->versionManifests as $manifest) {
            if ($manifest->contracts !== [] || $manifest->surfaces !== [] || $manifest->deprecations !== []
                || is_numeric($manifest->package) || isset($seen[$manifest->package])) {
                return null;
            }
            foreach ($manifest->capabilities as $items) {
                if ($items !== []) {
                    return null;
                }
            }
            $seen[$manifest->package] = true;
            $order[] = ['name' => $manifest->package, 'version' => $manifest->version];
        }

        return $order;
    }

    /**
     * Resolve required contracts and keep their matched manifests in declaration order.
     *
     * @return array{
     *     matched: list<ContractManifest>,
     *     resolved: list<array<string, mixed>>,
     *     missing: list<array<string, mixed>>,
     *     legacy: list<array<string, mixed>>,
     *     migrationHints: list<array<string, mixed>>,
     *     learnLinks: list<array<string, mixed>>
     * }
     */
    private function resolveContracts(ResolutionInput $input, ResolutionDeclarations $declarations): array
    {
        $host = $input->hostProfile;
        $matched = [];
        $resolved = [];
        $missing = [];
        $legacy = [];
        $migrationHints = [];
        $learnLinks = [];

        foreach ($declarations->contractRequirements() as $req) {
            $implementations = $declarations->contractCandidates($req['id']);
            $satisfying = array_values(array_filter(
                $implementations,
                fn (array $impl): bool => $this->matcher->contractIsCompatible($impl['version'], $req['constraint']),
            ));

            if ($satisfying === []) {
                $missing[] = [
                    'kind' => 'contract',
                    'id' => $req['id'],
                    'constraint' => $req['constraint'],
                    'level' => RequirementLevel::Required->value,
                    'requiredBy' => $req['requiredBy'],
                    'surface' => null,
                    'code' => $implementations === []
                        ? self::CODE_CONTRACT_MISSING
                        : self::CODE_CONTRACT_VERSION_UNSUPPORTED,
                    'reason' => $implementations === []
                        ? sprintf('No installed package implements the contract "%s".', $req['id'])
                        : sprintf(
                            'The contract "%s" is implemented, but no implementation satisfies the constraint "%s"%s.',
                            $req['id'],
                            $req['constraint'],
                            $this->undeclaredVersionNote($implementations),
                        ),
                ];

                continue;
            }

            $nonLegacy = array_values(array_filter($satisfying, static fn (array $impl): bool => !$impl['legacy']));
            $chosen = $nonLegacy !== [] ? $nonLegacy[0] : $satisfying[0];
            $viaLegacy = $chosen['legacy'];

            $resolved[] = [
                'kind' => 'contract',
                'id' => $req['id'],
                'constraint' => $req['constraint'],
                'level' => RequirementLevel::Required->value,
                'requiredBy' => $req['requiredBy'],
                'providedBy' => $chosen['package'],
                'via' => $viaLegacy ? 'legacy' : 'direct',
            ];

            if ($viaLegacy) {
                $permitted = $this->legacyPermitted($host, $req['id']);
                $legacy[] = [
                    'kind' => 'contract',
                    'id' => $req['id'],
                    'constraint' => $req['constraint'],
                    'code' => self::CODE_LEGACY_CONTRACT_ACTIVE,
                    'providedBy' => $chosen['package'],
                    'permitted' => $permitted,
                    'reason' => sprintf(
                        'Contract "%s" is satisfied by the legacy-shaped manifest "%s".',
                        $req['id'],
                        $chosen['package'],
                    ),
                ];
                if (!$permitted) {
                    $missing[] = $this->legacyNotAllowed('contract', $req['id'], $chosen['package'], $host);
                }
                $canonical = $this->canonicalContract($input->contractManifests, $req['id']);
                $migrationHints[] = [
                    'id' => $req['id'],
                    'from' => $chosen['version'],
                    'to' => $canonical?->version,
                    'migrationUrl' => $canonical?->migrationUrl,
                    'message' => sprintf(
                        'Contract "%s" runs through a legacy adapter; migrate it to the canonical contract shape.',
                        $req['id'],
                    ),
                ];
            }

            // Fold the resolved contract's manifest (if declared) into the downstream passes.
            foreach ($input->contractManifests as $contract) {
                if ($contract->id !== $req['id']) {
                    continue;
                }
                $matched[] = $contract;
                if ($contract->academyUrl !== null || $contract->migrationUrl !== null) {
                    $learnLinks[] = [
                        'id' => $contract->id,
                        'academy' => $contract->academyUrl,
                        'migration' => $contract->migrationUrl,
                    ];
                }
            }
        }

        return [
            'matched' => $matched,
            'resolved' => $resolved,
            'missing' => $missing,
            'legacy' => $legacy,
            'migrationHints' => $migrationHints,
            'learnLinks' => $learnLinks,
        ];
    }

    /**
     * Resolve mandatory capabilities and preserve exhausted alternatives for the error catalog.
     *
     * @param list<array{id: string, constraint: string, oneOf: list<string>, requiredBy: string}> $requirements
     *
     * @return array{
     *     resolved: list<array<string, mixed>>,
     *     missing: list<array<string, mixed>>,
     *     legacy: list<array<string, mixed>>,
     *     migrationHints: list<array<string, mixed>>,
     *     oneOfMissed: array<string, array{alternatives: list<string>, provided: list<string>}>
     * }
     */
    private function resolveCapabilities(HostProfile $host, CapabilityProviders $providers, array $requirements): array
    {
        $resolved = [];
        $missing = [];
        $legacy = [];
        $migrationHints = [];
        $oneOfMissed = [];

        foreach ($requirements as $req) {
            $candidates = $providers->candidates($req['id'], $req['oneOf']);
            $satisfying = array_values(array_filter(
                $candidates,
                fn (array $p): bool => $this->matcher->contractIsCompatible($p['version'], $req['constraint']),
            ));

            if ($satisfying === []) {
                if ($req['oneOf'] !== []) {
                    $providedIds = array_values(array_unique(array_column($candidates, 'id')));
                    sort($providedIds);
                    $oneOfMissed[$req['id'] . "\0" . $req['constraint'] . "\0" . $req['requiredBy']] = [
                        'alternatives' => $req['oneOf'],
                        'provided' => $providedIds,
                    ];
                }
                $missing[] = [
                    'kind' => 'capability',
                    'id' => $req['id'],
                    'constraint' => $req['constraint'],
                    'level' => RequirementLevel::Required->value,
                    'requiredBy' => $req['requiredBy'],
                    'surface' => null,
                    // A capability provided only OUT of the consumer's range is a capability-side
                    // version miss — its own code, no longer recycling the contract version code.
                    'code' => $candidates === []
                        ? self::CODE_CAPABILITY_MISSING
                        : self::CODE_CAPABILITY_VERSION_UNSUPPORTED,
                    'reason' => $candidates === []
                        ? sprintf('No active provider offers the capability "%s".', $req['id'])
                        : sprintf(
                            'Providers for "%s" exist, but none satisfies the constraint "%s"%s.',
                            $req['id'],
                            $req['constraint'],
                            $this->undeclaredVersionNote($candidates),
                        ),
                ];

                continue;
            }

            $chosen = $providers->pickProvider($satisfying);
            $via = $chosen['legacy'] ? 'legacy' : ($chosen['id'] === $req['id'] ? 'direct' : 'oneOf');

            $resolved[] = [
                'kind' => 'capability',
                'id' => $req['id'],
                'constraint' => $req['constraint'],
                'level' => RequirementLevel::Required->value,
                'requiredBy' => $req['requiredBy'],
                'providedBy' => $chosen['label'],
                'via' => $via,
            ];

            if ($chosen['legacy']) {
                $permitted = $this->legacyPermitted($host, $req['id']);
                $legacy[] = [
                    'kind' => 'capability',
                    'id' => $req['id'],
                    'constraint' => $req['constraint'],
                    'code' => self::CODE_LEGACY_CONTRACT_ACTIVE,
                    'providedBy' => $chosen['label'],
                    'permitted' => $permitted,
                    'reason' => sprintf('Capability "%s" is provided by a legacy-shaped manifest.', $req['id']),
                ];
                if (!$permitted) {
                    $missing[] = $this->legacyNotAllowed('capability', $req['id'], $chosen['label'], $host);
                }
                // A legacy capability teaches its own migration, exactly as a legacy contract does: one
                // hint per entry, targeting the canonical `capabilities.*` shape. Emitted whenever the
                // path is legacy-shaped (permitted or not), mirroring the contract branch — an
                // un-permitted path is still worth telling the reader how to get off legacy.
                $migrationHints[] = [
                    'id' => $req['id'],
                    'from' => $chosen['version'],
                    'to' => 'capabilities.*',
                    'migrationUrl' => null,
                    'message' => sprintf(
                        'Capability "%s" is provided by a legacy-shaped manifest; migrate it to the canonical capabilities.* shape.',
                        $req['id'],
                    ),
                ];
            }
        }

        return [
            'resolved' => $resolved,
            'missing' => $missing,
            'legacy' => $legacy,
            'migrationHints' => $migrationHints,
            'oneOfMissed' => $oneOfMissed,
        ];
    }

    /**
     * Resolve suggested capabilities and describe any fallback the caller will use.
     *
     * @param list<array{id: string, requiredBy: string, fallback: string|null}> $suggestions
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private function resolveSuggestions(CapabilityProviders $providers, array $suggestions): array
    {
        $resolved = [];
        $warnings = [];
        foreach ($suggestions as $sug) {
            $match = $providers->exact($sug['id']);
            if ($match !== []) {
                $chosen = $providers->pickProvider($match);
                $resolved[] = [
                    'kind' => 'capability',
                    'id' => $sug['id'],
                    'constraint' => '*',
                    'level' => RequirementLevel::Suggested->value,
                    'requiredBy' => $sug['requiredBy'],
                    'providedBy' => $chosen['label'],
                    'via' => $chosen['legacy'] ? 'legacy' : 'direct',
                ];

                continue;
            }

            // The degradation is visible: a suggestion record that declares `fallback` carries it on
            // the entry and names the path in the message; a legacy bare-FQCN suggestion has none.
            $warnings[] = [
                'kind' => 'suggested-capability',
                'id' => $sug['id'],
                'surface' => null,
                'code' => self::CODE_SUGGESTED_CAPABILITY_MISSING,
                'requiredBy' => $sug['requiredBy'],
                'fallback' => $sug['fallback'],
                'message' => $sug['fallback'] === null
                    ? sprintf('Suggested capability "%s" has no provider; its fallback path applies.', $sug['id'])
                    : sprintf(
                        'Suggested capability "%s" has no provider; its fallback path applies: degrades to "%s".',
                        $sug['id'],
                        $sug['fallback'],
                    ),
            ];
        }

        return [$resolved, $warnings];
    }

    /**
     * Keep a manifest's deprecations visible without blocking the graph.
     *
     * @return list<array<string, mixed>>
     */
    private function deprecationWarnings(ResolutionDeclarations $declarations): array
    {
        $warnings = [];
        foreach ($declarations->deprecations() as $deprecation) {
            $warnings[] = [
                'kind' => 'deprecation',
                'id' => $deprecation['id'],
                'surface' => null,
                'code' => self::CODE_DEPRECATED_CONTRACT_USED,
                'requiredBy' => $deprecation['requiredBy'],
                'fallback' => null,
                'message' => sprintf(
                    'Package "%s" declares "%s" as deprecated; migrate off it before it is removed.',
                    $deprecation['requiredBy'],
                    $deprecation['id'],
                ),
            ];
        }

        return $warnings;
    }

    private function legacyPermitted(HostProfile $host, string $contractId): bool
    {
        return in_array('*', $host->allowedLegacyContracts, true)
            || in_array($contractId, $host->allowedLegacyContracts, true);
    }

    /**
     * Build the blocking missing[] entry for a legacy path the host's `allowedLegacyContracts` does not
     * permit — the enforcement of §5's "*permitted* legacy adapter" clause. The same denial stays visible
     * in `legacy[]` as `permitted: false`; this entry is how it enters the status. It carries the frozen
     * missing[] key-set: a legacy allowance is a policy boundary, not a version mismatch, so `constraint`
     * and `surface` are null and the `reason` carries which contract/capability and why. The truth table
     * is untouched — an un-permitted legacy path is a missing requirement, so `missing !== [] → blocked`.
     *
     * @return array<string, mixed>
     */
    private function legacyNotAllowed(string $kind, string $id, string $providedBy, HostProfile $host): array
    {
        return [
            'kind' => 'legacy-contract',
            'id' => $id,
            'constraint' => null,
            'level' => RequirementLevel::Required->value,
            'requiredBy' => ManifestFields::hostLabel($host),
            'surface' => null,
            'code' => self::CODE_LEGACY_NOT_ALLOWED,
            'reason' => sprintf(
                'The %s "%s" resolves only through the legacy-shaped manifest "%s", which the host profile\'s allowedLegacyContracts does not permit.',
                $kind,
                $id,
                $providedBy,
            ),
        ];
    }

    /**
     * @param list<ContractManifest> $contractManifests
     */
    private function canonicalContract(array $contractManifests, string $contractId): ?ContractManifest
    {
        foreach ($contractManifests as $contract) {
            if ($contract->id === $contractId) {
                return $contract;
            }
        }

        return null;
    }

    /**
     * The clause a failure adds when the candidates that missed did so for declaring NO contract
     * version at all.
     *
     * Without it the message reads "none satisfies ^1.0", which invites looking for a version that
     * is too old or too new. The real state is that nobody declared one — a different problem with a
     * different fix, and the reason the `0.0.0` placeholder had to go.
     *
     * @param list<array{version: string|null, ...}> $candidates
     */
    private function undeclaredVersionNote(array $candidates): string
    {
        $undeclared = \count(array_filter($candidates, static fn (array $c): bool => $c['version'] === null));
        if ($undeclared === 0) {
            return '';
        }

        return $undeclared === \count($candidates)
            ? ' (none of them declares a contract version)'
            : sprintf(' (%d of them declares no contract version)', $undeclared);
    }

    /**
     * Sort a list of report entries in place by the given keys, using a total, deterministic order.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<string>               $keys
     */
    private function sortEntries(array &$entries, array $keys): void
    {
        usort($entries, function (array $a, array $b) use ($keys): int {
            foreach ($keys as $key) {
                $cmp = strcmp($this->scalarKey($a[$key] ?? null), $this->scalarKey($b[$key] ?? null));
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return 0;
        });
    }

    private function scalarKey(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return '';
    }
}
