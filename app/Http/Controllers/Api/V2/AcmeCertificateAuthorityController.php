<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Http\RequestContext;
use App\Policies\SettingsPolicy;
use App\Services\ServiceSettings\AcmeCertificateAuthorities;
use App\Services\ServiceSettings\ServiceSettingsAvailability;
use App\Support\Http\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * listAcmeCertificateAuthorities (feature 015): the certificate authorities mailcow ships for the
 * ACME page. Administrators only; refused on an installation without service settings.
 */
class AcmeCertificateAuthorityController extends Controller
{
    public function index(Request $request, SettingsPolicy $policy, ServiceSettingsAvailability $availability, AcmeCertificateAuthorities $authorities): JsonResponse
    {
        $policy->requireAdmin(RequestContext::requirePrincipal($request));
        $availability->require();

        return response()->json($authorities->list(ListQuery::fromRequest($request, ['name' => 'name', 'id' => 'id'], 'name')), 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
