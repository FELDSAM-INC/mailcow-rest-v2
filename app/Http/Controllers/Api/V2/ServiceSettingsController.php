<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Http\RequestContext;
use App\Http\Requests\Api\V2\Settings\UpdateServiceSettingsRequest;
use App\Http\Resources\Api\V2\SettingsResource;
use App\Policies\SettingsPolicy;
use App\Services\ServiceSettings\ProcessManager;
use App\Services\ServiceSettings\ServiceSettingsAvailability;
use App\Services\ServiceSettings\ServiceSettingsService;
use App\Support\Runtime\TimeLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * getServiceSettings and updateServiceSettings (feature 015). The order of the checks is the
 * role, the capability of the installation, the service (`404`), then the body.
 */
class ServiceSettingsController extends Controller
{
    public function show(Request $request, string $service, SettingsPolicy $policy, ServiceSettingsAvailability $availability, ServiceSettingsService $settings): JsonResponse
    {
        $policy->requireAdmin(RequestContext::requirePrincipal($request));
        $availability->require();
        TimeLimit::raise((int) ProcessManager::READ_TIMEOUT + 20);

        return SettingsResource::response($settings->read($settings->describe($service)));
    }

    public function update(UpdateServiceSettingsRequest $request, ServiceSettingsService $settings): JsonResponse
    {
        // A status read for the selecting value, the reload and the read of the result.
        TimeLimit::raise(3 * (int) ProcessManager::READ_TIMEOUT + 20);

        $result = $settings->update($request->description(), $request->values(), $request->header('If-Match'), RequestContext::requirePrincipal($request));

        return SettingsResource::response($result['data'], 200, $result['meta']);
    }
}
