<?php

namespace App\Http\Controllers\Api;

use App\Events\BossKilled;
use App\Events\BossSpawned;
use App\Events\FighterAgentCountChanged;
use App\Events\FighterAgentToolUsed;
use App\Events\FighterChargeCleared;
use App\Events\FighterCharging;
use App\Events\FighterJoined;
use App\Events\HitDealt;
use App\Http\Controllers\Controller;
use App\Models\Boss;
use App\Models\Event;
use App\Models\User;
use App\Services\AccountResolver;
use App\Services\Accounts\AccountMembershipRecorder;
use App\Services\Battlefield\ModelFlairResolver;
use App\Services\Client\ReleaseArtifacts;
use App\Services\DamageService;
use App\Services\Events\IncompleteUsageFlag;
use App\Services\Events\ModelUsageParser;
use App\Services\Events\TurnUsage;
use App\Services\Events\UsageLedgerService;
use App\Services\FighterChargingCache;
use App\Services\Pricing\EventCost;
use App\Services\Pricing\EventCostResolver;
use App\Services\Pricing\MissingModelRecorder;
use App\Services\Pricing\PricedUsage;
use App\Services\SubagentCountCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EventController extends Controller
{
    /**
     * The first hook version that reads a SubagentStop's OWN transcript.
     *
     * Every earlier hook computes tokens on every invocation from
     * `transcript_path`, which on a SubagentStop is the PARENT session's
     * file — so it reports the parent's last turn under the subagent's event.
     * That was harmless while the server ignored SubagentStop entirely; now
     * that the event counts, an un-upgraded hook would charge the same turn
     * again for every subagent dispatched. Those clients cannot upgrade
     * themselves either — the auto-update mechanism ships in the same release
     * — so the server has to refuse the value rather than wait for them.
     *
     * Read per request, never from `users.hook_version`: one developer can
     * run an upgraded laptop and an un-upgraded desktop, and the stored
     * column only remembers whichever reported last.
     *
     * Remove this guard once `users.hook_version` shows no one below it.
     *
     * @var int
     */
    private const int SUBAGENT_TOKENS_MIN_HOOK_VERSION = 5;

    public function __construct(
        private DamageService $damage,
        private ModelUsageParser $models,
        private ModelFlairResolver $flair,
        private ReleaseArtifacts $artifacts,
        private FighterChargingCache $chargingCache,
        private AccountResolver $accounts,
        private AccountMembershipRecorder $membership,
        private SubagentCountCache $subagentCounts,
        private EventCostResolver $costs,
        private MissingModelRecorder $missingModels,
        private IncompleteUsageFlag $incompleteUsage,
        private UsageLedgerService $usageLedger,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $level = DB::transactionLevel();

        try {
            return $this->ingest($request);
        } catch (\Throwable $exception) {
            // A ledger transaction left open by the failure must not commit a half-counted request.
            if (DB::transactionLevel() > $level) {
                DB::rollBack($level);
            }

            throw $exception;
        }
    }

    /**
     * Record one hook event: usage, presence, damage and the broadcasts that follow.
     *
     * @param  Request  $request  the authenticated hook request
     * @return JsonResponse
     */
    private function ingest(Request $request): JsonResponse
    {
        $user = $request->user('hook');
        $payload = $request->all();

        $accountEmail = $this->trimmedStringOrNull($payload['account_email'] ?? null);
        $accountSource = $this->trimmedStringOrNull($payload['account_source'] ?? null);
        $accountOrgId = $this->trimmedStringOrNull($payload['account_org_id'] ?? null);
        $provider = $request->query('provider', 'claude-code');
        $accountId = $this->accounts->resolve($accountOrgId, $accountEmail, $provider);
        $clientVersion = $this->trimmedStringOrNull($payload['client_version'] ?? null);
        $hookVersion = $this->trimmedStringOrNull($payload['hook_version'] ?? null);
        $customActivity = $this->trimmedStringOrNull($payload['custom_activity'] ?? null);

        $hookName = $payload['hook_event_name'] ?? 'unknown';
        $eventType = $this->normalizeEventType($hookName);
        // The ledger raises its high-water marks before the Event row exists, so its transaction
        // stays open until the Event is stored: a failure in between leaves the ledger untouched
        // and the hook's resend (it keeps its cursor on a non-2xx) still counts the usage.
        $isLedgerOpen = $this->countsThroughLedger($eventType, $payload);
        if ($isLedgerOpen) {
            DB::beginTransaction();
        }

        $usage = $this->resolveStopUsage($eventType, $payload, $user, $provider);
        $tokens = $usage?->tokens ?? 0;
        $model = $usage !== null ? $this->models->primaryModel($usage->modelTokens) : null;
        $pricedUsage = $usage !== null ? PricedUsage::fromTurn($provider, $model, $usage, $payload['session_id'] ?? null) : null;

        $flaggedUsage = $tokens > 0 ? $pricedUsage : null;
        $incompleteUsageAttributes = $this->incompleteUsage->attributesFor($user, $flaggedUsage, $accountId, $hookVersion);

        $user->forceFill([
            'last_event_at' => now(),
            'client_version' => $clientVersion ?? $user->client_version,
            'hook_version' => $hookVersion ?? $user->hook_version,
            ...$incompleteUsageAttributes,
        ])->save();

        if ($eventType === 'user-prompt-submit' || $eventType === 'pre-invocation') {
            $activity = $this->truncateActivity($customActivity ?? 'thinking…');
            $this->chargingCache->put($user->id, $activity);
            $this->dispatchSafely(new FighterCharging($user, $activity, $this->aliveBoss()));
        }

        if ($eventType === 'pre-tool-use') {
            $activity = $this->truncateActivity($customActivity ?? $this->summarizeToolUse($payload));
            $this->chargingCache->put($user->id, $activity);
            $this->dispatchSafely(new FighterCharging($user, $activity, $this->aliveBoss()));

            // "Task" is Claude Code CLI's name for a subagent dispatch;
            // "Agent" is what a Claude Agent SDK-based harness reports for
            // the identical concept instead — verified live 2026-09-22
            // against a real such harness, whose PreToolUse payload never
            // carries "Task" at all, so accepting only that name meant the
            // feature silently never fired there (SubagentStop still
            // counted, since it is unconditional — only this increment
            // depends on the tool name matching).
            //
            if (in_array($payload['tool_name'] ?? null, ['Task', 'Agent'], true)) {
                $result = $this->subagentCounts->recordDispatch($user->id);
                $this->dispatchSafely(new FighterAgentCountChanged($user, $result['count'], $result['seq']));
            }

            // Hook v7: a PreToolUse fired from INSIDE a subagent (not the
            // parent dispatching it) carries agent_id — a tool starting is
            // both a liveness signal, same as SubagentStop, and the "busy"
            // edge the minion's ring visual turns on for. A hook older than
            // v7 never sends this field, so $agentId is null and this is a
            // no-op for it — no warning, no forced update, see FighterAgentToolUsed.
            // recordActivity returns null on the (overwhelmingly common,
            // now high-frequency) refresh/claim branches, so this only ever
            // re-broadcasts FighterAgentCountChanged on the rare branch that
            // actually changes the total — see that method's own docblock.
            $agentId = $this->resolveAgentId($payload);
            if ($agentId !== null) {
                $result = $this->subagentCounts->recordActivity($user->id, $agentId);
                if ($result !== null) {
                    $this->dispatchSafely(new FighterAgentCountChanged($user, $result['count'], $result['seq']));
                }
                $this->dispatchSafely(new FighterAgentToolUsed($user, $agentId, true));
            }
        }

        if ($eventType === 'post-tool-use') {
            // The "busy" edge's other half: the same tool call's own
            // completion. Also a liveness refresh, same reasoning as
            // PreToolUse above — old hooks never send agent_id, so this
            // stays a no-op for them.
            $agentId = $this->resolveAgentId($payload);
            if ($agentId !== null) {
                $result = $this->subagentCounts->recordActivity($user->id, $agentId);
                if ($result !== null) {
                    $this->dispatchSafely(new FighterAgentCountChanged($user, $result['count'], $result['seq']));
                }
                $this->dispatchSafely(new FighterAgentToolUsed($user, $agentId, false));
            }
        }

        if ($eventType === 'session-start') {
            $this->dispatchSafely(new FighterJoined($user, $this->aliveBoss()));
        }

        if ($eventType === 'subagent-stop') {
            // No longer a decrement: a single subagent can fire more than
            // one SubagentStop-shaped event over its own lifetime (verified
            // live 2026-09-23 — the harness backgrounding one of ITS tool
            // calls ends that turn early, same as any other subagent turn
            // boundary). This just refreshes/claims its presence row like
            // any other activity signal; subagents:sweep-idle is what
            // actually removes it, once nothing at all has arrived from it
            // for game.subagent_idle_seconds. recordActivity returns null
            // when this call didn't change the total (see its own docblock)
            // — no point broadcasting a no-op count.
            $agentId = $this->resolveAgentId($payload);
            if ($agentId !== null) {
                $result = $this->subagentCounts->recordActivity($user->id, $agentId);
                if ($result !== null) {
                    $this->dispatchSafely(new FighterAgentCountChanged($user, $result['count'], $result['seq']));
                }
            }
        }

        // A parent Stop deliberately does NOT touch the agent count. The
        // original design reset a session's leftover here on the assumption
        // that Task dispatch is synchronous with the parent turn — true for
        // Claude Code CLI's own Task tool, false for a Claude Agent SDK-based
        // harness, where a dispatched subagent can keep running across
        // several of the parent's own turns, each still ending in its own
        // Stop for the same session_id. Verified live 2026-09-22 on staging:
        // that reset silently zeroed out genuinely-still-running subagents,
        // vanishing the whole minion swarm mid-dispatch. SubagentStop's own
        // decrement (still per-session, still floored at 0) plus the cache
        // TTL are the only correction paths now — see SubagentCountCache.

        if ($eventType === 'stop' || $eventType === 'subagent-stop') {
            // Trackers that only emit Stop events (claude.ai, cowork) carry no
            // pre-action signal, so surface a persistent source label as their
            // charging activity instead of clearing the bubble outright.
            $activityLabel = $this->providerActivityLabel($provider);

            if ($isLedgerOpen && $tokens <= 0) {
                DB::commit();
            }

            if ($tokens > 0) {
                $boss = $this->aliveBoss();
                $cost = $this->resolveCost($pricedUsage);

                Event::create([
                    'user_id' => $user->id,
                    'boss_id' => $boss?->id,
                    'provider' => $provider,
                    'model' => $model,
                    'tokens' => $tokens,
                    'input_tokens' => $usage?->inputTokens ?? 0,
                    'cache_creation_input_tokens' => $usage?->cacheCreationInputTokens ?? 0,
                    'cache_read_input_tokens' => $usage?->cacheReadInputTokens ?? 0,
                    'cost_micro_usd' => $cost->microUsd,
                    'session_id' => $payload['session_id'] ?? null,
                    'account_id' => $accountId,
                    'account_email' => $accountEmail,
                    'account_source' => $accountSource,
                    'account_org_id' => $accountOrgId,
                ]);

                if ($isLedgerOpen) {
                    DB::commit();
                }

                if ($cost->missingModel !== null) {
                    rescue(fn () => $this->missingModels->record($cost->missingModel), report: true);
                }

                try {
                    if ($accountId !== null) {
                        $this->membership->record($user->id, $accountId);
                    }
                } catch (\Throwable) {
                    // Membership recording is best-effort — it must never break ingest.
                }

                $result = $this->damage->apply($user, $tokens);

                foreach ($result->killedBosses as $killed) {
                    $this->dispatchSafely(new BossKilled($killed, $user));
                }

                if (! empty($result->killedBosses)) {
                    $this->dispatchSafely(new BossSpawned($result->boss));
                }

                $flairDecision = $this->flair->resolve($model);
                $this->dispatchSafely(new HitDealt(
                    $user,
                    $tokens,
                    $result->boss,
                    $model,
                    $flairDecision?->flair,
                    $flairDecision?->durationMs,
                    $flairDecision?->color,
                    $usage?->inputTokens ?? 0,
                    $usage?->cacheCreationInputTokens ?? 0,
                    $usage?->cacheReadInputTokens ?? 0,
                ));

                if ($activityLabel !== null) {
                    // Dispatched after HitDealt: the client clears the charge
                    // when the attack lands, so re-set the bubble afterwards.
                    $this->chargingCache->put($user->id, $activityLabel);
                    $this->dispatchSafely(new FighterCharging($user, $activityLabel, $result->boss));
                } else {
                    $this->chargingCache->forget($user->id);
                }
            } else {
                // Nothing to damage with — clear the charging visual only.
                // FighterChargeCleared (not FighterIdled) because this is a
                // routine "no tokens this turn" case, not genuine idleness —
                // FighterIdled fully removes the fighter client-side.
                $this->chargingCache->forget($user->id);
                $this->dispatchSafely(new FighterChargeCleared($user));
            }
        }

        return response()->json(array_filter([
            'ok' => true,
            'hook_version' => config('token_slayer.hook_version'),
            'install_sha256' => $this->artifacts->digest('install-script'),
            'install_ps1_sha256' => $this->artifacts->digest('install-script-ps1'),
            'wheel_sha256' => $this->artifacts->wheelDigest(),
            'paused' => config('token_slayer.updates_paused'),
        ], fn (mixed $value): bool => $value !== null), 201);
    }

    /**
     * Price a turn without ever failing ingest: a lookup error is reported
     * and the turn is stored unpriced, its model queued (when the turn is
     * complete) so the hourly missing-model fill prices it later.
     *
     * @param  ?PricedUsage  $pricedUsage  the turn's token counts, null for a non-Stop event
     * @return EventCost
     */
    private function resolveCost(?PricedUsage $pricedUsage): EventCost
    {
        if ($pricedUsage === null) {
            return new EventCost(null, null);
        }

        $isPriceable = $pricedUsage->isPricedProvider() && $pricedUsage->hasFullData();
        $fallback = new EventCost(null, $isPriceable ? $pricedUsage->model : null);

        return rescue(fn (): EventCost => $this->costs->resolve($pricedUsage), $fallback, report: true);
    }

    private function aliveBoss(): ?Boss
    {
        return Boss::where('status', 'alive')->orderByDesc('number')->first();
    }

    /**
     * Persistent charging-bubble label for trackers that only emit Stop events
     * and therefore have no per-action activity to show. Returns null for
     * providers (e.g. claude-code) whose charging state is managed elsewhere.
     */
    private function providerActivityLabel(string $provider): ?string
    {
        return match ($provider) {
            'claude-ai' => 'claude.ai',
            'cowork' => 'cowork',
            default => null,
        };
    }

    private function normalizeEventType(string $hookName): string
    {
        return strtolower(preg_replace('/([a-z])([A-Z])/', '$1-$2', $hookName));
    }

    /**
     * Build a privacy-safe "what is the agent doing" label from a PreToolUse
     * payload. Only the tool name is ever surfaced by default — no command
     * text, file paths, search patterns, or URLs, since the charging bubble
     * is visible to everyone watching the battlefield. A client-supplied
     * `custom_activity` payload field always takes priority over this and
     * is applied by the caller before this method is reached.
     *
     * @param  array<string, mixed>  $payload
     */
    private function summarizeToolUse(array $payload): string
    {
        $tool = (string) ($payload['tool_name'] ?? 'tool');

        if (str_starts_with($tool, 'mcp__')) {
            $segments = explode('__', $tool, 3);

            if (($segments[1] ?? '') !== '') {
                return $this->truncateActivity('MCP: '.$segments[1]);
            }
        }

        $label = match ($tool) {
            'Bash', 'BashOutput', 'KillShell', 'run_command' => 'Bash',
            'Read', 'read_file', 'view_file' => 'Read file',
            'Edit', 'Write', 'MultiEdit', 'NotebookEdit', 'write_file', 'write_to_file', 'replace_file_content', 'multi_replace_file_content' => 'Edit file',
            'Grep', 'grep_search', 'Glob' => 'Search',
            'WebFetch', 'WebSearch' => 'Web',
            'Task' => 'Agent',
            'TodoWrite' => 'TodoWrite',
            default => $tool,
        };

        return $this->truncateActivity($label);
    }

    /**
     * Truncate a charging-bubble activity label to a display-friendly
     * length, appending an ellipsis when truncation occurs. Applied to both
     * default tool-name labels and client-supplied `custom_activity` values.
     *
     * @param  string  $activity
     * @return string
     */
    private function truncateActivity(string $activity): string
    {
        return mb_strlen($activity) > 40 ? mb_substr($activity, 0, 39).'…' : $activity;
    }

    /**
     * Whether a Stop's usage goes through the ledger, which needs a transaction around the Event.
     *
     * @param  string  $eventType  the normalized hook event name
     * @param  array<string, mixed>  $payload  the raw hook payload
     * @return bool
     */
    private function countsThroughLedger(string $eventType, array $payload): bool
    {
        return ($eventType === 'stop' || $eventType === 'subagent-stop') && array_key_exists('messages', $payload);
    }

    /**
     * Resolve a Stop or SubagentStop event's usage from its payload. The hook
     * computes both the token total and the per-model split on the machine
     * that owns the transcript (the subagent's own transcript for
     * SubagentStop), so the server never opens a file and needs no retry
     * loop — the old server-side fallback only ever ran when the hook host
     * and the server were the same machine, and `transcript_path` is no
     * longer sent.
     *
     * A payload with `messages` (hook 8) is counted by the usage ledger, and
     * its `tokens` field is ignored.
     *
     * @param  string  $eventType  the normalized hook event name
     * @param  array<string, mixed>  $payload  the raw hook payload
     * @param  User  $user  the user whose hook sent it
     * @param  string  $provider  the provider the hook reports for
     * @return ?TurnUsage null for anything that is not a Stop/SubagentStop event
     */
    private function resolveStopUsage(string $eventType, array $payload, User $user, string $provider): ?TurnUsage
    {
        if ($eventType !== 'stop' && $eventType !== 'subagent-stop') {
            return null;
        }

        if ($eventType === 'subagent-stop' && ! $this->reportsItsOwnSubagentTranscript($payload)) {
            return null;
        }

        if (array_key_exists('messages', $payload)) {
            return $this->usageLedger->record($user, $provider, $payload['messages']);
        }

        return TurnUsage::fromPayload($payload, $this->models);
    }

    /**
     * Whether this payload came from a hook new enough for its SubagentStop
     * token count to mean the subagent's own usage.
     *
     * `hook_version` is the only field that appears exactly with such a hook —
     * every other field it sends, an older hook sends too. It is also the
     * only one always present: the payload is filtered through
     * `with_entries(select(.value != null))` before it leaves the machine, so
     * `models` can legitimately be absent from a new hook's event.
     *
     * @param  array<string, mixed>  $payload  the raw hook payload
     * @return bool
     */
    private function reportsItsOwnSubagentTranscript(array $payload): bool
    {
        $version = $payload['hook_version'] ?? null;

        return is_numeric($version) && (int) $version >= self::SUBAGENT_TOKENS_MIN_HOOK_VERSION;
    }

    /**
     * Broadcasts are best-effort: the damage transaction has already committed,
     * so a downed websocket or misconfigured driver must not 500 the hook.
     */
    private function dispatchSafely(object $event): void
    {
        rescue(fn () => event($event));
    }

    /**
     * The specific subagent this event belongs to, or null for an event with
     * no subagent context at all (a top-level PreToolUse, or a hook too old
     * to report either shape below).
     *
     * Reads it two ways: a real top-level `agent_id` field, when present —
     * hook v7 added it to the payload whitelist (install-script.blade.php),
     * so PreToolUse/PostToolUse fired from *inside* a subagent's own
     * execution now carry it directly, same as SubagentStop. Falls back to
     * parsing it out of a SubagentStop's own `session_id` (the install
     * script's jq folds it in as "parent_session_id:agent_id") only for a
     * hook older than v7, which never populates the top-level field at all —
     * that fallback only ever applied to SubagentStop, since PreToolUse/
     * PostToolUse simply carried nothing identifiable pre-v7.
     *
     * @param  array<string, mixed>  $payload
     * @return ?string
     */
    private function resolveAgentId(array $payload): ?string
    {
        $agentId = $this->trimmedStringOrNull($payload['agent_id'] ?? null);
        if ($agentId !== null) {
            return $agentId;
        }

        $sessionId = $this->trimmedStringOrNull($payload['session_id'] ?? null);
        if ($sessionId !== null && str_contains($sessionId, ':')) {
            return $this->trimmedStringOrNull(explode(':', $sessionId, 2)[1] ?? null);
        }

        return null;
    }

    /**
     * Normalize an incoming payload string: trimmed non-empty string or null.
     *
     * @param  mixed  $value
     * @return ?string
     */
    private function trimmedStringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 255);
    }
}
