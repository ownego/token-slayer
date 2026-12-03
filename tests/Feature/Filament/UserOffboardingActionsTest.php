<?php

use App\Enums\GrantStatus;
use App\Events\FighterIdled;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\AccountProvisionedGrant;
use App\Models\CustomCharacter;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([FighterIdled::class]);
    Http::preventStrayRequests();
});

/**
 * A user with a hook token and a live Claude grant on one machine.
 *
 * @return array{0: User, 1: AccountProvisionedGrant}
 */
function removableUser(): array
{
    $user = User::factory()->create(['hook_token' => hash('sha256', 'HOOKTOK')]);
    $grant = AccountProvisionedGrant::factory()->claimed()->for(Device::factory()->for($user))->create();

    return [$user, $grant];
}

it('lets a super_admin remove a user from the view page', function () {
    [$user, $grant] = removableUser();

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->callAction('delete');

    expect(User::withTrashed()->find($user->id)->trashed())->toBeTrue()
        ->and($grant->fresh()->status)->toBe(GrantStatus::Revoked);
});

it('hides delete and restore from an admin who is not super_admin, even with every user permission', function () {
    [$user] = removableUser();
    $role = Role::create(['name' => 'people', 'guard_name' => 'web']);
    foreach (['View:User', 'ViewAny:User', 'Update:User', 'Delete:User', 'Restore:User'] as $name) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    }

    Livewire::actingAs(User::factory()->create()->assignRole($role))
        ->test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->assertActionHidden('delete')
        ->assertActionHidden('restore');
});

it('hides delete on the super_admin\'s own page', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(ViewUser::class, ['record' => $admin->getRouteKey()])
        ->assertActionHidden('delete');
});

it('opens a removed user\'s page with restore and revoke again, and lists them under the trashed filter', function () {
    [$user] = removableUser();
    $user->delete();
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->assertOk()
        ->assertActionVisible('restore')
        ->assertActionVisible('revokeAgain')
        ->assertActionHidden('delete');

    Livewire::actingAs($admin)
        ->test(ListUsers::class)
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$user]);
});

it('restores a user with their fighter and hook token, leaving grants revoked', function () {
    [$user, $grant] = removableUser();
    CustomCharacter::factory()->for($user)->create(['enabled' => true]);
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)->test(ViewUser::class, ['record' => $user->getRouteKey()])->callAction('delete');
    Livewire::actingAs($admin)->test(ViewUser::class, ['record' => $user->getRouteKey()])->callAction('restore');

    expect($user->fresh())->not->toBeNull()
        ->and($user->fresh()->customCharacter)->not->toBeNull()
        ->and($grant->fresh()->status)->toBe(GrantStatus::Revoked);
    $this->withHeader('Authorization', 'Bearer HOOKTOK')
        ->postJson('/api/events', ['hook_event_name' => 'SessionStart'])
        ->assertCreated();
});

it('revokes again a grant made live after the user was removed', function () {
    [$user, $grant] = removableUser();
    $user->delete();
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->callAction('revokeAgain');

    expect($grant->fresh()->status)->toBe(GrantStatus::Revoked);
});
