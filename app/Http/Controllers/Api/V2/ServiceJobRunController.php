<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Http\RequestContext;
use App\Policies\SettingsPolicy;
use App\Services\Config\MailcowConfig;
use App\Services\ServiceSettings\ServiceSettingsAvailability;
use App\Services\ServiceSettings\ServiceSettingsService;
use App\Support\Runtime\TimeLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * runServiceJobs (feature 015, legacy "Check now"): all jobs of the service, now. The request has
 * no body and nothing of it but the service of the route is used; which container is asked and
 * what it is asked is decided by the published description and by constants.
 */
class ServiceJobRunController extends Controller
{
    public function store(Request $request, string $service, SettingsPolicy $policy, ServiceSettingsAvailability $availability, ServiceSettingsService $settings, MailcowConfig $config): JsonResponse
    {
        $actor = RequestContext::requirePrincipal($request);
        $policy->requireAdmin($actor);
        $availability->require();
        TimeLimit::raise($config->dockerTimeout() + 20);

        $result = $settings->runJobs($settings->describe($service), $actor);

        return response()->json(['data' => ['service' => $result['service'], 'acceptedAt' => $result['acceptedAt']]], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)->withAuditRecorded($result['auditRecorded']);
    }
}
