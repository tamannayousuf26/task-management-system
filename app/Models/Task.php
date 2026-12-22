<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use Database\Factories\TaskFactory;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Task extends Model
{
    use HasFactory, HasUlids, SoftDeletes;

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'payload',
        'status',
        'priority',
        'attempts',
        'max_attempts',
        'progress',
        'idempotency_key',
        'cancel_requested',
        'started_at',
        'completed_at',
        'failed_at',
        'error_message',
    ];

    protected $casts = [
        'type' => TaskType::class,
        'status' => TaskStatus::class,
        'priority' => TaskPriority::class,
        'payload' => 'array',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'progress' => 'integer',
        'cancel_requested' => 'boolean',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => 'pending',
        'priority' => 'normal',
        'attempts' => 0,
        'max_attempts' => 3,
        'progress' => 0,
        'cancel_requested' => false,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(TaskLog::class)->latest('id');
    }

    public function notificationReceipts(): HasMany
    {
        return $this->hasMany(TaskNotificationReceipt::class);
    }

    /**
     * Scope tasks to those owned by the given (or currently authenticated)
     * user. Used both explicitly in queries and by resolveRouteBinding()
     * below to guarantee a user can never load another user's task.
     */
    public function scopeOwnedBy($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, TaskStatus::cancellable(), true);
    }

    public function isRetryable(): bool
    {
        return in_array($this->status, TaskStatus::retryable(), true);
    }

    /**
     * Route model binding scoped to the authenticated user. If the task
     * exists but belongs to someone else, we deliberately behave exactly
     * as if it did not exist (404) instead of leaking existence via 403 —
     * this satisfies the "must never access another user's task by
     * guessing the ID" requirement.
     */
    public function resolveRouteBinding($value, $field = null): ?UrlRoutable
    {
        $query = $this->where($field ?? $this->getRouteKeyName(), $value);

        if ($userId = optional(request()->user())->id) {
            $query->where('user_id', $userId);
        }

        return $query->first();
    }
}
