<?php

use App\Models\Boss;
use App\Models\CustomCharacter;
use App\Models\CustomMinion;
use App\Models\Device;
use App\Models\Event;
use App\Models\User;
use App\Services\Profile\OtherCustomCharacters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('keeps naming a removed user on the history that points at them', function () {
    $user = User::factory()->create(['slack_handle' => 'gone']);
    $event = Event::factory()->for($user)->create();
    $device = Device::factory()->for($user)->create();
    $boss = Boss::factory()->create(['killing_blow_user_id' => $user->id]);
    $character = CustomCharacter::factory()->for($user)->create();
    $minion = CustomMinion::factory()->for($user)->create();
    $user->delete();

    expect($event->fresh()->user?->displayHandle())->toBe('gone')
        ->and($device->fresh()->user?->displayHandle())->toBe('gone')
        ->and($boss->fresh()->killingBlowUser?->displayHandle())->toBe('gone')
        ->and($character->fresh()->user?->displayHandle())->toBe('gone')
        ->and($minion->fresh()->user?->displayHandle())->toBe('gone');
});

it('keeps a removed user\'s fighter files, so a restore brings the fighter back', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    Storage::disk('public')->put("custom-characters/{$user->id}/abc123def456/idle.png", 'x');
    Storage::disk('public')->put("custom-minions/{$user->id}/abc123def456/idle.png", 'x');

    $user->delete();

    Storage::disk('public')->assertExists("custom-characters/{$user->id}/abc123def456/idle.png");
    Storage::disk('public')->assertExists("custom-minions/{$user->id}/abc123def456/idle.png");
});

it('leaves a removed user\'s fighter out of the other players\' fighters', function () {
    $viewer = User::factory()->create();
    $removed = CustomCharacter::factory()->create(['enabled' => true]);
    $kept = CustomCharacter::factory()->create(['enabled' => true]);
    $removed->user->delete();

    $owners = collect(app(OtherCustomCharacters::class)->for($viewer))->pluck('user_id')->all();

    expect($owners)->toBe([$kept->user_id]);
});
