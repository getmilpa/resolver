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

use Milpa\Resolver\Manifest\HostProfile;
use Milpa\Resolver\Report\ErrorCatalog;
use Milpa\Resolver\Report\LearnableArchitectureError;
use Milpa\Resolver\Report\ResolutionStatus;

/**
 * Evaluate accepted risks, classify a graph and build its catalog errors from the report entries.
 *
 * @internal
 */
final class ResolutionDiagnostics
{
    private const CODE_RISK_EXPIRY_UNEVALUATED = 'MILPA_RISK_EXPIRY_UNEVALUATED';

    /**
     * Fold the host's accepted risks into the warnings. Every warning gains three fields — `accepted`,
     * `acceptedReason`, `acceptanceExpired` — evaluated against the caller's clock (spec: acceptance is
     * never anonymous, and a lapsed acceptance re-degrades). An accepted risk whose expiry could not be
     * checked (no `evaluatedAt`) keeps applying, but the oversight is surfaced as its own visible,
     * unaccepted MILPA_RISK_EXPIRY_UNEVALUATED warning — the omission is never silent.
     *
     * @param list<array<string, mixed>> $warnings
     *
     * @return list<array<string, mixed>>
     */
    public function applyAcceptedRisks(array $warnings, HostProfile $host, ?string $evaluatedAt): array
    {
        $out = [];
        /** @var array<string, true> $unevaluated */
        $unevaluated = [];

        foreach ($warnings as $warning) {
            $code = is_string($warning['code'] ?? null) ? $warning['code'] : '';
            $verdict = $this->acceptanceFor($host, $code, $evaluatedAt);
            if ($verdict['unevaluated']) {
                $unevaluated[$code] = true;
            }
            $out[] = [
                'kind' => $warning['kind'],
                'id' => $warning['id'],
                'surface' => $warning['surface'],
                'code' => $warning['code'],
                'requiredBy' => $warning['requiredBy'],
                'fallback' => $warning['fallback'],
                'accepted' => $verdict['accepted'],
                'acceptedReason' => $verdict['reason'],
                'acceptanceExpired' => $verdict['expired'],
                'message' => $warning['message'],
            ];
        }

        // One meta-warning per accepted-risk code whose expiry the caller gave no clock to evaluate.
        foreach (array_keys($unevaluated) as $code) {
            $out[] = [
                'kind' => 'risk-expiry',
                'id' => $code,
                'surface' => null,
                'code' => self::CODE_RISK_EXPIRY_UNEVALUATED,
                'requiredBy' => ManifestFields::hostLabel($host),
                'fallback' => null,
                'accepted' => false,
                'acceptedReason' => null,
                'acceptanceExpired' => false,
                'message' => sprintf(
                    'The accepted risk "%s" declares an expiry, but the resolution ran without an evaluatedAt clock; pass evaluatedAt or drop the expiry.',
                    $code,
                ),
            ];
        }

        return $out;
    }

    /**
     * Evaluate whether the host accepts a warning `code`, and how, against the caller's clock: an
     * accepted risk with no expiry applies; one whose expiry is unreached applies; one whose expiry has
     * passed is void (and re-degrades); one with an expiry but no clock applies but is flagged as
     * unevaluated. The clock comparison is a pure function of two ISO-8601 input strings.
     *
     * @return array{accepted: bool, reason: string|null, expired: bool, unevaluated: bool}
     */
    private function acceptanceFor(HostProfile $host, string $code, ?string $evaluatedAt): array
    {
        $none = ['accepted' => false, 'reason' => null, 'expired' => false, 'unevaluated' => false];
        if ($code === '') {
            return $none;
        }

        $risk = null;
        foreach ($host->acceptedRisks as $candidate) {
            if ($candidate->code === $code) {
                $risk = $candidate;

                break;
            }
        }
        if ($risk === null) {
            return $none;
        }

        if ($risk->expires === null) {
            return ['accepted' => true, 'reason' => $risk->reason, 'expired' => false, 'unevaluated' => false];
        }

        if ($evaluatedAt === null || $evaluatedAt === '') {
            return ['accepted' => true, 'reason' => $risk->reason, 'expired' => false, 'unevaluated' => true];
        }

        if ($this->clockIsAfter($evaluatedAt, $risk->expires)) {
            return ['accepted' => false, 'reason' => $risk->reason, 'expired' => true, 'unevaluated' => false];
        }

        return ['accepted' => true, 'reason' => $risk->reason, 'expired' => false, 'unevaluated' => false];
    }

    /**
     * Whether the caller's clock is strictly after the expiry, comparing both in UTC so the verdict is
     * independent of the host's default timezone — a deterministic comparison of two input strings, not
     * an ambient clock read.
     */
    private function clockIsAfter(string $evaluatedAt, string $expires): bool
    {
        $utc = new \DateTimeZone('UTC');

        return new \DateTimeImmutable($evaluatedAt, $utc) > new \DateTimeImmutable($expires, $utc);
    }

    /**
     * Classify the graph (spec §11 paso 5): a missing required item or a conflict blocks; otherwise a
     * legacy dependency in use degrades to legacy-compatible; otherwise an unaccepted warning degrades
     * to bootable-with-warnings; otherwise the graph is valid.
     *
     * @param list<array<string, mixed>> $missing
     * @param list<array<string, mixed>> $conflicts
     * @param list<array<string, mixed>> $legacy
     * @param list<array<string, mixed>> $warnings
     */
    public function determineStatus(array $missing, array $conflicts, array $legacy, array $warnings): ResolutionStatus
    {
        if ($missing !== [] || $conflicts !== []) {
            return ResolutionStatus::Blocked;
        }

        if ($legacy !== []) {
            return ResolutionStatus::LegacyCompatible;
        }

        foreach ($warnings as $warning) {
            if (($warning['accepted'] ?? false) !== true) {
                return ResolutionStatus::BootableWithWarnings;
            }
        }

        return ResolutionStatus::Valid;
    }

    /**
     * Build the learnable errors for the report's agent shape: one per blocking missing/conflict entry,
     * one per catalog-coded warning, and one per PERMITTED legacy path. Warnings whose code has no
     * catalog entry (e.g. an ad-hoc surface warning) get none — attaching a lesson-less error would be a
     * "dead error" (anti-pattern 4).
     *
     * The legacy attachment is scoped to PERMITTED entries. A permitted legacy path degrades to
     * legacy_compatible and is genuinely active, so its `MILPA_LEGACY_CONTRACT_ACTIVE` lesson ("allowed,
     * but never silent") belongs in errors[]. An un-permitted legacy path is BLOCKED, not active: it
     * already teaches through its `missing[]` twin (`MILPA_LEGACY_NOT_ALLOWED`), so re-attaching an
     * "active" lesson would be both a duplicate for the same underlying entry and a contradiction.
     *
     * @param list<array<string, mixed>>                                               $missing
     * @param list<array<string, mixed>>                                               $conflicts
     * @param list<array<string, mixed>>                                               $warnings
     * @param list<array<string, mixed>>                                               $legacy
     * @param array<string, array{alternatives: list<string>, provided: list<string>}> $oneOfMissed
     *
     * @return list<LearnableArchitectureError>
     */
    public function attachErrors(array $missing, array $conflicts, array $warnings, array $legacy, HostProfile $host, array $oneOfMissed): array
    {
        $hostLabel = sprintf('%s@%s', $host->name, $host->version);
        $permittedLegacy = array_values(array_filter(
            $legacy,
            static fn (array $entry): bool => ($entry['permitted'] ?? false) === true,
        ));

        $errors = [];
        foreach ([...$missing, ...$conflicts, ...$warnings, ...$permittedLegacy] as $entry) {
            $code = is_string($entry['code'] ?? null) ? $entry['code'] : '';
            if (!ErrorCatalog::has($code)) {
                continue;
            }
            $errors[] = ErrorCatalog::for($code, $this->errorContext($entry, $hostLabel, $oneOfMissed));
        }

        return $errors;
    }

    /**
     * The context handed to the catalog for a report entry: its identifying fields in a FIXED key
     * order — `id`, `constraint`, `oneOf`, `surface`, `requiredBy`, `providedBy`, `fallback`,
     * `hostProfile` — enough for the catalog to template the message and derive actions. A key with
     * nothing to say is omitted, never null: `oneOf` joins only for a missed CAPABILITY requirement
     * that declared alternatives (looked up by the requirement's identity — id/constraint/requiredBy
     * — so the frozen missing[] entry shape never carries it), and `fallback` only rides on a
     * suggested-capability warning whose record declared one. The order is deliberate and stable:
     * the requirement identity first (id, constraint, and the oneOf alternatives that widen it),
     * then where (surface), then the two parties (requiredBy, providedBy), then the degradation
     * path, and the host label last. `providedBy` carries the entry's own value when it has one
     * (a conflict's candidate list, a legacy path's provider); for a version-missed oneOf
     * requirement — where the entry carries none — it names the candidate ids that exist only OUT
     * of the consumer's range, so the error can say WHICH candidate fell out instead of implying
     * the primary id "is provided".
     *
     * @param array<string, mixed>                                                     $entry
     * @param array<string, array{alternatives: list<string>, provided: list<string>}> $oneOfMissed
     *
     * @return array<string, mixed>
     */
    private function errorContext(array $entry, string $hostLabel, array $oneOfMissed): array
    {
        $context = [];
        foreach (['id', 'constraint'] as $key) {
            if (array_key_exists($key, $entry) && $entry[$key] !== null) {
                $context[$key] = $entry[$key];
            }
        }

        $miss = null;
        if (($entry['kind'] ?? null) === 'capability'
            && is_string($entry['id'] ?? null)
            && is_string($entry['constraint'] ?? null)
            && is_string($entry['requiredBy'] ?? null)
        ) {
            $miss = $oneOfMissed[$entry['id'] . "\0" . $entry['constraint'] . "\0" . $entry['requiredBy']] ?? null;
        }
        if ($miss !== null) {
            $context['oneOf'] = $miss['alternatives'];
        }

        foreach (['surface', 'requiredBy'] as $key) {
            if (array_key_exists($key, $entry) && $entry[$key] !== null) {
                $context[$key] = $entry[$key];
            }
        }

        if (array_key_exists('providedBy', $entry) && $entry['providedBy'] !== null) {
            $context['providedBy'] = $entry['providedBy'];
        } elseif ($miss !== null && $miss['provided'] !== []) {
            $context['providedBy'] = $miss['provided'];
        }

        if (array_key_exists('fallback', $entry) && $entry['fallback'] !== null) {
            $context['fallback'] = $entry['fallback'];
        }
        $context['hostProfile'] = $hostLabel;

        return $context;
    }
}
