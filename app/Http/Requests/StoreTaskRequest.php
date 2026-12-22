<?php

namespace App\Http\Requests;

use App\Enums\TaskPriority;
use App\Enums\TaskType;
use App\Services\TaskProcessors\TaskProcessorFactory;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class StoreTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // any authenticated user may create their own tasks
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(TaskType::values())],
            'title' => ['required', 'string', 'max:255'],
            'priority' => ['sometimes', 'string', Rule::in(array_column(TaskPriority::cases(), 'value'))],
            'payload' => ['sometimes', 'array'],
            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
        ];
    }

    /**
     * After the base rules pass, re-validate `payload` against the rules
     * declared by the specific processor for the given `type` - this is
     * what keeps payload validation extensible per task type without a
     * giant switch statement living in the controller.
     */
    public function withValidator(ValidatorContract $validator): void
    {
        $validator->after(function ($validator) {
            $type = $this->input('type');

            if (! $type || ! TaskType::tryFrom($type)) {
                return;
            }

            $payloadRules = TaskProcessorFactory::rulesFor(TaskType::from($type));

            if (empty($payloadRules)) {
                return;
            }

            $payloadValidator = Validator::make($this->all(), $payloadRules);

            if ($payloadValidator->fails()) {
                foreach ($payloadValidator->errors()->messages() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        });
    }
}
