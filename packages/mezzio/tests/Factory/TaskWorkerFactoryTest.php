<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Factory;

use A2aForge\Core\AgentCardData;
use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\StaticAgentCardProvider;
use A2aForge\Core\TaskStoreInterface;
use A2aForge\Mezzio\Factory\TaskWorkerFactory;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use A2aForge\Mezzio\Tests\Support\TestContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class TaskWorkerFactoryTest extends TestCase
{
    /**
     * @param array<string, mixed> $sectionOverrides
     */
    private function container(array $sectionOverrides = []): TestContainer
    {
        $section = $sectionOverrides + [
            'agent_id'                  => 'test-agent',
            'base_url'                  => 'https://forge.test',
            'execution_timeout_seconds' => 300,
            'worker_lease_seconds'      => 360,
            'worker_idle_sleep_ms'      => 250,
            'worker'                    => ['id' => 'worker-1'],
        ];

        return new TestContainer(
            ['a2a-forge' => $section],
            [
                TaskStoreInterface::class     => new InMemoryTaskStore(),
                AgentExecutorInterface::class => ScriptedExecutor::ok(),
                AgentCardProviderInterface::class => new StaticAgentCardProvider(
                    new AgentCardData('Test Agent', 'A scripted test agent.'),
                ),
            ],
        );
    }

    #[Test]
    public function workerUsesTypedLeaseIdleAndConfiguredId(): void
    {
        $worker = (new TaskWorkerFactory())($this->container());

        self::assertSame(360, $this->read($worker, 'leaseSeconds'));
        self::assertSame(250, $this->read($worker, 'idleSleepMs'));
        self::assertSame('worker-1', $this->read($worker, 'workerId'));
        self::assertFalse($this->read($worker, 'resumable'));
        self::assertTrue($this->read($worker, 'verbose'));
    }

    #[Test]
    public function resumableComesFromWorkerSectionNotFromAgentIdentity(): void
    {
        $coordinatorWorker = (new TaskWorkerFactory())($this->container(['agent_id' => 'coordinator']));
        self::assertFalse($this->read($coordinatorWorker, 'resumable'));

        $resumableWorker = (new TaskWorkerFactory())($this->container([
            'worker' => ['id' => 'worker-1', 'resumable' => true, 'verbose' => false],
        ]));
        self::assertTrue($this->read($resumableWorker, 'resumable'));
        self::assertFalse($this->read($resumableWorker, 'verbose'));
    }

    #[Test]
    public function workerIdFallsBackToHostOsPid(): void
    {
        $worker = (new TaskWorkerFactory())($this->container(['worker' => []]));

        self::assertStringContainsString((string) getmypid(), $this->read($worker, 'workerId'));
    }

    private function read(object $object, string $name): mixed
    {
        return (new ReflectionProperty($object, $name))->getValue($object);
    }
}
