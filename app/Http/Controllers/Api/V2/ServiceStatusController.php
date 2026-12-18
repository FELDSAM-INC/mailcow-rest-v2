<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Http\RequestContext;
use App\Http\Resources\Api\V2\SettingsResource;
use App\Policies\SettingsPolicy;
use App\Services\ServiceSettings\ProcessManager;
use App\Services\ServiceSettings\ServiceSettingsAvailability;
use App\Services\ServiceSettings\ServiceSettingsService;
use App\Support\Runtime\TimeLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * getServiceStatus (feature 015): what the process manager of a service reports, asked on every
 * request. Administrators only.
 */
class ServiceStatusController extends Controller
{
    public function show(Request $request, string $service, SettingsPolicy $policy, ServiceSettingsAvailability $availability, ServiceSettingsService $settings): JsonResponse
    {
        $policy->requireAdmin(RequestContext::requirePrincipal($request));
        $availability->require();
        TimeLimit::raise((int) ProcessManager::READ_TIMEOUT + 20);

        return SettingsResource::response($settings->status($settings->describe($service)));
    }
}
