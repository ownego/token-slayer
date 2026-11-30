<?php

namespace App\Filament\Actions;

use App\Exceptions\AccountConnectException;
use App\Exceptions\ReserveTokenUnavailableException;
use App\Filament\Concerns\RepairsAccounts;
use App\Filament\Resources\Accounts\AccountResource;
use App\Models\Account;
use App\Services\AccountConnectService;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;

/**
 * The body of the "re-connect this Claude account" modal, shared by the two
 * places that offer it: the Accounts table's record action
 * ({@see AccountResource}) and the per-row
 * button on the Expiring page ({@see RepairsAccounts}).
 *
 * Only the way the account is reached differs between them — an injected
 * record in a table, an id in the action's arguments on a page. Everything
 * the admin actually sees and every failure they can hit lives here, so the
 * two surfaces cannot drift into telling them different things.
 */
final class ClaudeReconnectModal
{
    /**
     * The re-connect modal's form: {@see TokenSourceFields} (paste a code or
     * pick a reserve token) for an admin who may update accounts, the
     * paste-code form alone otherwise.
     *
     * @param  Account  $account  the account being re-connected
     * @return array<int, Component>
     */
    public static function reconnectSchema(Account $account): array
    {
        return self::canUseReserve() ? TokenSourceFields::schema($account) : self::schema();
    }

    /**
     * The state {@see reconnectSchema()} fills with, from a fresh PKCE
     * attempt.
     *
     * @param  Account  $account  the account being re-connected
     * @return array<string, mixed>
     */
    public static function reconnectState(Account $account): array
    {
        $started = self::start();

        return self::canUseReserve()
            ? TokenSourceFields::fill($account, $started['authorize_url'], $started['state'])
            : $started;
    }

    /**
     * The paste-code form: the authorize URL to open, the opaque state
     * carried back with it, and the code the admin pastes.
     *
     * @return array<int, Component>
     */
    public static function schema(): array
    {
        return [
            TextInput::make('authorize_url')
                ->label('Authorize URL')
                ->readOnly()
                ->copyable(),
            Hidden::make('state'),
            TextInput::make('code')
                ->label('Paste the code here')
                ->required(),
        ];
    }

    /**
     * Open a fresh PKCE attempt and return the form state the modal fills
     * with. Called on mount, so every open is its own attempt — a stale
     * state from a previous open is rejected rather than reused.
     *
     * @return array{authorize_url: string, state: string, code: string}
     */
    public static function start(): array
    {
        $started = app(AccountConnectService::class)->start();

        return [
            'authorize_url' => $started['url'],
            'state' => $started['state'],
            'code' => '',
        ];
    }

    /**
     * Re-connect `$account` from the chosen source (a reserve token or the
     * pasted code) and notify the admin.
     *
     * Passing the account in — rather than letting the service match on the
     * authorized identity — is what makes both surfaces honest: the admin
     * asked to repair THIS account, so authorizing a different one is
     * rejected and writes nothing instead of quietly repairing whichever
     * account they happened to be signed into.
     *
     * @param  Account  $account  the account the clicked row or record names
     * @param  array<string, mixed>  $data  the submitted modal form state
     * @param  string  $restartLabel  the button's own label, used in the expiry message so it names a control the admin can actually see
     * @return void
     */
    public static function complete(Account $account, array $data, string $restartLabel): void
    {
        try {
            if (TokenSourceFields::usesReserve($data)) {
                app(AccountConnectService::class)->connectFromReserve($account, (int) $data['reserve_token_id']);
            } else {
                app(AccountConnectService::class)->resolve($data['state'] ?? '', $data['code'], $account);
            }
        } catch (ReserveTokenUnavailableException $exception) {
            TokenSourceFields::notifyFailure($exception, 'Connect failed');

            return;
        } catch (AccountConnectException $exception) {
            Notification::make()
                ->danger()
                ->title('Connect failed')
                ->body(match ($exception->reason) {
                    'connect_identity_mismatch' => $exception->getMessage(),
                    'connect_state_expired' => "This connect link expired or was already used. Click {$restartLabel} to start again.",
                    'connect_no_identity' => 'Could not read an email from the authorized Claude account.',
                    default => 'Something went wrong completing the connect.',
                })
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Account re-connected')
            ->send();
    }

    /**
     * Whether the signed-in user may spend the reserve pool: the same
     * `Update:Account` permission that guards the account's own pages, because
     * the Expiring page itself only needs `view_usage_analytics`.
     *
     * @return bool
     */
    private static function canUseReserve(): bool
    {
        return auth()->user()?->can('Update:Account') ?? false;
    }
}
