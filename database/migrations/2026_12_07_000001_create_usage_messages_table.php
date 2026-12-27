<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per API message a hook reported: the highest usage seen for it, so a message sent
     * again, or sent first half written, adds only what is new to the events ledger. Rows that
     * already exist need no backfill: the table starts empty and the hook skips what older hooks
     * reported.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('usage_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('message_id', 128);
            $table->string('model', 64)->nullable();
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('cache_creation_input_tokens')->default(0);
            $table->unsignedBigInteger('cache_read_input_tokens')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'provider', 'message_id']);
            $table->index('updated_at');
        });
    }

    /**
     * Drop the table.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('usage_messages');
    }
};
