<?php

namespace Tests\Unit;

use App\Enums\TaskType;
use App\Services\TaskProcessors\BulkNotificationProcessor;
use App\Services\TaskProcessors\DataProcessingProcessor;
use App\Services\TaskProcessors\ReportGenerationProcessor;
use App\Services\TaskProcessors\TaskProcessorFactory;
use App\Services\TaskProcessors\TaskProcessorInterface;
use Tests\TestCase;

class TaskProcessorFactoryTest extends TestCase
{
    public function test_it_resolves_the_correct_processor_for_each_task_type(): void
    {
        $this->assertInstanceOf(ReportGenerationProcessor::class, TaskProcessorFactory::make(TaskType::ReportGeneration));
        $this->assertInstanceOf(BulkNotificationProcessor::class, TaskProcessorFactory::make(TaskType::BulkNotification));
        $this->assertInstanceOf(DataProcessingProcessor::class, TaskProcessorFactory::make(TaskType::DataProcessing));
    }

    public function test_every_registered_processor_implements_the_interface(): void
    {
        foreach (TaskProcessorFactory::registry() as $type => $class) {
            $this->assertTrue(is_subclass_of($class, TaskProcessorInterface::class));
            $this->assertSame($type, $class::type()->value);
        }
    }

    public function test_every_task_type_has_a_registered_processor(): void
    {
        foreach (TaskType::cases() as $type) {
            $this->assertArrayHasKey($type->value, TaskProcessorFactory::registry());
        }
    }
}
