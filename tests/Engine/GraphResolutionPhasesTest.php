<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/resolver
 */

declare(strict_types=1);

namespace Milpa\Resolver\Tests\Engine;

use Milpa\Resolver\Engine\CapabilityProviders;
use Milpa\Resolver\Engine\ManifestFields;
use Milpa\Resolver\Engine\PackageLoadOrder;
use Milpa\Resolver\Engine\ResolutionDeclarations;
use Milpa\Resolver\Engine\ResolutionDiagnostics;
use Milpa\Resolver\Engine\SurfaceResolver;
use Milpa\Resolver\Input\ResolutionInput;
use Milpa\Resolver\Manifest\AcceptedRisk;
use Milpa\Resolver\Manifest\ContractManifest;
use Milpa\Resolver\Manifest\HostProfile;
use Milpa\Resolver\Manifest\VersionManifest;
use Milpa\Resolver\Report\ResolutionStatus;
use Milpa\Services\CapabilityMatcher;
use Milpa\ValueObjects\Capability\CapabilityProvision;
use Milpa\ValueObjects\Capability\CapabilityRequirement;
use PHPUnit\Framework\TestCase;

/**
 * Exercise the boundaries between the graph passes without going through the report facade.
 */
final class GraphResolutionPhasesTest extends TestCase
{
    public function testBareAndBlankVersionsKeepTheDistinctionBetweenAConstraintAndAnImplementation(): void
    {
        foreach ([' storage ', ' storage @  '] as $entry) {
            self::assertSame(['storage', '*'], ManifestFields::splitConstraint($entry));
            self::assertSame(['storage', null], ManifestFields::splitImplementation($entry));
        }
        self::assertSame('42', ManifestFields::entryId(['id' => 42]));
        self::assertNull(ManifestFields::entryId(['id' => []]));
        self::assertSame([], ManifestFields::rawList(['requires' => false], 'requires'));
        self::assertSame(['A'], ManifestFields::rawList(['requires' => [3 => 'A']], 'requires'));
    }

    public function testDeclarationsKeepTheFirstOwnerAndDeduplicateWithinEachOrigin(): void
    {
        $manifest = new VersionManifest('app', '1.0.0', [
            'requires' => ['store@*', 'store'],
            'implements' => ['php:Cache'],
        ], [
            'requires' => [['id' => 'db']],
            'suggests' => [['id' => 'log', 'fallback' => ' file '], 'log'],
        ], deprecations: ['old', 'old']);
        $input = new ResolutionInput(
            new HostProfile('api', '1', requiredContracts: ['store']),
            [$manifest, new VersionManifest('other', '2.0.0', [], ['requires' => ['db']])],
            [],
            [],
            [new CapabilityRequirement('db', 'Database', oneOf: ['file'])],
        );
        $declarations = new ResolutionDeclarations($input, new CapabilityMatcher());
        $contract = new ContractManifest('store', '1.0', requiresCapabilities: ['db'], suggestsCapabilities: ['log']);

        self::assertSame(['hostProfile:api@1', 'app@1.0.0'], array_column($declarations->contractRequirements(), 'requiredBy'));
        self::assertSame(['app@1.0.0'], array_column($declarations->contractCandidates('Cache'), 'package'));
        $requirements = $declarations->capabilityRequirements([$contract, $contract]);
        self::assertSame(['app@1.0.0', 'contract:store@1.0'], array_column($requirements, 'requiredBy'));
        self::assertSame([['file'], []], array_column($requirements, 'oneOf'));
        self::assertSame(['file', null], array_column($declarations->suggestions([$contract]), 'fallback'));
        self::assertSame([['id' => 'old', 'requiredBy' => 'app@1.0.0']], $declarations->deprecations());
    }

    public function testProviderPriorityDoesNotHideExclusiveConflictsOrChangeTheInputSet(): void
    {
        $input = new ResolutionInput(new HostProfile('api', '1'), [], [], [
            new CapabilityProvision('php:Db', 'Store', '1.0.0', 'secondary', exclusive: true),
            new CapabilityProvision('Db', 'Store', '1.0.0', 'primary', priority: 2),
        ], []);
        $initial = CapabilityProviders::fromInput($input, new CapabilityMatcher());
        $contract = new ContractManifest('store', '1.0', providesCapabilities: ['log']);
        $providers = $initial->withContracts([$contract, $contract]);
        self::assertSame([], $initial->exact('log'));
        self::assertCount(1, $providers->exact('log'));
        self::assertCount(1, $providers->exact('Db'));
        $candidates = $providers->candidates('missing', ['Store']);
        self::assertCount(2, $candidates);
        self::assertSame('primary', $providers->pickProvider($candidates)['label']);
        self::assertSame(['primary', 'secondary'], $providers->detectConflicts()['conflicts'][0]['providedBy']);
    }

    public function testLoadOrderRetainsTheIndependentPrefixOfACycle(): void
    {
        [$order, $conflicts] = (new PackageLoadOrder())->compute([
            new VersionManifest('b', '1.0.0', ['implements' => ['B@1.2.0']], ['requires' => ['A']]),
            new VersionManifest('c', '1.0.0', [], []),
            new VersionManifest('a', '1.0.0', ['requires' => ['B@^1']], ['provides' => ['A']]),
        ]);
        self::assertSame([['name' => 'c', 'version' => '1.0.0']], $order);
        self::assertSame(['MILPA_DEPENDENCY_CYCLE'], array_column($conflicts, 'code'));
        self::assertSame(['a@1.0.0', 'b@1.0.0'], $conflicts[0]['providedBy']);
    }

    public function testSurfacesRequireLiteralIdsAndAttributeInactiveNeedsToTheirContract(): void
    {
        $input = new ResolutionInput(
            new HostProfile('api', '1', enabledSurfaces: ['web']),
            [],
            [],
            [new CapabilityProvision('db', 'Store', '1.0.0')],
            [],
            ['web', 'cli'],
            ['surfaces' => [['surface' => 'web', 'requires' => ['Store']]]],
        );
        [$missing, $warnings, $resolved] = (new SurfaceResolver())->resolve(
            $input,
            CapabilityProviders::fromInput($input, new CapabilityMatcher()),
            [new ContractManifest('store', '1.0', surfaceRequirements: ['cli', 'worker'])],
        );
        self::assertSame(['Store'], array_column($missing, 'id'));
        self::assertSame(['worker'], array_column($warnings, 'id'));
        self::assertSame('contract:store@1.0', $warnings[0]['requiredBy']);
        self::assertSame(['cli'], array_column($resolved, 'id'));
    }

    public function testExpiryWithoutAClockAddsOneDiagnosticPerCodeAndKeepsTheOriginalWarnings(): void
    {
        $diagnostics = new ResolutionDiagnostics();
        $code = 'MILPA_SUGGESTED_CAPABILITY_MISSING';
        $host = new HostProfile('api', '1', acceptedRisks: [new AcceptedRisk($code, 'optional', '2026-07-01')]);
        $warning = [
            'kind' => 'suggested-capability', 'id' => 'log', 'surface' => null,
            'code' => $code, 'requiredBy' => 'app', 'fallback' => null, 'message' => 'Missing',
        ];
        $warnings = $diagnostics->applyAcceptedRisks([$warning, $warning], $host, null);
        self::assertSame([true, true, false], array_column($warnings, 'accepted'));
        self::assertSame('MILPA_RISK_EXPIRY_UNEVALUATED', $warnings[2]['code']);
        self::assertSame(ResolutionStatus::BootableWithWarnings, $diagnostics->determineStatus([], [], [], $warnings));
        $onExpiry = $diagnostics->applyAcceptedRisks([$warning], $host, '2026-07-01');
        self::assertSame(ResolutionStatus::Valid, $diagnostics->determineStatus([], [], [], $onExpiry));
    }

    public function testMissContextIsKeyedByConsumerAndDoesNotChangeTheFrozenEntry(): void
    {
        $missing = [
            'kind' => 'capability', 'id' => 'log', 'constraint' => '^1',
            'requiredBy' => 'api', 'code' => 'MILPA_CAPABILITY_VERSION_UNSUPPORTED',
        ];
        $errors = (new ResolutionDiagnostics())->attachErrors(
            [$missing, [...$missing, 'requiredBy' => 'worker']],
            [],
            [],
            [],
            new HostProfile('app', '1'),
            ["log\0^1\0api" => ['alternatives' => ['file'], 'provided' => ['file']]],
        );
        self::assertSame(['file'], $errors[0]->context['oneOf']);
        self::assertSame(['file'], $errors[0]->context['providedBy']);
        self::assertArrayNotHasKey('oneOf', $errors[1]->context);
        self::assertArrayNotHasKey('providedBy', $errors[1]->context);
    }

    public function testAnUnnamedSurfaceIsIgnoredAndAnUncodedWarningCannotInheritAcceptance(): void
    {
        $host = new HostProfile('api', '1', acceptedRisks: [new AcceptedRisk('HTTP_SURFACE_WARNING', 'reviewed')]);
        $input = new ResolutionInput($host, [], [], [], [], ['web'], [
            'surfaces' => [
                false,
                ['surface' => '', 'requires' => ['unknown']],
                ['surface' => 'web', 'warnings' => [['code' => '', 'message' => 'Unclassified']]],
            ],
        ]);
        [$missing, $warnings, $resolved] = (new SurfaceResolver())->resolve(
            $input,
            CapabilityProviders::fromInput($input, new CapabilityMatcher()),
            [],
        );
        self::assertSame([], $missing);
        self::assertSame(['web'], array_column($resolved, 'id'));
        $checked = (new ResolutionDiagnostics())->applyAcceptedRisks($warnings, $host, null);
        self::assertCount(1, $checked);
        self::assertSame('Unclassified', $checked[0]['message']);
        self::assertFalse($checked[0]['accepted']);
        self::assertNull($checked[0]['acceptedReason']);
    }
}
