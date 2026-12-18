<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\FighterCharacter;
use App\Enums\IncompleteUsageReason;
use App\Enums\MembershipStatus;
use App\Services\CustomCharacter\CustomCharacterStore;
use App\Services\CustomCharacter\CustomMinionStore;
use App\Services\CustomCharacter\MinionPool;
use App\Services\Roles\DefaultRolePermissions;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'slack_user_id',
        'slack_handle',
        'display_name',
        'avatar_url',
        'hook_token',
        'equipped_character',
        'last_event_at',
        'client_version',
        'hook_version',
        'incomplete_events',
        'incomplete_reason',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_event_at' => 'datetime',
            'equipped_character' => FighterCharacter::class,
            'incomplete_events' => 'integer',
            'incomplete_reason' => IncompleteUsageReason::class,
            'minion_pool' => 'array',
        ];
    }

    /**
     * An empty string for a Slack user, who has no password: the session guard
     * refuses the remember cookie of a user whose password is null, and it
     * signs that cookie with an empty string when there is none.
     *
     * @return string
     */
    public function getAuthPassword(): string
    {
        return parent::getAuthPassword() ?? '';
    }

    public function displayHandle(): string
    {
        return $this->slack_handle ?: ($this->display_name ?: ($this->name ?: ('#'.$this->id)));
    }

    /**
     * The fighter character to render for this user against the given boss.
     * Prefers the user's explicitly equipped character (persistent across every
     * boss) over the deterministic per-(user, boss) assignment, which only
     * applies until the user equips one for the first time.
     *
     * @param  ?int  $bossId  the boss being fought, or null when no boss context applies
     * @return string
     */
    public function characterForBoss(?int $bossId): string
    {
        $character = $this->equipped_character ?? FighterCharacter::forUserAndBoss($this->id, $bossId);

        return $character->value;
    }

    /**
     * The key of the fighter the user plays now, as the fighter sheet names it:
     * `custom` while their own custom fighter is equipped, else the roster
     * character they chose (or the one assigned for the boss).
     *
     * @param  ?int  $bossId  the boss being fought, or null when no boss context applies
     * @return string
     */
    public function equippedFighterKey(?int $bossId): string
    {
        return $this->customFighterState() !== null ? CustomCharacter::SHEET_KEY : $this->characterForBoss($bossId);
    }

    /**
     * Org accounts this user is a member of.
     *
     * @return BelongsToMany<Account, $this>
     */
    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class)
            ->using(AccountUser::class)
            ->withPivot('status')
            ->withTimestamps();
    }

    /**
     * The accounts this user is a tracked member of
     * (`account_user.status = tracked`).
     *
     * @return BelongsToMany<Account, $this>
     */
    public function trackedAccounts(): BelongsToMany
    {
        return $this->accounts()->wherePivot('status', MembershipStatus::Tracked->value);
    }

    /**
     * The URL every page shows this player's avatar through: our cached proxy,
     * with `?v=` taken from the Slack image, so the week-long browser cache
     * picks up a changed avatar at once. Null when the player has none.
     *
     * @return string|null
     */
    public function avatarProxyUrl(): ?string
    {
        if (! $this->avatar_url) {
            return null;
        }

        return route('avatar', ['user' => $this, 'v' => substr(sha1($this->avatar_url), 0, 10)]);
    }

    /**
     * The physical machines this user has been provisioned on.
     *
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * The fighter this user built from an uploaded pose sheet, if any.
     *
     * @return HasOne<CustomCharacter, $this>
     */
    public function customCharacter(): HasOne
    {
        return $this->hasOne(CustomCharacter::class);
    }

    /**
     * The fighter this user has built but not yet confirmed (their preview), if any.
     *
     * @return HasOne<CustomCharacterDraft, $this>
     */
    public function customCharacterDraft(): HasOne
    {
        return $this->hasOne(CustomCharacterDraft::class);
    }

    /**
     * The custom minions this user has confirmed, by slot.
     *
     * @return HasMany<CustomMinion, $this>
     */
    public function customMinions(): HasMany
    {
        return $this->hasMany(CustomMinion::class)->orderBy('slot');
    }

    /**
     * The minion this user has built but not yet added (their preview), if any.
     *
     * @return HasOne<CustomMinionDraft, $this>
     */
    public function customMinionDraft(): HasOne
    {
        return $this->hasOne(CustomMinionDraft::class);
    }

    /**
     * Deleting a user cascades their fighter's and minions' rows away in the
     * database; this clears the files the rows pointed at, which the database cannot.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::forceDeleted(function (User $user): void {
            app(CustomCharacterStore::class)->forget($user->id);
            app(CustomMinionStore::class)->forget($user->id);
        });
    }

    /**
     * The minion pool a subagent summon draws from: the default looks still ticked
     * plus the ticked custom minions, with the counter that orders one pool against
     * another (see MinionPool::get()). What is ticked is stored in `users.minion_pool`
     * (see MinionPoolSelection); the relation `customMinions` supplies the looks.
     *
     * @return array{rev: int, defaults: list<string>, custom: list<array{version: string, url_base: string, animations: array<string, array{frames: int, rate: int}>, body_px: int}>}
     */
    public function minionPoolState(): array
    {
        return app(MinionPool::class)->get($this);
    }

    /**
     * The custom fighter's broadcast state (see CustomCharacter::broadcastState()),
     * or null when the user has none, or has gone back to a roster character.
     *
     * @return array{version: string, url_base: string, animations: array<string, array{frames: int, rate: int}>}|null
     */
    public function customFighterState(): ?array
    {
        return $this->customCharacter?->active ? $this->customCharacter->broadcastState() : null;
    }

    /**
     * Usage events this user has logged, across all accounts, in natural
     * order. Callers that need newest-first order the query explicitly.
     *
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * Whether this user can reach the admin panel — any assigned role grants
     * entry; which Resources/actions they can actually use inside the panel
     * is governed per-permission by Shield's generated Policies, not here.
     *
     * @return bool
     */
    public function isAdministrator(): bool
    {
        return $this->roles()->exists();
    }

    /**
     * Whether this user holds Shield's super_admin role.
     *
     * @return bool
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasRole(config('filament-shield.super_admin.name'));
    }

    /**
     * Whether this user may remove `$target`: only a super_admin, and never themself, because
     * a role permission could reach every user through a default role.
     *
     * @param  User  $target  the user to remove or restore
     * @return bool
     */
    public function canOffboard(User $target): bool
    {
        return $this->isSuperAdmin() && ! $this->is($target);
    }

    /**
     * Whether this user can reach the admin panel. A user with any assigned
     * role gets in; additionally, while any role is flagged `is_default`,
     * every user gets in (default roles are virtual — see
     * {@see DefaultRolePermissions}).
     *
     * @inheritDoc
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isAdministrator()
            || app(DefaultRolePermissions::class)->hasAnyDefaultRole();
    }
}
