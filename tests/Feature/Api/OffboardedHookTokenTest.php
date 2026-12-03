<?php

use App\Enums\MembershipStatus;
use App\Models\Account;
use App\Models\AccountProvisionedGrant;
use App\Models\Device;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

/**
 * A user holding the hook token `HOOKTOK`.
 *
 * @return User
 */
function hookUser(): User
{
    return User::factory()->create(['hook_token' => hash('sha256', 'HOOKTOK')]);
}

it('keeps accepting events from an active user', function () {
    hookUser();

    $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->postJson('/api/events', ['hook_event_name' => 'SessionStart'])
        ->assertCreated()
        ->assertJsonMissingPath('error');
});

it('refuses events from a removed user with offboarded, writing nothing and logging nothing', function () {
    $user = hookUser();
    $user->delete();
    Log::spy();

    $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->postJson('/api/events', ['hook_event_name' => 'Stop', 'tokens' => 500])
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'offboarded']);

    expect(Event::count())->toBe(0)
        ->and(User::withTrashed()->find($user->id)->last_event_at)->toBeNull();
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('keeps answering unauthenticated for an unknown token', function () {
    $this->withHeader('Authorization', 'Bearer NOPE')
        ->postJson('/api/events', ['hook_event_name' => 'SessionStart'])
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'unauthenticated']);
});

it('refuses the codex admin api and the wheel to a removed user', function () {
    hookUser()->delete();

    $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->postJson('/api/admin/codex/connect')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'offboarded']);

    $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->get('/dist/slayer_cli-latest.whl')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'offboarded']);
});

it('never marks an active user offboarded on the provisioned pull', function () {
    hookUser();

    $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->getJson('/api/provisioned')
        ->assertOk()
        ->assertJsonMissingPath('offboarded');
});

it('tells a removed user to drop every company claude account and serves nothing', function () {
    $user = hookUser();
    $member = Account::factory()->create(['organization_uuid' => '11111111-1111-4111-8111-111111111111']);
    $granted = Account::factory()->create(['organization_uuid' => '22222222-2222-4222-8222-222222222222']);
    $user->accounts()->syncWithoutDetaching([$member->id => ['status' => MembershipStatus::Tracked->value]]);
    $device = Device::factory()->for($user)->create();
    AccountProvisionedGrant::factory()->for($granted)->for($device)->create();
    $user->delete();
    $devices = Device::count();

    $response = $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->getJson('/api/provisioned?device_id=new-machine')
        ->assertOk()
        ->assertJson(['offboarded' => true, 'accounts' => [], 'memberships' => []]);

    expect(collect($response->json('remove'))->pluck('org_uuid')->sort()->values()->all())
        ->toBe(['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'])
        ->and(Device::count())->toBe($devices);
});

it('lets a removed user confirm removals but not set-ups', function () {
    $user = hookUser();
    $account = Account::factory()->create(['organization_uuid' => '33333333-3333-4333-8333-333333333333']);
    $user->accounts()->syncWithoutDetaching([$account->id => ['status' => MembershipStatus::Pending->value]]);
    $user->delete();

    $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->postJson('/api/provisioned/confirm', [
            'set_up' => [['org_uuid' => '33333333-3333-4333-8333-333333333333']],
            'removed' => [['org_uuid' => '33333333-3333-4333-8333-333333333333']],
        ])
        ->assertOk()
        ->assertJson(['confirmed' => 0]);
});
