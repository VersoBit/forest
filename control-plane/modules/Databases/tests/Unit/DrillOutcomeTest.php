<?php

use Forest\Databases\Contracts\DrillOutcome;
use Forest\Databases\Contracts\DrillStatus;

it('normalizes a passed outcome with checks and rto', function () {
    $outcome = DrillOutcome::fromAgent(true, null, [
        'status' => 'passed',
        'checks' => [
            ['name' => 'restore', 'passed' => true, 'detail' => 'ok'],
            ['name' => str_repeat('x', 100), 'passed' => true, 'detail' => str_repeat('y', 1500)],
        ],
        'download_ms' => 1500,
        'restore_ms' => 2600,
        'duration_ms' => 9000,
    ], hasDrillServer: true);

    expect($outcome->status)->toBe(DrillStatus::Passed)
        ->and($outcome->error)->toBeNull()
        ->and($outcome->reason)->toBeNull()
        ->and($outcome->durationMs)->toBe(9000)
        ->and($outcome->rtoEstimateSeconds)->toBe(5)
        ->and($outcome->checks)->toHaveCount(2)
        ->and($outcome->checks[0])->toBe(['name' => 'restore', 'passed' => true, 'detail' => 'ok'])
        ->and(mb_strlen($outcome->checks[1]['name']))->toBe(64)
        ->and(mb_strlen($outcome->checks[1]['detail']))->toBe(1000);
});

it('caps checks at twenty and drops non-array entries', function () {
    $checks = array_map(fn (int $i) => ['name' => "check {$i}", 'passed' => true], range(1, 25));

    $outcome = DrillOutcome::fromAgent(true, null, ['status' => 'passed', 'checks' => ['bad', ...$checks]], hasDrillServer: true);

    expect($outcome->checks)->toHaveCount(20);
});

it('uses the first failing check detail when available', function () {
    $outcome = DrillOutcome::fromAgent(true, null, ['status' => 'failed', 'checks' => [
        ['name' => 'restore', 'passed' => true],
        ['name' => 'row_counts', 'passed' => false, 'detail' => 'public.orders: 500 rows, 1000 when backed up'],
    ]], hasDrillServer: true);

    expect($outcome->status)->toBe(DrillStatus::Failed)
        ->and($outcome->error)->toBe('row_counts: public.orders: 500 rows, 1000 when backed up');
});

it('falls back to "A check failed." when a failed drill reports no failing check', function () {
    $outcome = DrillOutcome::fromAgent(true, null, ['status' => 'failed', 'checks' => [
        ['name' => 'restore', 'passed' => true],
    ]], hasDrillServer: true);

    expect($outcome->status)->toBe(DrillStatus::Failed)
        ->and($outcome->error)->toBe('A check failed.');
});

it('treats an agent failure as failed and preserves the agent error', function () {
    $outcome = DrillOutcome::fromAgent(false, 'docker: no space left', ['status' => 'passed'], hasDrillServer: true);

    expect($outcome->status)->toBe(DrillStatus::Failed)
        ->and($outcome->error)->toBe('docker: no space left')
        ->and($outcome->rtoEstimateSeconds)->toBeNull();
});

it('records skipped reasons with the drill server hint when none is set', function () {
    $outcome = DrillOutcome::fromAgent(true, null, ['status' => 'skipped', 'reason' => 'no room', 'checks' => []], hasDrillServer: false);

    expect($outcome->status)->toBe(DrillStatus::Skipped)
        ->and($outcome->reason)->toBe('no room Choose a drill server on the schedule to run drills elsewhere.')
        ->and($outcome->checks)->toBe([]);

    $withServer = DrillOutcome::fromAgent(true, null, ['status' => 'skipped', 'reason' => 'no room'], hasDrillServer: true);

    expect($withServer->reason)->toBe('no room');
});

it('fails when the agent reports no outcome', function () {
    $outcome = DrillOutcome::fromAgent(true, null, ['status' => 'pending'], hasDrillServer: true);

    expect($outcome->status)->toBe(DrillStatus::Failed)
        ->and($outcome->error)->toBe('The agent reported no drill outcome.');

    $missing = DrillOutcome::fromAgent(true, null, [], hasDrillServer: true);

    expect($missing->status)->toBe(DrillStatus::Failed)
        ->and($missing->error)->toBe('The agent reported no drill outcome.');
});
