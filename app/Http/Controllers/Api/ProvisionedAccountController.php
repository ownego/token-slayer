<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClaimProvisionedGrantsRequest;
use App\Http\Requests\ConfirmProvisionedSetupRequest;
use App\Services\AccountProvisioningService;
use App\Services\Provisioning\DeviceClaimResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Hands a user's provisioned grants (held encrypted in the cache) to the
 * slayer-cli client. Guarded by the hook.token middleware; each grant is
 * served once — {@see AccountProvisioningService::claim()} consumes it.
 */
final class ProvisionedAccountController extends Controller
{
    /**
     * @param  AccountProvisioningService  $provisioning  supplies + consumes the user's claimable grants
     * @param  DeviceClaimResolver  $resolver  maps a claim fingerprint to a device
     */
    public function __construct(
        private readonly AccountProvisioningService $provisioning,
        private readonly DeviceClaimResolver $resolver,
    ) {}

    /**
     * Return the authenticated user's claimable grants for the calling
     * device, their verified memberships, and the org accounts this device
     * should remove; a removed user gets `offboarded: true` and only removals.
     *
     * @param  ClaimProvisionedGrantsRequest  $request  carries the hook-authenticated user and optional device fingerprint
     * @return JsonResponse {accounts, memberships, remove}
     */
    public function index(ClaimProvisionedGrantsRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $user = $request->user('hook');
        $fingerprint = Arr::get($payload, 'device_id');

        // A removed user is served nothing and told to drop every company account; the
        // claim is skipped because it would bind a device and mark grants claimed.
        if ($user->trashed()) {
            $remove = $this->provisioning->removableOnOffboarding($user);

            return response()->json([
                'offboarded' => true,
                'accounts' => [],
                'memberships' => [],
                'remove' => $remove,
            ]);
        }

        $accounts = $this->provisioning->claim($user, $fingerprint);
        $memberships = $this->provisioning->memberships($user);
        $remove = $this->provisioning->removable($user);

        return response()->json([
            'accounts' => $accounts,
            'memberships' => $memberships,
            'remove' => $remove,
        ]);
    }

    /**
     * Confirm the CLI's reconcile. Accepts `{set_up:[{org_uuid}], removed:[{org_uuid}], device_id?}`;
     * also accepts the legacy `{accounts:[{org_uuid}]}` as `set_up` (old clients).
     *
     * @param  ConfirmProvisionedSetupRequest  $request  carries the hook-authenticated user and the validated body
     * @return JsonResponse {confirmed, deprovisioned}
     */
    public function confirm(ConfirmProvisionedSetupRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $user = $request->user('hook');

        // `set_up` falls back to the legacy `accounts` key for old clients. A removed user
        // may only report removals.
        $setUp = $user->trashed() ? [] : array_column($payload['set_up'] ?? $payload['accounts'] ?? [], 'org_uuid');
        $removed = array_column($payload['removed'] ?? [], 'org_uuid');
        $device = $this->resolver->resolve($user, Arr::get($payload, 'device_id'));

        // The client is the only party that sees a refresh-token deadline
        // between the server's own refreshes, so it reports what it saw.
        $expiring = collect($user->trashed() ? [] : $payload['expiring'] ?? [])
            ->map(fn (array $row): array => [
                'org_uuid' => $row['org_uuid'],
                'refresh_token_expires_at' => Carbon::createFromTimestampMs($row['refresh_token_expires_at']),
            ])
            ->all();

        $result = $this->provisioning->confirmSetup($user, $setUp, $removed, $device, $expiring);

        return response()->json($result);
    }
}
