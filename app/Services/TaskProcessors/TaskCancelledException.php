<?php

namespace App\Services\TaskProcessors;

use RuntimeException;

/**
 * Thrown by a processor when it notices, mid-work, that the user has
 * requested cancellation. Caught specially by ProcessTaskJob so the task
 * ends up in "cancelled" rather than "failed" and is not retried.
 */
class TaskCancelledException extends RuntimeException {}
