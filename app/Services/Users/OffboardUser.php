<?php

namespace App\Services\Users;

use App\Events\FighterIdled;
use App\Exceptions\UserOffboardingRefusedException;
use App\Models\AccountProvisionedGrant;
use App\Models\IdeAccessToken;
use App\Models\User;
use App\Services\ProviderServiceFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Removes a user who left and takes back what the server can: their company grants, IDE
 * tokens, web sessions and roles. Each step runs on its own, so a failure is reported and
 * never skips the others; running it again on a removed user repeats the revocation.
 *
 * The hook token hash is kept on purpose, so the person's machine can still learn which
 * company accounts to drop, and grants stay as revoked rows. A Codex revoke that fails at
 * OpenAI is not visible here, because the OAuth client swallows it.
 */
final class OffboardUser
{
    /**
     * Build the service.
     *
     * @param  ProviderServiceFactory  $providers  picks the Claude or Codex revoker per grant
     * @return void
     */
    public function __construct(private readonly ProviderServiceFactory $providers) {}

    /**
     * Remove `$user` and revoke their access, on behalf of `$actor`.
     *
     * @param  User  $actor  the admin removing them
     * @param  User  $user  the user who left
     * @return void
     *
     * @throws UserOffboardingRefusedException when `$actor` may not remove `$user`
     */
    public function execute(User $actor, User $user): void
    {
        if (! $actor->canOffboard($user)) {
            throw new UserOffboardingRefusedException;
        }

        if (! $user->trashed()) {
            $user->delete();
        }

        $this->revokeGrants($user);
        rescue(fn () => IdeAccessToken::revokeAllFor($user), report: true);
        rescue(fn () => $this->endSessions($user), report: true);
        rescue(fn () => $user->syncRoles([]), report: true);
        rescue(fn () => event(new FighterIdled($user)), report: true);
    }

    /**
     * Revoke every live grant on the user's machines, each on its own so one failure does
     * not leave the rest live.
     *
     * @param  User  $user  the user who left
     * @return void
     */
    private function revokeGrants(User $user): void
    {
        $grants = AccountProvisionedGrant::query()
            ->with('account')
            ->live()
            ->whereIn('device_id', $user->devices()->select('id'))
            ->get();

        foreach ($grants as $grant) {
            rescue(fn () => $this->providers->revokerFor($grant->account)->revoke($grant), report: true);
        }
    }

    /**
     * Sign the user out everywhere: a new remember token voids every remember cookie, and
     * their stored sessions are deleted when sessions live in the database.
     *
     * @param  User  $user  the user who left
     * @return void
     */
    private function endSessions(User $user): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        if (config('session.driver') === 'database') {
            DB::table(config('session.table'))->where('user_id', $user->id)->delete();
        }
    }
}
