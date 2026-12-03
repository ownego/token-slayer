<?php

use App\Enums\GrantStatus;
use App\Enums\Provider;
use App\Events\FighterIdled;
use App\Exceptions\UserOffboardingRefusedException;
use App\Models\Account;
use App\Models\AccountProvisionedGrant;
use App\Models\Device;
use App\Models\IdeAccessToken;
use App\Models\User;
use App\Services\ProviderServiceFactory;
use App\Services\Users\OffboardUser;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([FighterIdled::class]);
    Http::preventStrayRequests();
    Http::fake(['auth.openai.com/oauth/revoke' => Http::response([], 200)]);
});

/**
 * The service under test, built with its real collaborator.
 *
 * @return OffboardUser
 */
function offboarder(): OffboardUser
{
    return new OffboardUser(app(ProviderServiceFactory::class));
}

/**
 * A user who holds a role, a live Claude grant and a pending Codex grant on one machine.
 *
 * @return array{0: User, 1: AccountProvisionedGrant, 2: AccountProvisionedGrant}
 */
function userWithAccess(): array
{
    $user = User::factory()->create(['hook_token' => hash('sha256', 'HOOKTOK'), 'remember_token' => 'old-remember']);
    $user->assignRole(Role::firstOrCreate(['name' => 'analyst', 'guard_name' => 'web']));
    $device = Device::factory()->for($user)->create();
    $claude = AccountProvisionedGrant::factory()->claimed()->for($device)->create(['pending_claude_access_token' => 'sk-ant-oat01-TESTTOKEN']);
    $codex = AccountProvisionedGrant::factory()->pending()->for($device)
        ->for(Account::factory()->create(['provider' => Provider::Codex]))
        ->create(['pending_codex_auth_json' => ['tokens' => ['refresh_token' => 'rt-test']]]);

    return [$user, $claude, $codex];
}

it('removes the user and revokes every grant, token, session and role', function () {
    config(['session.driver' => 'database']);
    [$user, $claude, $codex] = userWithAccess();
    IdeAccessToken::issueBearer($user);
    IdeAccessToken::issueSessionUrl($user, '/battlefield', 60);
    DB::table('sessions')->insert(['id' => 'sess-1', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

    offboarder()->execute(User::factory()->admin()->create(), $user);

    $removed = User::withTrashed()->find($user->id);
    expect($removed->trashed())->toBeTrue()
        ->and($claude->fresh()->status)->toBe(GrantStatus::Revoked)
        ->and($claude->fresh()->pending_claude_access_token)->toBeNull()
        ->and($codex->fresh()->status)->toBe(GrantStatus::Revoked)
        ->and(IdeAccessToken::where('kind', 'bearer')->whereNull('revoked_at')->exists())->toBeFalse()
        ->and(IdeAccessToken::where('kind', 'session_url')->where('expires_at', '>', now())->exists())->toBeFalse()
        ->and($removed->remember_token)->not->toBe('old-remember')
        ->and($removed->roles()->count())->toBe(0)
        ->and($removed->hook_token)->toBe(hash('sha256', 'HOOKTOK'));
    $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
    Http::assertSentCount(1);
    Event::assertDispatched(FighterIdled::class);
});

it('keeps going when one step fails', function () {
    Exceptions::fake();
    config(['session.driver' => 'database', 'session.table' => 'missing_sessions']);
    [$user, $claude] = userWithAccess();

    offboarder()->execute(User::factory()->admin()->create(), $user);

    Exceptions::assertReported(QueryException::class);
    expect($claude->fresh()->status)->toBe(GrantStatus::Revoked)
        ->and(User::withTrashed()->find($user->id)->roles()->count())->toBe(0);
});

it('runs again on a removed user and revokes a grant made live meanwhile', function () {
    [$user, $claude] = userWithAccess();
    $admin = User::factory()->admin()->create();
    offboarder()->execute($admin, $user);
    $claude->forceFill(['status' => GrantStatus::Claimed, 'revoked_at' => null])->save();

    offboarder()->execute($admin, User::withTrashed()->find($user->id));

    expect($claude->fresh()->status)->toBe(GrantStatus::Revoked)
        ->and(User::withTrashed()->find($user->id)->trashed())->toBeTrue();
});

it('refuses an actor who may not remove the user', function (Closure $actor, bool $self) {
    [$user, $claude] = userWithAccess();
    $who = $self ? $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web'])) : $actor();

    expect(fn () => offboarder()->execute($who, $user))->toThrow(UserOffboardingRefusedException::class);

    expect($user->fresh())->not->toBeNull()
        ->and($claude->fresh()->status)->toBe(GrantStatus::Claimed);
})->with([
    'an admin without super_admin' => [fn () => User::factory()->create()->assignRole(Role::firstOrCreate(['name' => 'analyst', 'guard_name' => 'web'])), false],
    'a super_admin on themself' => [fn () => null, true],
]);
