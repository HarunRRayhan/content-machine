<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive-only: one polymorphic table for in-flight publish checkpoints.
     * Row identity is a stable slot + a monotonically growing sequence per
     * subject; the payload hash is a separate column so a re-plan that
     * refreshes signed media URLs does not change the row key (D-01/D-07).
     */
    public function up(): void
    {
        Schema::create('publish_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('subject_type', 10);
            $table->unsignedBigInteger('subject_id');
            // 'postsyncer' or 'socialreins' — one table for both providers (D-03).
            $table->string('provider', 16);
            $table->unsignedSmallInteger('slot');
            $table->unsignedSmallInteger('sequence');
            $table->string('state', 20)->default('pending');
            $table->string('phase', 20)->nullable();
            $table->string('payload_hash', 64);
            $table->string('lease_token')->nullable();
            $table->string('run_token')->nullable();
            $table->unsignedSmallInteger('poll_attempt')->default(0);
            $table->text('error')->nullable();
            $table->json('request')->nullable();
            $table->timestamps();

            // The DB-level duplicate-delivery guard. A replay of the same
            // (workspace, subject, slot, sequence) cannot insert a second row.
            $table->unique(
                ['workspace_id', 'subject_type', 'subject_id', 'slot', 'sequence'],
                'publish_groups_slot_sequence_unique',
            );
            // Workspace-scoped group queries: every row is filtered by the
            // workspace id derived from the subject (T-3-05).
            $table->index(
                ['workspace_id', 'subject_type', 'subject_id'],
                'publish_groups_subject_index',
            );
        });
    }

    public function down(): void
    {
        // Additive-only migration: the table is deliberately left in place.
    }
};
