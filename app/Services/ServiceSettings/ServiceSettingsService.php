<?php

namespace App\Services\ServiceSettings;

use App\Audit\AuditEventType;
use App\Auth\Principal;
use App\Exceptions\ProblemException;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\IrreversibleOperationAudit;
use App\Services\Audit\RefusalAuditor;
use App\Support\Clock\Clock;
use App\Support\Http\ETag;
use App\Support\Http\ListQuery;
use App\Support\Http\ProblemType;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;

/**
 * Settings of a container from the interface (feature 015), after upstream's SettingsService.
 * mailcow.conf stays the base: a stored value overrides it, a reset deletes the value again. After
 * every change mailcow-pm in the container is asked to read the values again. Which settings a
 * service has says the description its container published, so values can be read and stored
 * while the container is down.
 *
 * Differences from upstream, all in the contract: the values are typed JSON; a change and a reset
 * travel in one request and are stored together; every bad entry is named; the version tag
 * guards against the classic interface changing the same rows; an unreachable shared store is a
 * temporary failure; the change is audited with the names of the settings.
 */
class ServiceSettingsService
{
    public function __construct(
        private readonly ServiceDescriptions $descriptions,
        private readonly ServiceSettingsRepository $repository,
        private readonly ProcessManager $processManager,
        private readonly ServiceSettingsInput $input,
        private readonly ServiceSettingsPresenter $presenter,
        private readonly ServiceStatusPresenter $statusPresenter,
        private readonly AuditLogger $audit,
        private readonly IrreversibleOperationAudit $irreversible,
        private readonly Clock $clock,
    ) {}

    /**
     * Contract `SettingsService` list.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, limit: int, offset: int}}
     */
    public function list(ListQuery $query): array
    {
        $services = [];

        foreach ($this->descriptions->all() as $description) {
            if ($query->search === null || str_contains($description->service, mb_strtolower($query->search))) {
                $services[] = [
                    'name' => $description->service,
                    'containerName' => $description->containerName(),
                    'settingCount' => count($this->input->definitions($description)),
                    'publishedAt' => $description->published !== null && $description->published > 0 && $description->published < 253402300800
                        ? gmdate('Y-m-d\TH:i:s\Z', $description->published)
                        : null,
                ];
            }
        }

        if ($query->order === 'desc') {
            $services = array_reverse($services);
        }

        return ['data' => array_slice($services, $query->offset, $query->limit), 'meta' => $query->meta(count($services))];
    }

    /**
     * The description of a service that published its settings.
     *
     * @throws NotFoundHttpException for every other name
     */
    public function describe(string $service): ServiceDescription
    {
        return $this->descriptions->find($service) ?? throw new NotFoundHttpException;
    }

    /**
     * Contract `ServiceSettings`.
     *
     * @return array<string, mixed>
     */
    public function read(ServiceDescription $description): array
    {
        $stored = $this->repository->stored($description->service);
        $status = $this->processManager->status($description);

        return [
            'service' => $description->service,
            'containerName' => $description->containerName(),
            'reachable' => $status !== null,
            'settings' => $this->presenter->settings($description, $stored, $status),
            'etag' => ServiceSettingsRepository::tag($description->service, $stored),
        ];
    }

    /**
     * Stores and resets values together and asks the service to read them again.
     *
     * @param  array<int|string, mixed>  $values  the `values` member as sent
     * @return array{data: array<string, mixed>, meta: array{reloaded: bool}}
     */
    public function update(ServiceDescription $description, array $values, ?string $ifMatch, Principal $actor): array
    {
        $service = $description->service;

        // What the running service reports is asked before the transaction, and only when access
        // data is sent whose selecting setting is neither sent nor stored.
        $reported = [];
        $stored = $this->repository->stored($service);

        foreach ($this->input->selectors($description, $values) as $selector) {
            if (! isset($stored[$selector])) {
                $reported[$selector] = $this->reported($description, $selector);
            }
        }

        DB::transaction(function () use ($description, $service, $values, $ifMatch, $actor, $reported): void {
            $stored = $this->repository->stored($service, lock: true);

            if (ETag::preconditionFails($ifMatch, ServiceSettingsRepository::tag($service, $stored))) {
                throw new PreconditionFailedHttpException('The settings of the service changed since they were read.');
            }

            ['set' => $set, 'reset' => $reset] = $this->input->resolve(
                $description,
                $values,
                $stored,
                fn (string $name): ?string => array_key_exists($name, $reported) ? $reported[$name] : $this->reported($description, $name),
            );

            $changed = array_keys(array_filter($set, fn (string $value, string $name): bool => ($stored[$name] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
            $removed = array_values(array_filter($reset, fn (string $name): bool => array_key_exists($name, $stored)));

            $this->repository->write($service, $set, $removed);

            if ($changed !== [] || $removed !== []) {
                // The names only: no value of a setting reaches the audit log.
                $this->audit->record(AuditEventType::ServiceSettingsUpdate, true, $actor, ServiceSettingsAuditTargets::target($service), null, null, ['changed' => $changed, 'reset' => $removed]);
            }
        });

        $reloaded = $this->processManager->reload($description);

        return ['data' => $this->read($description), 'meta' => ['reloaded' => $reloaded]];
    }

    /**
     * Contract `ServiceStatus`.
     *
     * @return array<string, mixed>
     */
    public function status(ServiceDescription $description): array
    {
        return $this->statusPresenter->present($description, $this->processManager->status($description), $this->clock->now());
    }

    /**
     * Runs the jobs of the service now (for acme: check and renew the certificates). One audit
     * record, also for a failure; the audit log is probed before anything is sent.
     *
     * @return array{service: string, acceptedAt: string, auditRecorded: bool}
     */
    public function runJobs(ServiceDescription $description, Principal $actor): array
    {
        $deadline = $this->irreversible->deadline();
        $this->irreversible->probe();
        $target = ServiceSettingsAuditTargets::target($description->service);

        $result = $this->processManager->run($description);

        if ($result->isUnreachable()) {
            // Refused before anything reached the container; recorded by the refusal auditing.
            throw new ProblemException(ProblemType::TemporaryFailure, "mailcow's container service is unavailable. Nothing was started; retry later.", ['dependency' => 'containerService'], ['Retry-After' => '5']);
        }

        if (! $result->isSuccess()) {
            $unknown = $result->isUnknown();
            $details = $unknown ? ['step' => 'jobRun'] : ['serviceMessage' => (string) $result->message];
            $recorded = $this->irreversible->recordWithRetry(AuditEventType::ServiceJobRun, false, $actor, $target, $unknown ? 'outcomeUnknown' : 'serviceFailure', $details, $deadline);
            RefusalAuditor::markRecorded(app('request'));
            $headers = $recorded ? [] : ['Audit-Recorded' => 'false'];

            if ($unknown) {
                throw new ProblemException(ProblemType::OutcomeUnknown, "mailcow's container service did not answer in time; read the status of the service.", ['step' => 'jobRun'], $headers);
            }

            // The process manager's message stays in the audit record.
            throw new ProblemException(
                ProblemType::ServiceContainerUnreachable,
                "The process manager of {$description->service} did not answer. Nothing was started.",
                ['service' => $description->service, 'container' => $description->containerName()],
                $headers,
            );
        }

        $recorded = $this->irreversible->recordWithRetry(AuditEventType::ServiceJobRun, true, $actor, $target, null, [], $deadline);

        return ['service' => $description->service, 'acceptedAt' => $this->clock->now()->utc()->format('Y-m-d\TH:i:s\Z'), 'auditRecorded' => $recorded];
    }

    /** The value the container uses for a setting without a stored one, null when it is not known. */
    private function reported(ServiceDescription $description, string $name): ?string
    {
        $value = $this->processManager->status($description)['settings'][$name]['value'] ?? null;

        return is_string($value) ? $value : null;
    }
}
