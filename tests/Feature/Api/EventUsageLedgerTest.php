<?php

use App\Models\Boss;
use App\Models\Event;
use App\Models\UsageMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->store = [];
    fakeRedis($this->store);
    $this->user = User::factory()->create(['hook_token' => hash('sha256', 'tok')]);
    $this->boss = Boss::factory()->create(['number' => 1, 'max_hp' => 1_000_000, 'current_hp' => 1_000_000]);
    Cache::flush();
});

/**
 * Post a Stop or SubagentStop the way hook 8 sends it.
 *
 * @param  list<array<string, mixed>>  $messages  the message entries
 * @param  string  $event  the hook event name
 * @param  array<string, mixed>  $extra  fields added to the payload
 * @return TestResponse
 */
function postLedgerStop(array $messages, string $event = 'Stop', array $extra = [])
{
    return test()->withHeader('Authorization', 'Bearer tok')
        ->postJson('/api/events?provider=claude-code', [
            'hook_event_name' => $event,
            'session_id' => 'sess-1',
            'hook_version' => '8',
            'messages' => $messages,
            ...$extra,
        ]);
}

/**
 * One message entry as the hook sends it.
 *
 * @param  string  $id  the API message id
 * @param  int  $out  output tokens
 * @return array<string, mixed>
 */
function ledgerMessage(string $id, int $out): array
{
    return ['id' => $id, 'model' => 'claude-sonnet-5-5', 'out' => $out, 'in' => 10, 'cc' => 0, 'cr' => 100];
}

it('deals damage and stores an event for the messages of a stop', function () {
    postLedgerStop([ledgerMessage('msg_a', 3581), ledgerMessage('msg_b', 954)])->assertCreated();

    $event = Event::sole();

    expect($event->tokens)->toBe(4535)
        ->and($event->model)->toBe('claude-sonnet-5-5')
        ->and($event->input_tokens)->toBe(20)
        ->and($event->cache_read_input_tokens)->toBe(200)
        ->and($this->boss->fresh()->current_hp)->toBe(1_000_000 - 4535);
});

it('counts a message once when two stops both carry it', function () {
    postLedgerStop([ledgerMessage('msg_a', 3581), ledgerMessage('msg_b', 954)])->assertCreated();
    postLedgerStop([ledgerMessage('msg_a', 3581), ledgerMessage('msg_b', 954), ledgerMessage('msg_c', 1082)])->assertCreated();
    postLedgerStop([ledgerMessage('msg_a', 3581), ledgerMessage('msg_b', 954), ledgerMessage('msg_c', 1082)])->assertCreated();

    expect(Event::orderBy('id')->pluck('tokens')->all())->toBe([4535, 1082])
        ->and($this->boss->fresh()->current_hp)->toBe(1_000_000 - 5617);
});

it('counts a subagent stop from a hook that sends messages', function () {
    postLedgerStop([ledgerMessage('msg_a', 396)], 'SubagentStop', ['session_id' => 'sess-1:agent-1', 'agent_id' => 'agent-1'])
        ->assertCreated();

    expect(Event::sole()->tokens)->toBe(396);
});

it('ignores the old tokens field when the hook sends messages', function () {
    postLedgerStop([], 'Stop', ['tokens' => 999])->assertCreated();

    expect(Event::count())->toBe(0)
        ->and($this->boss->fresh()->current_hp)->toBe(1_000_000);
});

it('still counts the tokens field of a hook that sends no messages', function () {
    $this->withHeader('Authorization', 'Bearer tok')
        ->postJson('/api/events?provider=claude-code', [
            'hook_event_name' => 'Stop',
            'session_id' => 'sess-1',
            'hook_version' => '7',
            'tokens' => 500,
        ])->assertCreated();

    expect(Event::sole()->tokens)->toBe(500)
        ->and(UsageMessage::count())->toBe(0);
});

it('keeps each user their own ledger', function () {
    $other = User::factory()->create(['hook_token' => hash('sha256', 'tok-2')]);
    postLedgerStop([ledgerMessage('msg_a', 100)])->assertCreated();

    $this->withHeader('Authorization', 'Bearer tok-2')
        ->postJson('/api/events?provider=claude-code', [
            'hook_event_name' => 'Stop',
            'session_id' => 'sess-2',
            'hook_version' => '8',
            'messages' => [ledgerMessage('msg_a', 100)],
        ])->assertCreated();

    expect(Event::where('user_id', $other->id)->sole()->tokens)->toBe(100);
});

it('answers created and counts nothing when messages is not a list', function (mixed $messages) {
    $this->withHeader('Authorization', 'Bearer tok')
        ->postJson('/api/events?provider=claude-code', [
            'hook_event_name' => 'Stop',
            'session_id' => 'sess-1',
            'hook_version' => '8',
            'messages' => $messages,
        ])->assertCreated();

    expect(Event::count())->toBe(0);
})->with([
    'a string' => ['text'],
    'a number' => [5],
]);

it('counts the usage again on a resend when the first request failed after the ledger was raised', function () {
    $failures = 1;
    Event::creating(function () use (&$failures): void {
        if ($failures-- > 0) {
            throw new RuntimeException('the event could not be stored');
        }
    });

    $this->withoutExceptionHandling();
    expect(fn () => postLedgerStop([ledgerMessage('msg_a', 500)]))->toThrow(RuntimeException::class);

    expect(UsageMessage::count())->toBe(0)
        ->and(Event::count())->toBe(0);

    postLedgerStop([ledgerMessage('msg_a', 500)])->assertCreated();

    expect(Event::sole()->tokens)->toBe(500)
        ->and(DB::transactionLevel())->toBe(1);
});

it('prices an output-only growth of a message and leaves the user unflagged', function () {
    postLedgerStop([ledgerMessage('msg_a', 3)])->assertCreated();
    postLedgerStop([ledgerMessage('msg_a', 619)])->assertCreated();

    $growth = Event::orderBy('id')->get()->last();

    expect($growth->tokens)->toBe(616)
        ->and($growth->model)->toBe('claude-sonnet-5-5')
        ->and($this->user->fresh()->incomplete_events)->toBe(0);
});
