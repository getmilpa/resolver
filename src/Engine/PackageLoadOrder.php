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

use Milpa\Resolver\Manifest\VersionManifest;
use Milpa\ValueObjects\Capability\CapabilityProvision;

/**
 * Order installed packages and report the remaining cycle when the graph cannot be sorted.
 *
 * @internal
 */
final class PackageLoadOrder
{
    private const CODE_DEPENDENCY_CYCLE = 'MILPA_DEPENDENCY_CYCLE';

    /**
     * Compute the boot order of the version manifests — Kahn's algorithm absorbed from the legacy
     * `Milpa\Plugin\ContractResolver::getLoadOrder()`, its semantics replicated exactly over the
     * exact-string capability/contract ids the engine already matches:
     *
     *  - the id→provider map follows {@see CapabilityProviders::pickProvider()}'s winner where `priority` is in play: the
     *    highest-priority provider of an id is the edge source, so a dependent boots after the
     *    provider that actually satisfies it (the selection/ordering consistency invariant). On a
     *    priority TIE — including the no-priority case, where every provider sits at 0 — the LAST
     *    provider in input order silently wins as the edge source, byte-identical to the legacy
     *    behaviour (a duplicated non-exclusive provider, documented);
     *  - an edge provider→dependent exists only when a provider for the required id exists (a
     *    requirement nobody provides never bends the order — the miss already lives in missing[]);
     *  - a self-dependency is skipped;
     *  - the queue is seeded iterating the manifests in their GIVEN order and consumed FIFO, so
     *    packages with no edges between them boot in the exact order the host configured;
     *  - the leftover nodes of an unfinished sort are a dependency cycle: they are excluded from the
     *    order and reported as ONE blocking conflicts[] entry (`kind: dependency-cycle`) whose `id`
     *    joins the member names (lexicographic) with ' <-> ' and whose `providedBy` carries each
     *    member's name@version identity — the same frozen conflict key-set, no new keys.
     *
     * @param list<VersionManifest> $manifests
     *
     * @return array{0: list<array{name: string, version: string}>, 1: list<array<string, mixed>>}
     */
    public function compute(array $manifests): array
    {
        /** @var array<string, VersionManifest> $byName */
        $byName = [];
        foreach ($manifests as $manifest) {
            $byName[$manifest->package] = $manifest;
        }

        // id → providing package name. The highest declared priority takes the edge (the same winner
        // pickProvider() selects); on a tie — the no-priority case included, everything at 0 —
        // iterating in input order means the LAST provider wins, exactly as the legacy resolver did.
        /** @var array<string, string> $providerById */
        $providerById = [];
        /** @var array<string, int> $providerPriority */
        $providerPriority = [];
        foreach ($manifests as $manifest) {
            foreach ($this->providedIds($manifest) as ['id' => $id, 'priority' => $priority]) {
                if (isset($providerById[$id]) && $priority < $providerPriority[$id]) {
                    continue;
                }
                $providerById[$id] = $manifest->package;
                $providerPriority[$id] = $priority;
            }
        }

        /** @var array<string, list<string>> $graph */
        $graph = [];
        /** @var array<string, int> $inDegree */
        $inDegree = [];
        foreach ($byName as $name => $manifest) {
            $graph[$name] = [];
            $inDegree[$name] = 0;
        }

        foreach ($manifests as $manifest) {
            $name = $manifest->package;
            foreach ($this->requiredIds($manifest) as $id) {
                if (!isset($providerById[$id])) {
                    continue;
                }
                $dependsOn = $providerById[$id];
                if ($dependsOn === $name) {
                    continue;
                }
                $graph[$dependsOn][] = $name;
                ++$inDegree[$name];
            }
        }

        // Kahn: seed the queue in input order, consume FIFO.
        $queue = [];
        foreach ($inDegree as $name => $degree) {
            if ($degree === 0) {
                $queue[] = $name;
            }
        }

        $loadOrder = [];
        $sortedNames = [];
        while ($queue !== []) {
            $current = array_shift($queue);
            $sortedNames[$current] = true;
            $loadOrder[] = ['name' => $current, 'version' => $byName[$current]->version];
            foreach ($graph[$current] as $dependent) {
                --$inDegree[$dependent];
                if ($inDegree[$dependent] === 0) {
                    $queue[] = $dependent;
                }
            }
        }

        if (count($loadOrder) === count($byName)) {
            return [$loadOrder, []];
        }

        // Leftover nodes never reached in-degree zero: a dependency cycle (plus anything riding on
        // it). No boot order exists for them — nobody can go first.
        $members = array_values(array_diff(array_keys($byName), array_keys($sortedNames)));
        sort($members);
        $labels = array_map(static fn (string $name): string => sprintf('%s@%s', $name, $byName[$name]->version), $members);
        sort($labels);

        return [$loadOrder, [[
            'kind' => 'dependency-cycle',
            'id' => implode(' <-> ', $members),
            'code' => self::CODE_DEPENDENCY_CYCLE,
            'providedBy' => $labels,
            'reason' => sprintf(
                'The packages %s require each other in a cycle; no boot order exists — nobody can go first.',
                implode(', ', $members),
            ),
        ]]];
    }

    /**
     * The exact-string ids a manifest provides for the ordering pass — every `capabilities.provides`
     * capability id plus every `contracts.implements` contract id, the same ids, parsed the same
     * way, the resolution passes above match on — each paired with its declared `priority` (absent =
     * 0; a contract implementation carries none) so the edge map can follow the same winner
     * {@see pickProvider()} selects.
     *
     * @return list<array{id: string, priority: int}>
     */
    private function providedIds(VersionManifest $manifest): array
    {
        $ids = [];
        foreach (ManifestFields::rawList($manifest->capabilities, 'provides') as $entry) {
            if (!is_string($entry) && !is_array($entry)) {
                continue;
            }
            $provision = CapabilityProvision::parse($entry);
            $ids[] = ['id' => $provision->id, 'priority' => $provision->priority];
        }
        foreach (ManifestFields::rawList($manifest->contracts, 'implements') as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $ids[] = ['id' => ManifestFields::splitImplementation($entry)[0], 'priority' => 0];
        }

        return $ids;
    }

    /**
     * The exact-string ids a manifest requires for the ordering pass: every `capabilities.requires`
     * capability id plus every `contracts.requires` contract id (constraint stripped — version
     * satisfaction is the resolution passes' job; ordering only needs who depends on whom).
     *
     * @return list<string>
     */
    private function requiredIds(VersionManifest $manifest): array
    {
        $ids = [];
        foreach (ManifestFields::rawList($manifest->capabilities, 'requires') as $entry) {
            $id = ManifestFields::entryId($entry);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        foreach (ManifestFields::rawList($manifest->contracts, 'requires') as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $ids[] = ManifestFields::splitConstraint($entry)[0];
        }

        return $ids;
    }
}
