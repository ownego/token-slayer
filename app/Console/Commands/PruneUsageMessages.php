<?php

namespace App\Console\Commands;

use App\Models\UsageMessage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prunes usage-ledger rows nobody has raised within the retention window. A hook sends no
 * message older than 29 days, so a pruned row can no longer be sent again. Aggregates are untouched: they derive from `events`.
 */
#[Signature('usage-ledger:prune-messages')]
#[Description('Delete usage ledger rows not raised within the retention window')]
class PruneUsageMessages extends Command
{
    /**
     * Delete every row last raised before the retention window and report how many went.
     *
     * @return int the command exit code
     */
    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('token_slayer.usage_ledger.retention_days'));

        $deleted = UsageMessage::query()->where('updated_at', '<', $cutoff)->delete();

        $this->info("pruned {$deleted} usage ledger rows");

        return self::SUCCESS;
    }
}
