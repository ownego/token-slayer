<?php

use App\Models\UsageMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schedule;

uses(RefreshDatabase::class);

/**
 * Store a ledger row last touched the given number of days ago.
 *
 * @param  string  $messageId  the API message id
 * @param  int  $daysAgo  how long ago the row was last raised
 */
function ledgerRowTouched(string $messageId, int $daysAgo): UsageMessage
{
    $row = UsageMessage::create([
        'user_id' => User::factory()->create()->id,
        'provider' => 'claude-code',
        'message_id' => $messageId,
    ]);

    UsageMessage::query()->whereKey($row->id)->update(['updated_at' => now()->subDays($daysAgo)]);

    return $row;
}

test('deletes ledger rows not raised within the retention window and keeps newer ones', function () {
    config(['token_slayer.usage_ledger.retention_days' => 30]);
    $old = ledgerRowTouched('msg_old', 31);
    $recent = ledgerRowTouched('msg_recent', 29);

    $this->artisan('usage-ledger:prune-messages')->assertSuccessful();

    expect(UsageMessage::find($old->id))->toBeNull()
        ->and(UsageMessage::find($recent->id))->not->toBeNull();
});

test('uses the configured retention', function () {
    config(['token_slayer.usage_ledger.retention_days' => 7]);
    $eightDays = ledgerRowTouched('msg_eight_days', 8);
    $sixDays = ledgerRowTouched('msg_six_days', 6);

    $this->artisan('usage-ledger:prune-messages')->assertSuccessful();

    expect(UsageMessage::find($eightDays->id))->toBeNull()
        ->and(UsageMessage::find($sixDays->id))->not->toBeNull();
});

test('reports the deleted count', function () {
    ledgerRowTouched('msg_a', 45);
    ledgerRowTouched('msg_b', 60);

    $this->artisan('usage-ledger:prune-messages')
        ->expectsOutputToContain('pruned 2 usage ledger rows')
        ->assertSuccessful();
});

test('is scheduled daily without overlap', function () {
    $event = collect(Schedule::events())->first(fn ($event): bool => str_contains($event->command, 'usage-ledger:prune-messages'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('15 4 * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
