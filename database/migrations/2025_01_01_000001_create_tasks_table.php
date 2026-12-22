<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            // ULID: sortable by creation time (unlike UUIDv4) and safe to
            // expose publicly (unlike an incrementing integer, which would
            // let a client enumerate other users' task IDs).
            $table->ulid('id')->primary();

            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('type', 64);
            $table->string('title');
            $table->json('payload')->nullable();

            $table->string('status', 20)->default('pending');
            $table->string('priority', 20)->default('normal');

            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(3);
            $table->unsignedTinyInteger('progress')->default(0);

            // Deterministic key derived from the task (see Task::idempotency_key
            // usage in TaskService) so that re-processing the same task -
            // whether via automatic queue retry or a manual /retry call -
            // never performs the underlying side effect twice.
            $table->string('idempotency_key', 64)->nullable()->unique();

            // Cooperative-cancellation flag: a task that is already
            // "processing" cannot be killed instantly (the worker owns it),
            // so cancellation sets this flag and the processor checks it
            // between units of work. See ProcessTaskJob.
            $table->boolean('cancel_requested')->default(false);

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // Every list request is scoped to the current user and almost
            // always filters/sorts by one or more of these columns, so a
            // composite index keeps GET /api/tasks fast without loading
            // the whole table (see TaskController::index / requirement 12).
            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'type']);
            $table->index(['user_id', 'priority']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'priority']);
            // Used by the stale-task cleanup scheduled command to quickly
            // find tasks stuck in "processing" past a threshold.
            $table->index(['status', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
