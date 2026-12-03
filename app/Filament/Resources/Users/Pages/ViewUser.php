<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\Users\OffboardUser;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/**
 * Read-only detail page for one `User`: basic identity (via the shared
 * `UserResource::form()` schema), the accounts they're a member of, and
 * the usage events they've logged, in relation-manager tabs. A super_admin
 * removes, restores or revokes a removed user's access again from here.
 */
class ViewUser extends ViewRecord
{
    /**
     * The resource this page belongs to.
     *
     * @var class-string<UserResource>
     */
    protected static string $resource = UserResource::class;

    /**
     * What removing a user does, shown before the admin confirms.
     *
     * @var string
     */
    private const string REMOVE_DESCRIPTION = 'Their company grants, IDE tokens, sessions and roles are revoked now, and their hook stops counting. Their machine drops the company Claude accounts on its next sync (within 24 hours). Restoring the user reinstalls nothing. Claude tokens already handed out must also be revoked at claude.ai.';

    /**
     * Header actions: Edit, then Remove, Restore and Revoke again, each only for a super_admin
     * acting on someone else.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            DeleteAction::make()
                ->label('Remove user')
                ->visible(fn (User $record): bool => $this->canOffboard($record))
                ->modalDescription(self::REMOVE_DESCRIPTION)
                ->using(fn (User $record, OffboardUser $offboard): bool => $this->offboard($offboard, $record)),
            RestoreAction::make()
                ->visible(fn (User $record): bool => $this->canOffboard($record)),
            Action::make('revokeAgain')
                ->label('Revoke access again')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (User $record): bool => $record->trashed() && $this->canOffboard($record))
                ->action(function (User $record, OffboardUser $offboard): void {
                    $this->offboard($offboard, $record);
                    Notification::make()->success()->title('Access revoked again')->send();
                }),
        ];
    }

    /**
     * Whether the signed-in admin may remove or restore `$record`.
     *
     * @param  User  $record  the user on this page
     * @return bool
     */
    private function canOffboard(User $record): bool
    {
        $admin = auth()->user();

        return $admin instanceof User && $admin->canOffboard($record);
    }

    /**
     * Remove `$record` (or revoke again) as the signed-in admin.
     *
     * @param  OffboardUser  $offboard  the offboarding service
     * @param  User  $record  the user on this page
     * @return bool
     */
    private function offboard(OffboardUser $offboard, User $record): bool
    {
        /** @var User $admin */
        $admin = auth()->user();
        $offboard->execute($admin, $record);

        return true;
    }
}
