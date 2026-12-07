<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('video_series', function (Blueprint $table): void {
            // SocialReins set id => {list_id, generation, error, error_at, linked_at}: the
            // SocialReins list this series has in that set. A set-limited token makes a list
            // of its own set, which holds only that set's posts, so a series published in two
            // languages (two sets) has one list in each.
            $table->json('socialreins_lists')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('video_series', function (Blueprint $table): void {
            $table->dropColumn('socialreins_lists');
        });
    }
};
