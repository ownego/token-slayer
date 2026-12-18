<?php

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('hides relation tabs on the edit page but shows them on view', function () {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();

    // "AccountsRelationManager" is the eagerly-rendered active tab's Livewire
    // component name — asserting the bare word "Accounts" would false-positive
    // against the panel's unrelated "Accounts" resource sidebar nav item.
    // "Events" is the second tab's label (its component body is lazy-loaded,
    // so the label itself is what proves the tab is registered). It is
    // matched as visible text only: the panel's markup carries framework
    // class names that contain the same word.
    $this->actingAs($admin)
        ->get(UserResource::getUrl('edit', ['record' => $target], panel: 'admin'))
        ->assertOk()
        ->assertDontSee('AccountsRelationManager')
        ->assertDontSeeText('Events');

    $this->actingAs($admin)
        ->get(UserResource::getUrl('view', ['record' => $target], panel: 'admin'))
        ->assertOk()
        ->assertSee('AccountsRelationManager')
        ->assertSeeText('Events');
});
