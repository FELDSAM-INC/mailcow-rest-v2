<?php

namespace App\Services\ServiceSettings;

use App\Services\Audit\RefusalAuditor;
use Illuminate\Http\Request;

/**
 * The audit target of feature 015 for the shared refusal auditing: `service`, named by the service
 * of the route, whose form the route checked. A refused job run that the process manager did not
 * take is a `serviceFailure`.
 */
final class ServiceSettingsAuditTargets
{
    public static function register(RefusalAuditor $auditor): void
    {
        $auditor->resolveTargetsWith('service', fn (Request $request): array => ['target' => self::target($request->route('service'))]);
        $auditor->mapProblemType('/api/v2/problems/service-container-unreachable', 'serviceFailure');
    }

    /**
     * @return array{type: string, id: string|null, name: string|null}
     */
    public static function target(mixed $service): array
    {
        $name = is_string($service) && preg_match(ServiceDescription::SERVICE, $service) === 1 ? $service : null;

        return ['type' => 'service', 'id' => $name, 'name' => $name];
    }
}
