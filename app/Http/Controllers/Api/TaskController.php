<?php

namespace App\Http\Controllers\Api;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Resources\TaskLogResource;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use RuntimeException;

class TaskController extends Controller
{
    public function __construct(private readonly TaskService $taskService) {}

    /**
     * GET /api/tasks — filterable, paginated, sorted list of the current
     * user's tasks. Always scoped by user_id first (uses the
     * [user_id, status]/[user_id, type]/[user_id, priority]/[user_id, created_at]
     * composite indexes from the migration) and paginates with a cursor-
     * free offset paginator capped at 100/page, so we never load the
     * full table into memory (requirement 12).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(array_column(TaskStatus::cases(), 'value'))],
            'type' => ['sometimes', 'string', Rule::in(TaskType::values())],
            'priority' => ['sometimes', 'string', Rule::in(array_column(TaskPriority::cases(), 'value'))],
            'search' => ['sometimes', 'string', 'max:255'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'sort' => ['sometimes', 'string', Rule::in(['created_at', '-created_at', 'priority', '-priority', 'status', '-status'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $request->user()->tasks()->getQuery();

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (! empty($validated['priority'])) {
            $query->where('priority', $validated['priority']);
        }

        if (! empty($validated['search'])) {
            $query->where('title', 'like', '%'.$validated['search'].'%');
        }

        if (! empty($validated['from'])) {
            $query->where('created_at', '>=', $validated['from']);
        }

        if (! empty($validated['to'])) {
            $query->where('created_at', '<=', $validated['to']);
        }

        $sort = $validated['sort'] ?? '-created_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $query->orderBy($column, $direction)->orderBy('id', $direction);

        $perPage = $validated['per_page'] ?? 15;

        return TaskResource::collection($query->paginate($perPage)->withQueryString());
    }

    /**
     * POST /api/tasks — validates, writes one row, dispatches a job, and
     * returns immediately. See TaskService::create; the expensive work
     * never touches this request/response cycle (requirement 16).
     */
    public function store(StoreTaskRequest $request): JsonResponse
    {
        $task = $this->taskService->create($request->user(), $request->validated());

        return response()->json([
            ...((new TaskResource($task))->resolve($request)),
            'message' => 'Task queued successfully.',
        ], 201);
    }

    public function show(Task $task): TaskResource
    {
        // $task is already scoped to the authenticated user by
        // Task::resolveRouteBinding(); a mismatched id 404s before we
        // ever reach this method (requirement 18: user isolation).
        return new TaskResource($task);
    }

    public function logs(Task $task): AnonymousResourceCollection
    {
        return TaskLogResource::collection($task->logs()->paginate(50));
    }

    public function cancel(Task $task): JsonResponse
    {
        try {
            $task = $this->taskService->cancel($task);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            ...((new TaskResource($task))->resolve(request())),
            'message' => 'Task cancellation processed.',
        ]);
    }

    public function retry(Task $task): JsonResponse
    {
        try {
            $task = $this->taskService->retry($task);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            ...((new TaskResource($task))->resolve(request())),
            'message' => 'Task re-queued for processing.',
        ]);
    }
}
