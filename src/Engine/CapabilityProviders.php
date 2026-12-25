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
use Milpa\Services\CapabilityMatcher;
use Milpa\ValueObjects\Capability\CapabilityProvision;

/**
 * Match providers and resolve priority and cardinality over the same immutable set.
 *
 * @phpstan-type Provider array{id: string, identities: list<string>, version: string|null, exclusive: bool|null, label: string, legacy: bool, priority: int}
 *
 * @internal
 */
final readonly class CapabilityProviders
{
    private const CODE_CAPABILITY_CONFLICT = 'MILPA_CAPABILITY_CONFLICT';
    private const CODE_CAPABILITY_CARDINALITY_UNDECLARED = 'MILPA_CAPABILITY_CARDINALITY_UNDECLARED';

    /** @param list<Provider> $providers */
    private function __construct(private array $providers, private CapabilityMatcher $matcher)
    {
    }

    /**
     * Build the provider set: the typed provisions plus every provider synthesised from a version
     * manifest's `capabilities.provides`, each tagged with whether its manifest is legacy-shaped and
     * carrying its declared `priority` (absent = 0) — the field {@see pickProvider()} orders by.
     *
     * Each provider carries the CANONICAL identities it offers — its `id` and its `interface`,
     * through {@see CapabilityMatcher} — because matching on `id` alone made this engine miss a
     * requirement written against the interface, and exact string comparison made `php:Acme\Thing`
     * and `Acme\Thing` two different capabilities (`settlement-q-p17.md`).
     */
    public static function fromInput(ResolutionInput $input, CapabilityMatcher $matcher): self
    {
        $providers = [];

        foreach ($input->capabilityProvisions as $provision) {
            $providers[] = self::provider($provision, $matcher);
        }

        foreach ($input->versionManifests as $manifest) {
            $legacy = ManifestFields::isLegacy($manifest);
            $package = sprintf('%s@%s', $manifest->package, $manifest->version);
            foreach (ManifestFields::rawList($manifest->capabilities, 'provides') as $entry) {
                if (!is_string($entry) && !is_array($entry)) {
                    continue;
                }
                $providers[] = self::provider(CapabilityProvision::parse($entry), $matcher, $package, $legacy);
            }
        }

        return new self(self::dedupeProviders($providers), $matcher);
    }

    /** @return Provider */
    private static function provider(
        CapabilityProvision $provision,
        CapabilityMatcher $matcher,
        ?string $package = null,
        bool $legacy = false,
    ): array {
        return [
            'id' => $provision->id,
            'identities' => $matcher->identitiesOffered(
                ['id' => $provision->id, 'interface' => $provision->interface],
            ),
            'version' => $provision->contractVersion,
            'exclusive' => $provision->exclusive,
            'label' => $provision->service ?? $package ?? sprintf('%s@%s', $provision->id, $provision->contractVersion ?? '?'),
            'legacy' => $legacy,
            'priority' => $provision->priority,
        ];
    }

    /**
     * Append providers contributed by resolved contracts, deduplicated within that group.
     *
     * @param list<ContractManifest> $contracts
     */
    public function withContracts(array $contracts): self
    {
        $providers = [];
        foreach ($contracts as $contract) {
            foreach ($contract->providesCapabilities as $capabilityId) {
                $providers[] = [
                    'id' => $capabilityId,
                    'identities' => $this->matcher->identitiesOffered($capabilityId),
                    'version' => $contract->version,
                    // A contract contributes capabilities without declaring cardinality.
                    'exclusive' => null,
                    'label' => ManifestFields::contractLabel($contract),
                    'legacy' => false,
                    'priority' => 0,
                ];
            }
        }

        return new self([...$this->providers, ...self::dedupeProviders($providers)], $this->matcher);
    }

    /**
     * @param list<Provider> $providers
     *
     * @return list<Provider>
     */
    private static function dedupeProviders(array $providers): array
    {
        $seen = [];
        $out = [];
        foreach ($providers as $provider) {
            $key = $provider['id'] . "\0" . $provider['version'] . "\0" . $provider['label'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $provider;
        }

        return $out;
    }

    /**
     * Find all candidates by canonical identity, including interfaces and alternatives.
     *
     * @param list<string> $oneOf
     *
     * @return list<Provider>
     */
    public function candidates(string $id, array $oneOf): array
    {
        $accepted = $this->matcher->identitiesAccepted(['id' => $id, 'oneOf' => $oneOf]);

        return array_values(array_filter(
            $this->providers,
            static fn (array $p): bool => array_intersect($p['identities'], $accepted) !== [],
        ));
    }

    /**
     * Suggestions and surfaces match only the literal capability id.
     *
     * @return list<Provider>
     */
    public function exact(string $id): array
    {
        return array_values(array_filter($this->providers, static fn (array $p): bool => $p['id'] === $id));
    }

    /**
     * Pick one provider from a set deterministically — spec §3.1's "priority resolves deterministic
     * ordering for multiple providers": the highest `priority` wins (absent = 0); a tie falls back to
     * the previous rule — non-legacy first, then the lexicographically first label. So a set with no
     * priorities in play resolves exactly as it did before priorities existed.
     *
     * @param non-empty-list<Provider> $candidates
     *
     * @return Provider
     */
    public function pickProvider(array $candidates): array
    {
        usort($candidates, static function (array $a, array $b): int {
            return [-$a['priority'], $a['legacy'] ? 1 : 0, $a['label']]
                <=> [-$b['priority'], $b['legacy'] ? 1 : 0, $b['label']];
        });

        return $candidates[0];
    }

    /**
     * Detect cardinality trouble for an id claimed by two or more distinct providers.
     *
     * Two outcomes, and the difference is who decided:
     *
     *  - at least one provider declares `exclusive: true` → CONFLICT, blocking. Priority never
     *    rescues it — exclusivity is a claim about the id, not a tie to break;
     *  - NOBODY declares `exclusive` at all → a WARNING, never a block. ADR-0037 measured that
     *    nothing in this framework decides the cardinality of a capability and refused to legislate
     *    who should; blocking here would take that decision, and staying silent would report a
     *    green that means "nobody asked" (ADR-0029).
     *
     * The old shape read `exclusive` as a boolean that defaulted TRUE for a rich record and FALSE
     * for a bare FQCN, so the same capability blocked or did not depending on how it was spelled.
     *
     * Exclusive conflicts: an id claimed by two or more distinct providers where at least one
     * marks the capability exclusive. Priority never rescues an exclusive conflict — exclusivity is a
     * claim about the id, not a tie for `pickProvider()` to break.
     *
     * @return array{conflicts: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    public function detectConflicts(): array
    {
        // Agrupado por IDENTIDAD CANÓNICA, no por la cadena escrita: dos proveedores de la misma
        // capacidad escrita `php:X` y `X` son dos proveedores de una, y agrupar por texto los daba
        // por capacidades distintas — o sea, no detectaba el conflicto.
        /** @var array<string, array{decided: bool, exclusive: bool, labels: list<string>}> $byId */
        $byId = [];
        /** @var array<string, string> $written */
        $written = [];
        foreach ($this->providers as $provider) {
            $id = $provider['identities'][0] ?? $provider['id'];
            if (!isset($byId[$id])) {
                $byId[$id] = ['decided' => false, 'exclusive' => false, 'labels' => []];
                $written[$id] = $provider['id'];
            }
            if ($provider['exclusive'] !== null) {
                $byId[$id]['decided'] = true;
                $byId[$id]['exclusive'] = $byId[$id]['exclusive'] || $provider['exclusive'];
            }
            if (!in_array($provider['label'], $byId[$id]['labels'], true)) {
                $byId[$id]['labels'][] = $provider['label'];
            }
        }

        $conflicts = [];
        $warnings = [];
        foreach ($byId as $id => $group) {
            if (count($group['labels']) < 2) {
                continue;
            }
            $labels = $group['labels'];
            sort($labels);
            $name = $written[$id];

            // Nadie declaró la cardinalidad y hay varios proveedores. NO se bloquea —decidir aquí
            // sería tomar la decisión que ADR-0037 dejó abierta a propósito— pero tampoco se calla:
            // un verde silencioso diría «esto está permitido» cuando significa «nadie lo decidió».
            if (!$group['decided']) {
                $warnings[] = [
                    'kind' => 'capability',
                    'id' => $name,
                    'surface' => null,
                    'code' => self::CODE_CAPABILITY_CARDINALITY_UNDECLARED,
                    'requiredBy' => implode(', ', $labels),
                    'fallback' => null,
                    'message' => sprintf(
                        'Capability "%s" has %d providers and none of them declares `exclusive`. '
                        . 'Whether that is allowed is undeclared, so the resolver picks one by priority.',
                        $name,
                        count($labels),
                    ),
                ];

                continue;
            }

            if (!$group['exclusive']) {
                continue;
            }

            $conflicts[] = [
                'kind' => 'capability',
                'id' => $name,
                'code' => self::CODE_CAPABILITY_CONFLICT,
                'providedBy' => $labels,
                'reason' => sprintf('Multiple providers claim the exclusive capability "%s".', $name),
            ];
        }

        return ['conflicts' => $conflicts, 'warnings' => $warnings];
    }
}
