<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;

/**
 * Defense-in-depth alongside Task::resolveRouteBinding(): even if a task
 * ever reaches a controller method through a path other than route-model
 * binding (e.g. a future admin endpoint, a queued job, a test), these
 * checks independently guarantee user isolation (requirement 18).
 */
class TaskPolicy
{
    public function view(User $user, Task $task): bool
    {
        return $user->id === $task->user_id;
    }

    public function cancel(User $user, Task $task): bool
    {
        return $user->id === $task->user_id && $task->isCancellable();
    }

    public function retry(User $user, Task $task): bool
    {
        return $user->id === $task->user_id && $task->isRetryable();
    }
}
