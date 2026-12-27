<?php

namespace App\Services\Events;

use App\Models\UsageMessage;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Counts the usage a hook reports once per API message: it keeps the highest usage seen per
 * message and returns only the increase, so a message sent again adds nothing twice.
 */
class UsageLedgerService
{
    /**
     * Widest message id accepted, matching the `usage_messages.message_id` column.
     *
     * @var int
     */
    private const int MAX_ID_LENGTH = 128;

    /**
     * Widest provider accepted, matching the `usage_messages.provider` column.
     *
     * @var int
     */
    private const int MAX_PROVIDER_LENGTH = 32;

    /**
     * Largest count kept for one field of one message. A real message is orders of magnitude
     * below it; the cap only stops a forged value overflowing the column.
     *
     * @var int
     */
    private const int MAX_COUNT = 1_000_000_000;

    /**
     * Rows written or read per query, so a large payload stays under the database's bind limit.
     *
     * @var int
     */
    private const int CHUNK_SIZE = 200;

    /**
     * The fields of one message entry and the ledger column each one fills.
     *
     * @var array<string, string>
     */
    private const array COUNT_COLUMNS = [
        'out' => 'output_tokens',
        'in' => 'input_tokens',
        'cc' => 'cache_creation_input_tokens',
        'cr' => 'cache_read_input_tokens',
    ];

    /**
     * Build the service.
     *
     * @param  ModelUsageParser  $models  sanitises the per-model split of the increase
     */
    public function __construct(private ModelUsageParser $models) {}

    /**
     * Record a hook's messages and return the usage that is new.
     *
     * @param  User  $user  the user whose hook sent them
     * @param  string  $provider  the provider the hook reports for
     * @param  mixed  $messages  the raw `messages` list of the hook payload
     * @return TurnUsage the increase over what the ledger already held
     */
    public function record(User $user, string $provider, mixed $messages): TurnUsage
    {
        $incoming = strlen($provider) > self::MAX_PROVIDER_LENGTH ? [] : $this->collect($messages);

        if ($incoming === []) {
            return new TurnUsage(0, []);
        }

        return DB::transaction(fn (): TurnUsage => $this->raise($user, $provider, $incoming));
    }

    /**
     * Reduce the raw list to message id => the largest value of each field.
     *
     * @param  mixed  $messages  the raw `messages` list
     * @return array<string, array{model: ?string, out: int, in: int, cc: int, cr: int}>
     */
    private function collect(mixed $messages): array
    {
        if (! is_array($messages)) {
            return [];
        }

        $collected = [];

        foreach (array_slice($messages, 0, (int) config('token_slayer.usage_ledger.max_messages')) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = Arr::get($entry, 'id');

            if (! $this->isUsableId($id)) {
                continue;
            }

            $current = $collected[$id] ?? ['model' => null, 'out' => 0, 'in' => 0, 'cc' => 0, 'cr' => 0];

            foreach (array_keys(self::COUNT_COLUMNS) as $field) {
                $current[$field] = max($current[$field], $this->count(Arr::get($entry, $field)));
            }

            $current['model'] = $this->modelOf(Arr::get($entry, 'model')) ?? $current['model'];
            $collected[$id] = $current;
        }

        return $collected;
    }

    /**
     * Whether a value can be stored as a message id: a printable string that fits the column.
     *
     * @param  mixed  $id  the `id` of one entry
     * @return bool
     */
    private function isUsableId(mixed $id): bool
    {
        return is_string($id)
            && strlen($id) <= self::MAX_ID_LENGTH
            && preg_match('/\A[\x21-\x7E]+\z/', $id) === 1;
    }

    /**
     * A count from the payload as a non-negative integer, zero for anything else.
     *
     * @param  mixed  $value  one count field
     * @return int
     */
    private function count(mixed $value): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) ? min(max($value, 0), self::MAX_COUNT) : 0;
    }

    /**
     * The model id of one entry when the model parser would keep it.
     *
     * @param  mixed  $model  the `model` of one entry
     * @return ?string
     */
    private function modelOf(mixed $model): ?string
    {
        if (! is_string($model)) {
            return null;
        }

        $kept = array_keys($this->models->sanitize([$model => 1]));

        return $kept[0] ?? null;
    }

    /**
     * Raise the stored high-water marks to the incoming values, under a row lock, and sum what
     * rose. Must run inside a transaction.
     *
     * @param  User  $user  the user whose hook sent them
     * @param  string  $provider  the provider the hook reports for
     * @param  array<string, array{model: ?string, out: int, in: int, cc: int, cr: int}>  $incoming
     * @return TurnUsage
     */
    private function raise(User $user, string $provider, array $incoming): TurnUsage
    {
        $this->ensureRows($user, $provider, $incoming);

        $modelTokens = [];
        $totals = ['out' => 0, 'in' => 0, 'cc' => 0, 'cr' => 0];

        foreach (array_chunk(array_map('strval', array_keys($incoming)), self::CHUNK_SIZE) as $ids) {
            $rows = UsageMessage::query()
                ->where('user_id', $user->id)
                ->where('provider', $provider)
                ->whereIn('message_id', $ids)
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                $entry = $incoming[$row->message_id];
                $changes = [];

                foreach (self::COUNT_COLUMNS as $field => $column) {
                    $increase = max($entry[$field] - $row->{$column}, 0);
                    $totals[$field] += $increase;

                    if ($increase > 0) {
                        $changes[$column] = $entry[$field];
                    }
                }

                if ($changes === []) {
                    continue;
                }

                if ($entry['model'] !== null && isset($changes['output_tokens'])) {
                    $modelTokens[$entry['model']] = ($modelTokens[$entry['model']] ?? 0) + $changes['output_tokens'] - $row->output_tokens;
                }

                $row->update([...$changes, 'model' => $entry['model'] ?? $row->model]);
            }
        }

        return new TurnUsage(
            $totals['out'],
            $this->models->sanitize($modelTokens),
            $totals['in'],
            $totals['cc'],
            $totals['cr'],
            true,
        );
    }

    /**
     * Make sure a row exists for every incoming id, so the locking read sees all of them and
     * two requests inserting the same message cannot both count it.
     *
     * @param  User  $user  the user whose hook sent them
     * @param  string  $provider  the provider the hook reports for
     * @param  array<string, array<string, mixed>>  $incoming
     * @return void
     */
    private function ensureRows(User $user, string $provider, array $incoming): void
    {
        $now = now();

        foreach (array_chunk(array_map('strval', array_keys($incoming)), self::CHUNK_SIZE) as $ids) {
            $rows = array_map(fn (string $id): array => [
                'user_id' => $user->id,
                'provider' => $provider,
                'message_id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ], $ids);

            UsageMessage::query()->insertOrIgnore($rows);
        }
    }
}
