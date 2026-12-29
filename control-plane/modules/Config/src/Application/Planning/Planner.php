<?php

namespace Forest\Config\Application\Planning;

use Forest\Config\Contracts\ApplyPhase;
use Forest\Config\Contracts\Change;
use Forest\Config\Contracts\ChangeOp;
use Forest\Config\Contracts\ChangeSet;
use Forest\Config\Contracts\ConfigScope;
use Forest\Config\Contracts\Pointer;
use Forest\Config\Contracts\Reconcilable;
use Forest\Sites\Contracts\Framework;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteRuntime;

/**
 * Plans a resolved file for one environment: every registered {@see Reconcilable::diff()} on its sections, then the
 * risky-change rules. Pure: nothing is written.
 */
final class Planner
{
    public function __construct(
        private readonly Reconcilers $reconcilers,
        private readonly RiskRules $risks,
        private readonly SiteDirectory $sites,
    ) {}

    /**
     * @param  array<string, mixed>  $resolved
     * @param  ?string  $onlyUnit  plan one unit only (a rollback restores one unit's config)
     */
    public function plan(ConfigScope $scope, array $resolved, ?string $onlyUnit = null): Plan
    {
        // A plan writes nothing: the reconcilers' many reads of the same sites are remembered for its length.
        return $this->sites->remembering(fn () => $this->planFresh($scope, $resolved, $onlyUnit));
    }

    /**
     * @param  array<string, mixed>  $resolved
     */
    private function planFresh(ConfigScope $scope, array $resolved, ?string $onlyUnit): Plan
    {
        $changes = new ChangeSet;
        $sections = $this->reconcilers->sections();
        $types = [];
        $withVolumes = [];

        foreach ((array) ($resolved['units'] ?? []) as $unit => $body) {
            $types[(string) $unit] = (string) ($body['type'] ?? '');

            // A new unit is created with the framework the file implies (a `laravel` block on a PHP runtime: what
            // `forest init` wrote before it wrote `framework`), and the plan shows it.
            if (is_array($body) && ! isset($body['framework']) && ! isset($scope->services[(string) $unit])
                && ($framework = Framework::declaredBy($body, SiteRuntime::tryFrom((string) ($body['runtime'] ?? '')))) !== null) {
                $resolved['units'][$unit]['framework'] = $framework->value;
            }
        }

        foreach ($this->reconcilers->all() as $reconciler) {
            $desired = $sections->prune($reconciler, $resolved);
            $current = $sections->prune($reconciler, self::withTypes($reconciler->current($scope)));

            foreach ((array) ($current['units'] ?? []) as $unit => $body) {
                $types[(string) $unit] ??= (string) ($body['type'] ?? 'app');
                $withVolumes[(string) $unit] = ($withVolumes[(string) $unit] ?? false) || ! empty($body['volumes']);
            }

            if ($onlyUnit !== null) {
                $desired = self::onlyUnit($desired, $onlyUnit);
                $current = self::onlyUnit($current, $onlyUnit);
            }

            $changes = $changes->merge($reconciler->diff($scope, $desired, $current));
        }

        $changes = $this->risks->flag($changes, $scope->production, $types, $withVolumes);
        $deploy = [];

        $phaseA = [];

        foreach ($this->reconcilers->forPhase(ApplyPhase::BeforeBuild) as $reconciler) {
            foreach ($reconciler->sections() as $section) {
                $phaseA[$section] = true;
            }
        }

        foreach ($changes->actionable() as $change) {
            if ($change->unit === null || ! isset($resolved['units'][$change->unit])) {
                continue;
            }

            // A removal deploys the unit when it changes what the release runs with (phase A: e.g. an unmounted
            // volume); removals applied with the release (phase B: workers, domains) don't need one.
            $removal = $change->op === ChangeOp::Delete || $change->op === ChangeOp::Detach;

            if (! $removal || ($change->path !== '/units/'.Pointer::escape($change->unit) && isset($phaseA[$change->section]))) {
                $deploy[$change->unit] = true;
            }
        }

        return new Plan($changes, array_keys($deploy));
    }

    /**
     * current() documents may leave out `type`; units default to app for section selection.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public static function withTypes(array $document): array
    {
        foreach ((array) ($document['units'] ?? []) as $unit => $body) {
            if (is_array($body) && ! isset($body['type'])) {
                $document['units'][$unit]['type'] = 'app';
            }
        }

        return $document;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private static function onlyUnit(array $document, string $unit): array
    {
        if (isset($document['units'])) {
            $document['units'] = array_key_exists($unit, $document['units']) ? [$unit => $document['units'][$unit]] : [];
        }

        return array_intersect_key($document, ['units' => true]);
    }

    /**
     * The changes of one unit.
     */
    public static function forUnit(ChangeSet $changes, string $unit): ChangeSet
    {
        return new ChangeSet(array_values(array_filter($changes->changes, fn (Change $c) => $c->unit === $unit)));
    }
}
