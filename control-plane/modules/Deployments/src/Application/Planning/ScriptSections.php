<?php

namespace Forest\Deployments\Application\Planning;

use Forest\Sites\Contracts\DeployScriptSections;
use InvalidArgumentException;

/**
 * Splits a deploy script at its macro lines ($FOREST_FETCH, $FOREST_ACTIVATE, $FOREST_RESTART_PROCS):
 *
 *     <before_fetch>  $FOREST_FETCH  <before_activate>  $FOREST_ACTIVATE  <after_activate>  $FOREST_RESTART_PROCS  <after_restart>
 *
 * A missing $FOREST_FETCH means the release is fetched first; a missing $FOREST_ACTIVATE means it is
 * activated after the script; a missing $FOREST_RESTART_PROCS means processes restart right after
 * activation. Macros used inside other lines stay no-ops (the agent defines them as ':').
 */
final readonly class ScriptSections
{
    public function __construct(
        public string $beforeFetch,
        public string $beforeActivate,
        public string $afterActivate,
        public string $afterRestart,
    ) {}

    /**
     * @throws InvalidArgumentException when macros repeat or are out of order
     */
    public static function parse(string $script): self
    {
        $sections = DeployScriptSections::split($script);
        $render = fn (string $section) => ($meaningful = DeployScriptSections::meaningful($section)) === '' ? '' : $meaningful."\n";

        return new self(
            $render($sections['before_fetch']),
            $render($sections['before_activate']),
            $render($sections['after_activate']),
            $render($sections['after_restart']),
        );
    }
}
