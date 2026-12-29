<?php

use Forest\Kernel\Support\DueScheduleClaimer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

class DueScheduleClaimerTestItem extends Model
{
    protected $table = 'due_schedule_claimer_test_items';

    protected $primaryKey = 'id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['due_at' => 'datetime', 'claimed_at' => 'datetime'];
}

beforeEach(function () {
    Schema::dropIfExists('due_schedule_claimer_test_items');
    Schema::create('due_schedule_claimer_test_items', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->timestamp('due_at');
        $table->timestamp('claimed_at')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('due_schedule_claimer_test_items');
});

function due_item(string $id, string $name, DateTimeInterface $dueAt): DueScheduleClaimerTestItem
{
    return DueScheduleClaimerTestItem::query()->create([
        'id' => $id,
        'name' => $name,
        'due_at' => $dueAt,
    ]);
}

it('claims due rows with a compare-and-set and advances their timestamp', function () {
    $now = now();
    $due = due_item('01-due', 'due', $now->copy()->subMinute());
    $later = due_item('02-later', 'later', $now->copy()->addHour());

    $claimed = [];
    $failed = [];

    DueScheduleClaimer::claim(
        DueScheduleClaimerTestItem::query()->where('due_at', '<=', $now),
        'due_at',
        fn (DueScheduleClaimerTestItem $item): array => ['due_at' => $now->copy()->addDay(), 'claimed_at' => $now],
        function (DueScheduleClaimerTestItem $item) use (&$claimed): void {
            $claimed[] = $item->name;
        },
        function (DueScheduleClaimerTestItem $item, Throwable $e) use (&$failed): void {
            $failed[] = [$item->name, $e->getMessage()];
        },
    );

    expect($claimed)->toBe(['due'])
        ->and($failed)->toBe([])
        ->and($due->refresh()->claimed_at)->not->toBeNull()
        ->and($due->refresh()->due_at->timestamp)->toBe($now->copy()->addDay()->timestamp)
        ->and($later->refresh()->claimed_at)->toBeNull();

    $again = [];
    DueScheduleClaimer::claim(
        DueScheduleClaimerTestItem::query()->where('due_at', '<=', $now),
        'due_at',
        fn (DueScheduleClaimerTestItem $item): array => ['due_at' => $now->copy()->addDays(2)],
        function (DueScheduleClaimerTestItem $item) use (&$again): void {
            $again[] = $item->name;
        },
        fn () => null,
    );

    expect($again)->toBe([]);
});

it('claims every due row beyond one chunk using keyset pagination', function () {
    $now = now();
    $rows = [];

    for ($i = 0; $i < 205; $i++) {
        $rows[] = [
            'id' => sprintf('%03d', $i),
            'name' => "row {$i}",
            'due_at' => $now->copy()->subMinute(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 50) as $chunk) {
        DueScheduleClaimerTestItem::query()->insert($chunk);
    }

    $claimed = [];
    DueScheduleClaimer::claim(
        DueScheduleClaimerTestItem::query()->where('due_at', '<=', $now),
        'due_at',
        fn (DueScheduleClaimerTestItem $item): array => ['due_at' => $now->copy()->addHour(), 'claimed_at' => $now],
        function (DueScheduleClaimerTestItem $item) use (&$claimed): void {
            $claimed[] = $item->id;
        },
        fn () => null,
    );

    expect($claimed)->toHaveCount(205)
        ->and(DueScheduleClaimerTestItem::query()->whereNull('claimed_at')->count())->toBe(0);
});

it('reports a failed handler and still claims the remaining rows', function () {
    $now = now();
    due_item('01-bad', 'bad', $now->copy()->subMinute());
    due_item('02-good', 'good', $now->copy()->subMinute());

    $handled = [];
    $failed = [];

    DueScheduleClaimer::claim(
        DueScheduleClaimerTestItem::query()->where('due_at', '<=', $now),
        'due_at',
        fn (DueScheduleClaimerTestItem $item): array => ['due_at' => $now->copy()->addHour()],
        function (DueScheduleClaimerTestItem $item) use (&$handled): void {
            if ($item->name === 'bad') {
                throw new RuntimeException('boom');
            }

            $handled[] = $item->name;
        },
        function (DueScheduleClaimerTestItem $item, Throwable $e) use (&$failed): void {
            $failed[] = [$item->name, $e->getMessage()];
        },
    );

    expect($handled)->toBe(['good'])
        ->and($failed)->toBe([['bad', 'boom']]);
});
