<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_notification_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('recipient', 320);
            $table->string('idempotency_key', 128);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            // The durable uniqueness boundary is the important part of the
            // idempotency guarantee. Redis/cache eviction can no longer make
            // a retry send the same recipient twice for the same task.
            $table->unique(['task_id', 'recipient']);
            $table->unique('idempotency_key');
            $table->index(['task_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_notification_receipts');
    }
};
