<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Http\RequestContext;
use App\Policies\SettingsPolicy;
use App\Services\ServiceSettings\ServiceSettingsAvailability;
use App\Services\ServiceSettings\ServiceSettingsService;
use App\Support\Http\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * listSettingsServices (feature 015): the services that published settings. Administrators only;
 * refused on an installation without service settings.
 */
class SettingsServiceController extends Controller
{
    public function index(Request $request, SettingsPolicy $policy, ServiceSettingsAvailability $availability, ServiceSettingsService $services): JsonResponse
    {
        $policy->requireAdmin(RequestContext::requirePrincipal($request));
        $availability->require();

        return response()->json($services->list(ListQuery::fromRequest($request, ['name' => 'name'], 'name')), 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
