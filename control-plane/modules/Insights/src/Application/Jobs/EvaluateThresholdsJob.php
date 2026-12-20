<?php

namespace Forest\Insights\Application\Jobs;

use Forest\Insights\Application\Actions\EvaluateThresholds;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class EvaluateThresholdsJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public function handle(EvaluateThresholds $evaluate): void
    {
        $evaluate();
    }
}
