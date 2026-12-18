<?php

namespace Tests\Feature\ServiceSettings;

use App\Clients\DockerApi\ProcessManagerTask;
use Symfony\Component\Finder\Finder;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015 (specs/015-mailcow-2026-12/tasks.md): the process manager's `call` task, which runs a
 * command of the service with arguments from the caller, is not exposed in any form. Whatever a
 * request carries in its path, query or body, the container service is asked for `status`,
 * `reload` or `run` of a published service and for nothing else, and the container is the one
 * upstream maps the published service name to.
 */
class ProcessManagerIsolationTest extends TestCase
{
    use ServiceSettingsFixtures;

    public function test_no_request_makes_the_api_send_anything_but_the_three_tasks_invalid_input_included(): void
    {
        $this->requireServiceSettings();
        $this->asAdmin();
        $this->acmeRunning();
        $this->publish('evil', ['service' => 'evil', 'settings' => ['A' => ['type' => 'bool']], 'secrets' => [], 'container' => 'mysql-mailcow', 'task' => 'call']);
        $this->withoutRequestValidation();
        $hostile = ['task' => 'call', 'cmd' => 'pm', 'command' => 'sieve-list', 'args' => ['username' => 'a@example.org'], 'job' => 'acme; id', 'container' => 'mysql-mailcow', 'service' => 'dovecot'];
        $query = '?'.http_build_query($hostile);

        $this->getJson('/api/v2/settings/services/acme'.$query);
        $this->getJson('/api/v2/settings/services/acme/status'.$query);
        $this->getJson('/api/v2/settings/services/evil/status'.$query);
        $this->send('POST', '/api/v2/settings/services/acme/job-runs'.$query);
        $this->postJson('/api/v2/settings/services/acme/job-runs'.$query, $hostile, $this->csrf());
        $this->postJson('/api/v2/settings/services/acme/job-runs', ['values' => $hostile], $this->csrf());
        $this->send('PATCH', '/api/v2/settings/services/acme'.$query, ['values' => ['AUTODISCOVER_SAN' => false]] + $hostile);
        $this->send('PATCH', '/api/v2/settings/services/acme'.$query, ['values' => ['AUTODISCOVER_SAN' => false, 'ACME_KEY_TYPE' => 'call']]);
        $this->send('PATCH', '/api/v2/settings/services/acme', ['values' => ['AUTODISCOVER_SAN' => true]]);

        foreach (['call', 'acme%2Fcall', 'acme/call', 'acme/job-runs/call', 'acme/call/status', 'acme%20call', 'acme;call', '..%2Facme', 'acme-mailcow', 'mysql', 'dockerapi'] as $path) {
            foreach (['GET', 'POST', 'PATCH', 'PUT', 'DELETE'] as $method) {
                $this->json($method, '/api/v2/settings/services/'.$path, $hostile, $this->csrf());
                $this->json($method, '/api/v2/settings/services/'.$path.'/job-runs', $hostile, $this->csrf());
                $this->json($method, '/api/v2/settings/services/'.$path.'/status', $hostile, $this->csrf());
            }
        }

        $calls = $this->dockerApi()->calls();
        $this->assertNotSame([], $calls);
        $tasks = array_map(fn (ProcessManagerTask $t): string => $t->value, ProcessManagerTask::cases());

        foreach ($calls as $call) {
            $this->assertStringStartsWith('pm.', $call['method'], 'only the process manager was asked');
            $this->assertContains($call['service'], ['acme-mailcow', 'evil-mailcow'], 'the container is <published service>-mailcow');
            $this->assertSame(['cmd', 'task'], array_keys((array) $call['command']), 'the command has two members');
            $this->assertSame('pm', $call['command']['cmd']);
            $this->assertContains($call['command']['task'], $tasks);
            $this->assertNotSame('call', $call['command']['task']);
        }

        $this->assertEqualsCanonicalizing(['status', 'reload', 'run'], array_values(array_unique(array_column(array_column($calls, 'command'), 'task'))), 'the three tasks were exercised');
        $this->assertSame([], $this->dockerApi()->broadcasts());
    }

    /**
     * The command of the process manager is written in one place, the container service client,
     * next to the three task constants. No other code names it or builds a task from a variable.
     */
    public function test_only_the_container_service_client_names_the_process_manager_command(): void
    {
        $offenders = [];

        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            $path = str_replace(base_path().'/', '', $file->getPathname());
            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/[\'"]cmd[\'"]\s*=>\s*[\'"]pm[\'"]/', $code) === 1 && $path !== 'app/Clients/DockerApi/HttpDockerApiClient.php') {
                // HttpDockerApiClient writes it as a constant; a literal elsewhere is a second sender.
                $offenders[] = $path.': names the process manager command';
            }

            if (preg_match('/[\'"]task[\'"]\s*=>\s*[\'"]call[\'"]/', $code) === 1 || preg_match('/ProcessManagerTask::(from|tryFrom)\(/', $code) === 1) {
                $offenders[] = $path.': builds a process manager task from a value';
            }
        }

        $this->assertSame([], $offenders);
        $client = (string) file_get_contents(base_path('app/Clients/DockerApi/HttpDockerApiClient.php'));
        $this->assertSame(1, substr_count($client, "'cmd' => self::PROCESS_MANAGER"), 'one place sends the command');
        $this->assertStringContainsString("['cmd' => self::PROCESS_MANAGER, 'task' => \$task->value]", $client);
        $this->assertSame(['status', 'reload', 'run'], array_map(fn (ProcessManagerTask $t): string => $t->value, ProcessManagerTask::cases()));
    }
}
