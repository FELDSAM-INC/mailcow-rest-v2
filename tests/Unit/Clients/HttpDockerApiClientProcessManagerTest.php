<?php

namespace Tests\Unit\Clients;

use App\Clients\DockerApi\HttpDockerApiClient;
use App\Clients\DockerApi\ProcessManagerTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Monitoring\MonitoringFixtures;
use Tests\TestCase;

/**
 * Feature 015: mailcow's process manager through dockerapi (exec `cmd: pm`, dockerapi 2.17 of
 * mailcow 2026-12). The request body is built from the three task constants alone; the process
 * manager's `call` task, which runs the commands a service defines, cannot be sent by any method of
 * the client. The answer is the process manager's own JSON, not dockerapi's `{type, msg}`.
 */
class HttpDockerApiClientProcessManagerTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $options = [];

    private function client(): HttpDockerApiClient
    {
        return $this->app->make(HttpDockerApiClient::class);
    }

    private function fake(mixed $answer): void
    {
        Http::fake(function (Request $request, array $options) use ($answer) {
            $this->options[] = ['url' => $request->url()] + $options;

            if (str_contains($request->url(), '/containers/json')) {
                $all = MonitoringFixtures::containers();

                return Http::response(str_contains($request->url(), 'all=true') ? $all : array_filter($all, fn (array $c): bool => $c['State']['Running'] === true));
            }

            return $answer instanceof \Closure ? $answer($request) : (is_string($answer) ? Http::response($answer, 200, ['Content-Type' => 'text/plain']) : Http::response($answer));
        });
    }

    public function test_the_tasks_are_status_reload_and_run_and_nothing_else(): void
    {
        $this->assertSame(['status', 'reload', 'run'], array_map(fn (ProcessManagerTask $t): string => $t->value, ProcessManagerTask::cases()));
        // Static analysis proves it too: ProcessManagerTask::tryFrom('call') is null by type.
        $this->assertNotContains('call', array_column(ProcessManagerTask::cases(), 'value'));
    }

    /**
     * @return array<string, array{ProcessManagerTask}>
     */
    public static function tasks(): array
    {
        return ['status' => [ProcessManagerTask::Status], 'reload' => [ProcessManagerTask::Reload], 'run' => [ProcessManagerTask::Run]];
    }

    #[DataProvider('tasks')]
    public function test_a_task_sends_exactly_the_command_and_the_task(ProcessManagerTask $task): void
    {
        $this->fake(['ok' => true, 'service' => 'acme']);

        $result = $this->client()->processManager('acme-mailcow', $task);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['ok' => true, 'service' => 'acme'], $result->data);
        $id = self::containerId('acme-mailcow');
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && $r->url() === "https://dockerapi/containers/{$id}/exec"
            && $r->body() === json_encode(['cmd' => 'pm', 'task' => $task->value]));
        Http::assertSentCount(2);
    }

    public function test_only_running_containers_are_asked(): void
    {
        $this->fake(['ok' => true]);

        $result = $this->client()->processManager('sogo-mailcow', ProcessManagerTask::Status);

        $this->assertFalse($result->isSuccess());
        $this->assertFalse($result->isUnreachable(), 'a stopped container is not an unreachable container service');
        $this->assertFalse($result->isUnknown());
        Http::assertSentCount(1);
    }

    public function test_an_answer_that_is_not_ok_is_a_failure_with_the_error(): void
    {
        $this->fake(['ok' => false, 'error' => 'container not found']);

        $result = $this->client()->processManager('acme-mailcow', ProcessManagerTask::Run);

        $this->assertFalse($result->isSuccess());
        $this->assertFalse($result->isUnreachable());
        $this->assertSame('container not found', $result->message);
    }

    /**
     * dockerapi 2.16 (mailcow 2026-11) does not know the `pm` command.
     *
     * @return array<string, array{mixed}>
     */
    public static function answersWithoutOk(): array
    {
        return [
            'unknown api call' => [['type' => 'danger', 'msg' => 'container_post - unknown api call']],
            'a list' => [['ok']],
            'text' => ['Internal Server Error'],
            'null' => ['null'],
            'ok is not a boolean' => [['ok' => 'yes']],
        ];
    }

    #[DataProvider('answersWithoutOk')]
    public function test_an_answer_without_ok_means_the_process_manager_is_not_offered(mixed $answer): void
    {
        $this->fake($answer);

        $result = $this->client()->processManager('acme-mailcow', ProcessManagerTask::Status);

        $this->assertFalse($result->isSuccess());
        $this->assertFalse($result->isUnreachable());
        $this->assertFalse($result->isUnknown());
        $this->assertStringNotContainsString('Internal Server Error', (string) $result->message);
    }

    public function test_a_timeout_has_an_unknown_outcome(): void
    {
        $this->fake(fn () => Http::failedConnection('cURL error 28: Operation timed out after 60001 milliseconds'));

        $this->assertTrue($this->client()->processManager('acme-mailcow', ProcessManagerTask::Run)->isUnknown());
    }

    public function test_an_unreachable_container_service_is_unreachable(): void
    {
        Http::fake(fn () => Http::failedConnection('cURL error 7: Failed to connect to dockerapi port 443'));

        $result = $this->client()->processManager('acme-mailcow', ProcessManagerTask::Status);

        $this->assertTrue($result->isUnreachable());
    }

    public function test_the_timeout_is_the_given_one_or_docker_timeout(): void
    {
        $this->fake(['ok' => true]);

        $this->client()->processManager('acme-mailcow', ProcessManagerTask::Status, 30.0);
        $this->client()->processManager('acme-mailcow', ProcessManagerTask::Run);

        $this->assertSame([30.0, 30.0, 60, 60], array_column($this->options, 'timeout'));
        $this->assertSame([false, false, false, false], array_column($this->options, 'verify'), 'stock dockerapi is reached without certificate verification');
    }

    /**
     * The generic exec methods take a command from their caller, so they refuse the process
     * manager altogether: `call` with a command and arguments would otherwise be one array away.
     *
     * @return array<string, array{string}>
     */
    public static function genericMethods(): array
    {
        return ['exec' => ['exec'], 'query' => ['query'], 'execText' => ['execText']];
    }

    #[DataProvider('genericMethods')]
    public function test_the_generic_exec_methods_refuse_the_process_manager(string $method): void
    {
        $this->fake(['ok' => true]);

        foreach ([['cmd' => 'pm', 'task' => 'call', 'command' => 'x', 'args' => []], ['cmd' => 'pm', 'task' => 'status'], ['cmd' => 'PM', 'task' => 'run'], ['cmd' => ' pm ', 'task' => 'call']] as $command) {
            try {
                $this->client()->{$method}('acme-mailcow', $command);
                $this->fail('The command was sent.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('process manager', $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_broadcast_refuses_the_process_manager_too(): void
    {
        $this->expectException(LogicException::class);

        $this->client()->broadcast('acme-mailcow', ['cmd' => 'pm', 'task' => 'call', 'command' => 'x']);
    }

    public function test_plain_http_is_refused(): void
    {
        config(['restv2.dockerapi.url' => 'http://dockerapi']);
        Http::fake();

        $result = $this->client()->processManager('acme-mailcow', ProcessManagerTask::Status);

        $this->assertFalse($result->isSuccess());
        Http::assertNothingSent();
    }

    private static function containerId(string $service): string
    {
        foreach (MonitoringFixtures::containers() as $container) {
            if ($container['Config']['Labels']['com.docker.compose.service'] === $service) {
                return (string) $container['Id'];
            }
        }

        self::fail("No {$service} in the fixture.");
    }
}
