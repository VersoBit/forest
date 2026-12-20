<?php

namespace Forest\Uptime\Application\Probing;

use Forest\Uptime\Domain\Probing\ProbeResult;
use Forest\Uptime\Domain\Probing\ProbeTarget;

/**
 * Probes a target once. The runner retries; faked in tests of the runner.
 */
interface Prober
{
    public function probe(ProbeTarget $target): ProbeResult;
}
