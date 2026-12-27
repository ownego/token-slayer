<?php

use App\Models\UsageMessage;
use App\Models\User;
use App\Services\Events\ModelUsageParser;
use App\Services\Events\UsageLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->ledger = new UsageLedgerService(new ModelUsageParser);
});

/**
 * One hook message entry, with usage the way the hook sends it.
 *
 * @param  string  $id  the API message id
 * @param  int  $out  output tokens
 * @param  array<string, mixed>  $extra  fields that replace the defaults
 * @return array<string, mixed>
 */
function usageMessage(string $id, int $out, array $extra = []): array
{
    return ['id' => $id, 'model' => 'claude-sonnet-5-5', 'out' => $out, 'in' => 0, 'cc' => 0, 'cr' => 0, ...$extra];
}

it('counts every message the first time it is sent', function () {
    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 3581), usageMessage('msg_b', 954)]);

    expect($usage->tokens)->toBe(4535)
        ->and(UsageMessage::count())->toBe(2);
});

it('counts nothing for messages it has already counted', function () {
    $messages = [usageMessage('msg_a', 3581), usageMessage('msg_b', 954)];
    $this->ledger->record($this->user, 'claude-code', $messages);

    $usage = $this->ledger->record($this->user, 'claude-code', $messages);

    expect($usage->tokens)->toBe(0)
        ->and($usage->modelTokens)->toBe([]);
});

it('counts only the new message when earlier ones are sent again', function () {
    $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 3581), usageMessage('msg_b', 954)]);

    $usage = $this->ledger->record($this->user, 'claude-code', [
        usageMessage('msg_a', 3581),
        usageMessage('msg_b', 954),
        usageMessage('msg_c', 1082),
    ]);

    expect($usage->tokens)->toBe(1082);
});

it('counts only the growth of a message that was first seen half written', function () {
    $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 3)]);

    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 619)]);

    expect($usage->tokens)->toBe(616)
        ->and(UsageMessage::firstOrFail()->output_tokens)->toBe(619);
});

it('never lowers what it has counted when a smaller number arrives later', function () {
    $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 619)]);

    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 3)]);

    expect($usage->tokens)->toBe(0)
        ->and(UsageMessage::firstOrFail()->output_tokens)->toBe(619);
});

it('counts a message id once per user and once per provider', function () {
    $other = User::factory()->create();
    $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 100)]);

    $otherUser = $this->ledger->record($other, 'claude-code', [usageMessage('msg_a', 100)]);
    $otherProvider = $this->ledger->record($this->user, 'codex', [usageMessage('msg_a', 100)]);

    expect($otherUser->tokens)->toBe(100)
        ->and($otherProvider->tokens)->toBe(100);
});

it('counts a message repeated inside one payload once, at its largest', function () {
    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 3), usageMessage('msg_a', 619)]);

    expect($usage->tokens)->toBe(619);
});

it('splits the increase by model and adds the input and cache counts', function () {
    $usage = $this->ledger->record($this->user, 'claude-code', [
        usageMessage('msg_a', 500, ['in' => 10, 'cc' => 200, 'cr' => 3000]),
        usageMessage('msg_b', 40, ['model' => 'claude-haiku-5-5', 'in' => 2, 'cr' => 100]),
    ]);

    expect($usage->modelTokens)->toBe(['claude-sonnet-5-5' => 500, 'claude-haiku-5-5' => 40])
        ->and($usage->inputTokens)->toBe(12)
        ->and($usage->cacheCreationInputTokens)->toBe(200)
        ->and($usage->cacheReadInputTokens)->toBe(3100);
});

it('counts the growth of input and cache tokens too', function () {
    $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 5, ['cr' => 100])]);

    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 5, ['cr' => 900])]);

    expect($usage->tokens)->toBe(0)
        ->and($usage->cacheReadInputTokens)->toBe(800);
});

it('ignores entries it cannot trust and still counts the good ones', function (mixed $bad) {
    $usage = $this->ledger->record($this->user, 'claude-code', [$bad, usageMessage('msg_ok', 7)]);

    expect($usage->tokens)->toBe(7)
        ->and(UsageMessage::count())->toBe(1);
})->with([
    'not an array' => ['text'],
    'no id' => [['model' => 'claude-sonnet-5-5', 'out' => 5]],
    'blank id' => [usageMessage('   ', 5)],
    'id that is not a string' => [usageMessage('x', 5, ['id' => 12])],
    'id longer than the column' => [usageMessage(str_repeat('a', 129), 5)],
    'id with a control character' => [usageMessage("msg\n_a", 5)],
]);

it('treats a negative or non numeric count as zero', function () {
    $usage = $this->ledger->record($this->user, 'claude-code', [
        usageMessage('msg_a', -5, ['in' => 'many', 'cr' => 1.5]),
    ]);

    expect($usage->tokens)->toBe(0)
        ->and($usage->inputTokens)->toBe(0)
        ->and($usage->cacheReadInputTokens)->toBe(0);
});

it('returns an empty usage for a payload that is not a list', function (mixed $messages) {
    $usage = $this->ledger->record($this->user, 'claude-code', $messages);

    expect($usage->tokens)->toBe(0)
        ->and(UsageMessage::count())->toBe(0);
})->with([
    'a string' => ['nope'],
    'null' => [null],
    'an empty list' => [[]],
]);

it('marks what it returns as an increase, so an output-only growth is not taken for a missing input', function () {
    $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 3, ['in' => 10, 'cr' => 100])]);

    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 619, ['in' => 10, 'cr' => 100])]);

    expect($usage->tokens)->toBe(616)
        ->and($usage->inputTokens)->toBe(0)
        ->and($usage->isIncrease)->toBeTrue();
});

it('counts a message whose id is all digits', function () {
    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('12345', 7)]);

    expect($usage->tokens)->toBe(7)
        ->and(UsageMessage::where('message_id', '12345')->count())->toBe(1);
});

it('counts nothing for a provider wider than its column', function () {
    $usage = $this->ledger->record($this->user, str_repeat('p', 33), [usageMessage('msg_a', 7)]);

    expect($usage->tokens)->toBe(0)
        ->and(UsageMessage::count())->toBe(0);
});

it('keeps only the configured number of messages from one payload', function () {
    config(['token_slayer.usage_ledger.max_messages' => 2]);

    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('m1', 1), usageMessage('m2', 2), usageMessage('m3', 4)]);

    expect($usage->tokens)->toBe(3)
        ->and(UsageMessage::count())->toBe(2);
});

it('clamps a forged count to the largest one it keeps', function () {
    $usage = $this->ledger->record($this->user, 'claude-code', [usageMessage('msg_a', 5_000_000_000)]);

    expect($usage->tokens)->toBe(1_000_000_000);
});
