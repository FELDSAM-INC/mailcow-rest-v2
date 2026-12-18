<?php

namespace App\Services\ServiceSettings;

use App\Clients\DockerApi\DockerApiClient;
use App\Clients\DockerApi\DockerCallResult;
use App\Clients\DockerApi\ProcessManagerTask;
use App\Services\Config\MailcowConfig;

/**
 * mailcow-pm in the container of a service (feature 015), reached through mailcow's container
 * service: its status, a reload of the settings and a run of the jobs. Nothing else: the process
 * manager's `call` task is not exposed (specs/015-mailcow-2026-12/tasks.md), and the client has no
 * way to send it.
 *
 * Every method takes the description the service published, never a name: a description exists
 * only for a service found in `PM_SERVICES` (ServiceDescriptions), so nothing of a request decides
 * which container is asked or what it is asked.
 *
 * Reads and the reload wait 30 seconds at most (the process manager bounds its own status command
 * at 20 seconds), a run for DOCKER_TIMEOUT.
 */
class ProcessManager
{
    public const READ_TIMEOUT = 30.0;

    public function __construct(
        private readonly DockerApiClient $docker,
        private readonly MailcowConfig $config,
    ) {}

    /**
     * The answer of `mailcow-pm status`, null when the process manager did not answer: the
     * container is not running, the container service is unreachable or slow, or it does not know
     * the process manager.
     *
     * @return array<string, mixed>|null
     */
    public function status(ServiceDescription $service): ?array
    {
        $result = $this->docker->processManager($service->containerName(), ProcessManagerTask::Status, $this->readTimeout());

        return $result->isSuccess() && is_array($result->data) ? $result->data : null;
    }

    /** Whether the process manager confirmed that it read the settings again. */
    public function reload(ServiceDescription $service): bool
    {
        return $this->docker->processManager($service->containerName(), ProcessManagerTask::Reload, $this->readTimeout())->isSuccess();
    }

    /** Asks for a run of all jobs now. */
    public function run(ServiceDescription $service): DockerCallResult
    {
        return $this->docker->processManager($service->containerName(), ProcessManagerTask::Run);
    }

    private function readTimeout(): float
    {
        return min(self::READ_TIMEOUT, (float) $this->config->dockerTimeout());
    }
}
