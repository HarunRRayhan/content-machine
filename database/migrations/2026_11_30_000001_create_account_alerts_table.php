<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per publishing account that needs attention (PostSyncer or SocialReins), open until
 * the account is healthy again. `account_key` is unique so a repeat check updates the row
 * instead of raising the alert a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('account_key');
            $table->string('source');
            $table->string('platform');
            $table->string('handle');
            $table->string('provider_workspace');
            $table->string('severity');
            $table->text('reason')->nullable();
            $table->string('reconnect_url');
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('notified_at')->nullable();
            $table->string('notified_severity')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'account_key']);
            $table->index(['workspace_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_alerts');
    }
};
