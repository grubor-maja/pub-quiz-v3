<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A record of what the Instagram scraper did, readable from a database UI.
     *
     * In November 2026 every sync failed for two weeks with an invalid Apify
     * token and nobody noticed, because the only trace was a line in a log file
     * that a container restart then threw away. One row per sync run and one
     * per Apify call makes "did it run, and what happened" a query.
     */
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // scheduler / manual / api
            $table->string('trigger', 16);
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
            // running / ok / partial / failed
            $table->string('status', 16)->default('running');
            $table->unsignedInteger('orgs_total')->default(0);
            $table->unsignedInteger('orgs_ok')->default(0);
            $table->unsignedInteger('orgs_failed')->default(0);
            $table->unsignedInteger('posts_fetched')->default(0);
            $table->unsignedInteger('quizzes_created')->default(0);
            $table->unsignedInteger('quizzes_updated')->default(0);
            $table->unsignedInteger('posts_skipped')->default(0);
            $table->string('error_summary', 1000)->nullable();

            $table->index('started_at');
            $table->index('status');
        });

        Schema::create('apify_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('sync_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            $table->foreignUuid('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('handle');
            $table->string('actor_id', 64);
            // sync / profile / admin_preview / test
            $table->string('purpose', 16);
            $table->unsignedInteger('requested_limit');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            // ok / empty / restricted / auth_failed / no_credit / rate_limited / http_error / timeout / exception
            $table->string('outcome', 16);
            $table->unsignedInteger('items_returned')->default(0);
            $table->unsignedInteger('posts_kept')->default(0);
            $table->string('error_message', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index('outcome');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apify_calls');
        Schema::dropIfExists('sync_runs');
    }
};
