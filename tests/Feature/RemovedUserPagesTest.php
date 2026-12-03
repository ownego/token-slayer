<?php

use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ViewAccount;
use App\Filament\Resources\Accounts\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Accounts\RelationManagers\ProvisionsRelationManager;
use App\Models\Account;
use App\Models\AccountProvisionedGrant;
use App\Models\Boss;
use App\Models\Device;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * A removed user who left history behind: a revoked grant, events on an account, and a boss kill.
 *
 * @return array{0: User, 1: Account}
 */
function removedUserWithHistory(): array
{
    $user = User::factory()->create(['slack_handle' => 'removed-person', 'email' => 'removed@example.com']);
    $account = Account::factory()->create();
    AccountProvisionedGrant::factory()->revoked()->for($account)->for(Device::factory()->for($user))->create();
    Event::factory()->for($user)->create(['account_id' => $account->id, 'tokens' => 100]);
    Boss::factory()->defeated()->create(['killing_blow_user_id' => $user->id]);
    $user->delete();

    return [$user, $account];
}

it('renders the account provisions and events tabs with a removed user', function () {
    [, $account] = removedUserWithHistory();
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(ProvisionsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => EditAccount::class])
        ->assertOk()
        ->assertSee('removed@example.com');

    Livewire::actingAs($admin)
        ->test(EventsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => ViewAccount::class])
        ->assertOk()
        ->assertSee('removed-person');
});

it('renders the history page with a removed killer', function () {
    removedUserWithHistory();

    $this->actingAs(User::factory()->create())->get('/history')->assertOk()->assertSee('removed-person');
});
