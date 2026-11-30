<?php

use App\Enums\AccountStatus;
use App\Exceptions\ReserveTokenUnavailableException;
use App\Filament\Pages\ExpiringAccounts;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Models\Account;
use App\Models\AccountReserveToken;
use App\Models\ClaudeCredential;
use App\Models\User;
use App\Services\AccountConnectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    fakeAnthropic();
    $this->freezeSecond();
});

it('moves a reserve token onto the account and takes it out of the pool', function (): void {
    $account = Account::factory()->create(['status' => AccountStatus::NeedsReauth, 'probe_error' => 'invalid_grant']);
    $reserve = AccountReserveToken::factory()->for($account)->create();

    app(AccountConnectService::class)->connectFromReserve($account, $reserve->id);

    $account->refresh();
    expect($account->status)->toBe(AccountStatus::Active)
        ->and($account->oauth_access_token)->toBe($reserve->access_token)
        ->and($account->oauth_refresh_token)->toBe($reserve->refresh_token)
        ->and($account->oauth_refresh_expires_at->equalTo($reserve->session_expires_at))->toBeTrue()
        ->and($account->probe_error)->toBeNull()
        ->and($reserve->fresh()->used_at)->not->toBeNull()
        ->and($reserve->fresh()->used_grant_id)->toBeNull();
});

it('refuses a reserve token that cannot be handed out and writes nothing', function (string $state): void {
    $account = Account::factory()->create(['status' => AccountStatus::NeedsReauth]);
    $reserve = $state === 'foreign'
        ? AccountReserveToken::factory()->create()
        : AccountReserveToken::factory()->for($account)->{$state}()->create();
    $usedAt = $reserve->used_at;

    expect(fn () => app(AccountConnectService::class)->connectFromReserve($account, $reserve->id))
        ->toThrow(ReserveTokenUnavailableException::class);

    expect($account->refresh()->oauth_access_token)->toBeNull()
        ->and($account->status)->toBe(AccountStatus::NeedsReauth)
        ->and($reserve->fresh()->used_at?->timestamp)->toBe($usedAt?->timestamp);
})->with([
    'already used' => 'used',
    'expired' => 'expired',
    'discarded' => 'discarded',
    'another account' => 'foreign',
]);

it('reconnects from the preselected reserve token on the Accounts table', function (): void {
    $account = Account::factory()->create(['status' => AccountStatus::NeedsReauth]);
    $reserve = AccountReserveToken::factory()->for($account)->create();

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ListAccounts::class)
        ->callTableAction('connect', $account)
        ->assertHasNoTableActionErrors()
        ->assertNotified('Account re-connected');

    expect($account->refresh()->oauth_access_token)->toBe($reserve->access_token)
        ->and($reserve->fresh()->used_at)->not->toBeNull();
});

it('reconnects from the preselected reserve token on the Expiring page', function (): void {
    $account = Account::factory()->create();
    ClaudeCredential::query()->updateOrCreate(['account_id' => $account->id], ['oauth_refresh_expires_at' => now()->addDay()]);
    $reserve = AccountReserveToken::factory()->for($account)->create();

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ExpiringAccounts::class)
        ->callAction('reconnectAccount', arguments: ['account' => $account->id])
        ->assertHasNoActionErrors()
        ->assertNotified('Account re-connected');

    expect($account->refresh()->oauth_access_token)->toBe($reserve->access_token);
});

it('tells the admin when the picked token was taken after the modal opened', function (): void {
    $account = Account::factory()->create(['status' => AccountStatus::NeedsReauth]);
    $reserve = AccountReserveToken::factory()->for($account)->create();

    $component = Livewire::actingAs(User::factory()->admin()->create())
        ->test(ListAccounts::class)
        ->mountTableAction('connect', $account);

    $reserve->update(['discarded_at' => now()]);

    $component->callMountedTableAction();

    expect($account->refresh()->oauth_access_token)->toBeNull();
});

it('does not let an analytics-only viewer spend the reserve pool', function (): void {
    Permission::firstOrCreate(['name' => 'view_usage_analytics', 'guard_name' => 'web']);
    Role::create(['name' => 'usage_viewer', 'guard_name' => 'web'])->givePermissionTo('view_usage_analytics');
    $viewer = User::factory()->create();
    $viewer->assignRole('usage_viewer');
    $account = Account::factory()->create();
    ClaudeCredential::query()->updateOrCreate(['account_id' => $account->id], ['oauth_refresh_expires_at' => now()->addDay()]);
    $reserve = AccountReserveToken::factory()->for($account)->create();

    Livewire::actingAs($viewer)
        ->test(ExpiringAccounts::class)
        ->callAction('reconnectAccount', data: ['source' => 'reserve', 'reserve_token_id' => $reserve->id], arguments: ['account' => $account->id]);

    expect($reserve->fresh()->used_at)->toBeNull();
});
