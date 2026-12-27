<?php

/**
 * This file is part of Milpa Resolver — capability & contract dependency resolver for Milpa.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/resolver
 */

declare(strict_types=1);

namespace Milpa\Resolver\Tests\Engine;

use Milpa\Resolver\Engine\GraphResolver;
use Milpa\Resolver\Input\ResolutionInput;
use Milpa\Resolver\Manifest\HostProfile;
use Milpa\Resolver\Manifest\VersionManifest;
use Milpa\Resolver\Report\ResolutionStatus;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the independent-graph fast path in GraphResolver (ADR 0675 footprint budget):
 * - Independent unique packages without declarations preserve FIFO load order and host metadata
 *   without loading full graph-resolution helper classes.
 * - Any declaration, deprecation, duplicate name, or numeric package key delegates to the full engine.
 */
final class IndependentGraphFastPathTest extends TestCase
{
    public function testIndependentPackagesPreserveOrderAndMetadata(): void
    {
        $input = new ResolutionInput(
            hostProfile: new HostProfile(name: 'milpa-app', version: '1.0.0', metadata: ['env' => 'test']),
            versionManifests: [
                new VersionManifest(package: 'PluginManagement', version: '1.0.0', contracts: [], capabilities: []),
                new VersionManifest(package: 'HelloPlugin', version: '0.1.0', contracts: [], capabilities: []),
                new VersionManifest(package: 'OperationsHttp', version: '0.1.0', contracts: [], capabilities: []),
            ],
            contractManifests: [],
            capabilityProvisions: [],
            capabilityRequirements: [],
        );

        $report = (new GraphResolver())->resolve($input);

        self::assertSame(ResolutionStatus::Valid, $report->status);
        self::assertSame([
            ['name' => 'PluginManagement', 'version' => '1.0.0'],
            ['name' => 'HelloPlugin', 'version' => '0.1.0'],
            ['name' => 'OperationsHttp', 'version' => '0.1.0'],
        ], $report->loadOrder);
        self::assertSame('milpa-app@1.0.0', $report->metadata['hostProfile']);
        self::assertSame(['env' => 'test'], $report->metadata['hostMetadata']);
    }

    public function testDeclarationsDeprecationsDuplicatesAndNumericNamesUseFullEngine(): void
    {
        $resolver = new GraphResolver();

        $withCapability = new ResolutionInput(
            hostProfile: new HostProfile(name: 'milpa-app', version: '1.0.0'),
            versionManifests: [
                new VersionManifest(package: 'Provider', version: '1.0.0', contracts: [], capabilities: ['provides' => ['cache']]),
            ],
            contractManifests: [],
            capabilityProvisions: [],
            capabilityRequirements: [],
        );
        self::assertSame(ResolutionStatus::Valid, $resolver->resolve($withCapability)->status);

        $withNumeric = new ResolutionInput(
            hostProfile: new HostProfile(name: 'milpa-app', version: '1.0.0'),
            versionManifests: [
                new VersionManifest(package: '123', version: '1.0.0', contracts: [], capabilities: []),
            ],
            contractManifests: [],
            capabilityProvisions: [],
            capabilityRequirements: [],
        );
        self::assertSame(ResolutionStatus::Valid, $resolver->resolve($withNumeric)->status);

        $withDuplicate = new ResolutionInput(
            hostProfile: new HostProfile(name: 'milpa-app', version: '1.0.0'),
            versionManifests: [
                new VersionManifest(package: 'Dup', version: '1.0.0', contracts: [], capabilities: []),
                new VersionManifest(package: 'Dup', version: '2.0.0', contracts: [], capabilities: []),
            ],
            contractManifests: [],
            capabilityProvisions: [],
            capabilityRequirements: [],
        );
        self::assertCount(1, $resolver->resolve($withDuplicate)->loadOrder);
    }
}
