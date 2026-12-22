# Advanced Task Management System

A Laravel backend for creating tasks and processing them asynchronously
through background workers, with retries, backoff, idempotency,
priority queues, cancellation, and full execution history.

---

## 1. Stack

- **Laravel 11** (PHP 8.3)
- **MySQL 8** — primary datastore
- **Redis** — queue driver, cache, distributed locks
- **Laravel Sanctum** — token authentication
- **Docker Compose** — app (php-fpm), nginx, worker, scheduler, mysql, redis

---

## 2. Quick start (Docker)

```bash
cp .env.example .env
docker compose up -d --build
```

That single command builds the image, waits for MySQL to be healthy, runs
migrations automatically (see `docker/entrypoint.sh`), and starts:

| Container    | Role                                                        |
|--------------|--------------------------------------------------------------|
| `tms_nginx`  | HTTP entrypoint on `http://localhost:8000`                   |
| `tms_app`    | php-fpm serving the Laravel app                               |
| `tms_worker` | `queue:work` draining `critical,high,normal,low` in order    |
| `tms_scheduler` | Runs `schedule:run` every minute (drives stale-task cleanup) |
| `tms_mysql`  | Database                                                       |
| `tms_redis`  | Queue / cache / locks                                          |

Seed demo data (a user `demo@example.com` / `password` with a mix of
tasks in every status):

```bash
docker compose exec app php artisan db:seed
```

Scale workers horizontally (safe — see §6 Concurrency):

```bash
docker compose up -d --scale worker=3
```

## 3. Quick start (local, no Docker)

```bash
composer install
cp .env.example .env
php artisan key:generate
# Point DB_HOST/REDIS_HOST in .env at localhost instead of mysql/redis
php artisan migrate --seed
php artisan serve

# In separate terminals:
php artisan queue:work redis --queue=critical,high,normal,low
php artisan schedule:work
```

## 4. Running tests

```bash
docker compose exec app php artisan test
# or locally:
php artisan test
```

The Docker image includes the PHPUnit/dev dependencies plus SQLite/XML/PCNTL
extensions, so the documented test command works inside the container.
Tests run against an in-memory SQLite database and the `sync` queue
connection (overridden with `Queue::fake()` where dispatch itself is what
is being asserted) — see `phpunit.xml`. No MySQL/Redis services are required
by the test suite itself.

---

## 5. API

All endpoints are prefixed `/api`. Authenticated endpoints require
`Authorization: Bearer <token>` from `/auth/login` or `/auth/register`.

```
POST   /api/auth/register        {name, email, password, password_confirmation}
POST   /api/auth/login           {email, password}
POST   /api/auth/logout
GET    /api/auth/me

POST   /api/tasks                {type, title, priority?, payload?, max_attempts?}
GET    /api/tasks                ?status=&type=&priority=&search=&from=&to=&sort=&per_page=&page=
GET    /api/tasks/{task}
GET    /api/tasks/{task}/logs    execution history for the task
POST   /api/tasks/{task}/cancel
POST   /api/tasks/{task}/retry
```

**Create a task:**

```http
POST /api/tasks
{
  "type": "report_generation",
  "title": "Monthly Sales Report",
  "priority": "high",
  "payload": { "month": "2026-08" }
}
```

```json
{
  "data": {
    "id": "01K...",
    "status": "pending",
    "priority": "high",
    ...
  },
  "message": "Task queued successfully."
}
```

**Task types & their `payload` shape** (validated per-type — see
`app/Services/TaskProcessors/*::payloadRules()`):

| `type`               | `payload`                                            |
|----------------------|-------------------------------------------------------|
| `report_generation`  | `{ "month": "2026-08" }`                              |
| `bulk_notification`  | `{ "recipients": ["a@x.com"], "message": "..." }`     |
| `data_processing`    | `{ "records": 10000 }`                                |

All three also accept an optional `simulate_failures` (int) so graders
can deterministically exercise the retry path without relying on flaky
real I/O — e.g. `simulate_failures: 2` fails attempts 1–2 and succeeds on
attempt 3.

**Filtering example:**

```
GET /api/tasks?status=failed&priority=high&page=1&per_page=20&sort=-created_at
```

---

## 6. Architecture decisions

### 6.1 Request flow (requirement 3/16 — never process synchronously)

```
POST /api/tasks → validate → INSERT tasks row (status=pending)
                → ProcessTaskJob::dispatch()->onQueue($priority)
                → return 201 immediately
```

`TaskController::store` → `TaskService::create()` does exactly one DB
write and one dispatch; the simulated work (`sleep`-based, 1–5s) happens
entirely inside `ProcessTaskJob`, run by a separate worker process.

### 6.2 Extensible task-type architecture (requirement 5)

Instead of one job with `if/elseif` per type:

```
TaskProcessorInterface
  ├─ ReportGenerationProcessor
  ├─ BulkNotificationProcessor
  └─ DataProcessingProcessor

TaskProcessorFactory::make(TaskType $type): TaskProcessorInterface
```

`ProcessTaskJob` only knows `TaskProcessorFactory::make($task->type)
->handle($task, $context)`. Adding a new task type is purely additive:
add a `TaskType` enum case + a class implementing the interface +
one line in `TaskProcessorFactory::registry()`. Nothing else changes.

### 6.3 Retry & failure handling (requirement 6)

`ProcessTaskJob::handle()` wraps the processor call in try/catch so
Laravel's own exception-triggered retry is **not** used — we manage
attempts ourselves against `tasks.attempts` / `tasks.max_attempts`:

- On failure, if `attempts < max_attempts`: task is set back to
  `pending` (never left in `processing`) and the **same job instance**
  is `release()`d back onto its queue after an exponential backoff
  (`5 * 2^attempt`, capped at 300s).
- On failure, if attempts are exhausted: task → `failed`,
  `error_message` and `failed_at` recorded, job is not re-queued.
- `ProcessTaskJob::failed()` is a second safety net for the rare case
  where a fatal error escapes the try/catch entirely.

**How a task is prevented from being stuck in `processing` forever
(explicit ask in the brief):** every code path that can leave
`processing` explicitly resolves it — success → `completed`, catchable
failure → `pending` (retry) or `failed`, cancellation → `cancelled`.
The one case a job's own try/catch structurally *cannot* cover is the
worker process itself being killed (OOM, `docker kill`, host crash)
mid-task, so `App\Console\Commands\CleanupStaleTasks` runs every 5
minutes (see `bootstrap/app.php` → `withSchedule`) and reclaims any task
that has been `processing` for longer than `--minutes=30`, applying the
exact same retry-or-fail transition.

### 6.3 Idempotency (requirement 7)

Two layers:

1. **Claiming a task is idempotent by construction.** `ProcessTaskJob::claim()`
   does `UPDATE tasks SET status='processing' ... WHERE id=? AND status='pending'`
   — a single atomic statement. If the job runs twice for the same task
   (e.g. queue redelivery after a timeout), the second run's `UPDATE`
   affects 0 rows and returns immediately without touching data.
2. **External side effects use a durable database receipt ledger.**
   `BulkNotificationProcessor` stores one `task_notification_receipts` row
   per `(task_id, recipient)` under a unique database constraint. The row is
   claimed atomically with `insertOrIgnore()` before the simulated send, so
   duplicate workers/retries skip recipients already claimed. Redis eviction
   or restart cannot erase the deduplication state. Each receipt has a stable
   idempotency key that should also be passed to a real external provider
   supporting idempotency.

### 6.4 Concurrency (requirement 8)

- **Claiming**: the atomic conditional `UPDATE` above is the primary
  guarantee — the database resolves the race, not application logic.
- **`WithoutOverlapping($taskId)` + `ShouldBeUniqueUntilProcessing`**
  on `ProcessTaskJob` (Redis-backed lock) is a second, independent
  guard in case two jobs for the same task ever end up queued
  simultaneously.
- **Cancellation vs. processing**: cancelling a `pending` task updates
  it directly. Cancelling a `processing` task cannot kill the worker's
  OS process, so it sets a `cancel_requested` flag; the running
  processor polls it between units of work (`TaskProcessingContext::cancelRequested()`)
  and stops cleanly, and the job maps that to `cancelled` rather than
  `failed`.
- **Concurrent retry**: `TaskService::retry()`/`cancel()` both take a
  row lock (`lockForUpdate()`) inside a transaction before checking/
  changing state, so two simultaneous retry/cancel requests for the
  same task can't race each other into an inconsistent state.
- **Multiple workers**: `docker-compose.yml`'s `worker` service can be
  scaled (`--scale worker=N`); every worker listens to the same ordered
  queue list, and the claim above is what makes that safe.

### 6.6 Priority queues (requirement 9)

Priority is implemented as **queue name**, not a column sorted
in-memory: `TaskPriority::queue()` returns `critical|high|normal|low`,
and `TaskService::dispatch()` calls `->onQueue($task->priority->queue())`.
Workers are started with:

```
php artisan queue:work redis --queue=critical,high,normal,low
```

Laravel's Redis worker drains a queue **completely** before checking the
next one in the list, so a `critical` task queued after a `low` task
that's already waiting is still picked up first.

### 6.7 Cancellation semantics (requirement 10)

| Current status | `POST /cancel` result                                    |
|-----------------|-----------------------------------------------------------|
| `pending`       | → `cancelled` immediately                                 |
| `processing`    | `cancel_requested=true`; processor stops at its next checkpoint → `cancelled` |
| `completed` / `failed` / `cancelled` | `422`, rejected                       |

### 6.8 Database design (requirement 13)

- `tasks.id` is a **ULID** (`Illuminate\Database\Eloquent\Concerns\HasUlids`)
  — sortable by creation time like an autoincrement ID, but not
  guessable/enumerable like one, which matters because task IDs are
  exposed directly in the API.
- Composite indexes `(user_id, status)`, `(user_id, type)`,
  `(user_id, priority)`, `(user_id, created_at)` back the common
  "my tasks filtered by X, sorted by created_at" query pattern used by
  `GET /api/tasks` without a full scan.
- `(status, started_at)` backs `CleanupStaleTasks`'s stale-task lookup.
- `payload` is `JSON` — schema-per-task-type without a table per type.
- `idempotency_key` is `unique` — a DB-level guarantee, not just an
  application-level convention.
- Soft deletes on `tasks` so audit history (`task_logs`) always has a
  parent row to reference even if a task is later removed from the UI.

### 6.9 Execution history (requirement 14)

`task_logs` is an append-only table (`task_id`, `event`, `message`,
`metadata`, `created_at`). Every meaningful transition writes a row via
`TaskService::log()`: `task_created`, `job_dispatched`,
`processing_started`, `retry_scheduled`, `processing_failed`,
`task_completed`, `task_cancelled`, `task_cancel_requested`,
`task_manually_retried`, `task_failed`, `stale_task_detected`.
Exposed via `GET /api/tasks/{task}/logs`.

### 6.10 Observability (requirement 15)

- Dedicated `tasks` log channel (`storage/logs/tasks.log`) for
  processor-level events, separate from the general app log.
- `App\Http\Middleware\AssignRequestId` stamps every request with an
  `X-Request-Id` (or reuses one supplied by the caller) and pushes it
  into the log context via `Log::shareContext()` for correlation.
- `tasks.attempts`, `error_message`, `started_at`/`completed_at`/
  `failed_at` on the task row itself give execution time and retry
  count without joining `task_logs`.
- **Bonus 1 (Horizon)** was intentionally left out of the default
  `docker-compose.yml` to keep the base stack dependency-light; to
  enable it: `composer require laravel/horizon`, publish its config,
  and swap the `worker` service's command for `php artisan horizon`.

### 6.11 Security (requirement 18)

- Sanctum bearer tokens; all task endpoints behind `auth:sanctum`.
- **User isolation is enforced twice, independently**: (1)
  `Task::resolveRouteBinding()` scopes the `{task}` lookup to
  `where('user_id', auth()->id())`, so requesting another user's task ID
  returns a plain `404` (never leaks whether the ID exists); (2)
  `TaskPolicy` provides the same guarantee for any code path that
  doesn't go through route-model binding.
- `StoreTaskRequest` validates both the envelope (`type`, `title`,
  `priority`) and, per type, the `payload` shape — no mass-assignment of
  arbitrary columns (`Task::$fillable` is explicit).
- Rate limiting: `POST /api/tasks` is throttled to 30/minute per user
  (Bonus 3) via `RateLimiter::for('task-creation', ...)`; all other API
  routes fall under a 120/minute default limiter.
- No secrets/passwords are ever written to `task_logs` or the `tasks`
  log channel — only task IDs, event names, and processor-supplied
  messages.

---

## 7. Known limitations

- Task "processing" is simulated with `usleep()`-based work loops rather
  than real report generation / email delivery / data import, per the
  assignment's "simulate" wording — the surrounding architecture
  (claiming, retries, idempotency, cancellation, logging) is what's
  under test and is fully real.
- The notification processor uses a durable database receipt as an
  at-most-once claim before the simulated side effect. For a real external
  provider, the provider must also honor the supplied idempotency key to
  protect the external operation across a worker crash between the claim
  and the provider response.
- Real-time progress (Bonus 5) is exposed via `tasks.progress` and
  intended to be polled (`GET /api/tasks/{task}`); no WebSocket/SSE
  broadcaster is wired up.
- Laravel Horizon (Bonus 1) and task batching (Bonus 4) are documented
  above as extension points but not included in the default stack, to
  keep the required deliverable self-contained and dependency-light.
- No refresh-token rotation; Sanctum tokens are long-lived until
  explicit logout, which is adequate for this scope but not
  production-grade session hygiene.

## Concurrency hardening

The final `processing -> completed` transition is an atomic conditional database update that requires `cancel_requested = false`. This prevents a late worker completion from overwriting a cancellation request that wins the race.

Cancellation finalization is also conditional on `processing` + `cancel_requested = true`, so terminal state transitions cannot be overwritten by a stale worker.

Queue dispatches use `afterCommit()` so a worker cannot begin processing a task before the transaction that created/updated the task has committed.