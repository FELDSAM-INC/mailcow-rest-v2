<?php

namespace App\Http\Requests\Api\V2\Settings;

use App\Auth\Principal;
use App\Policies\SettingsPolicy;
use App\Services\ServiceSettings\ServiceDescription;
use App\Services\ServiceSettings\ServiceSettingsAvailability;
use App\Services\ServiceSettings\ServiceSettingsService;

/**
 * Body of `updateServiceSettings` (`ServiceSettingsPatch`, feature 015): one member, `values`, a
 * non-empty object from setting names to values. What a value may be depends on the type of its
 * setting, which the service published, so ServiceSettingsInput checks the entries; this request
 * checks the caller, the installation, the service and the shape of the body, in that order.
 *
 * A member the schema does not define is refused. Its name is repeated only when it has the form
 * of a member name: anything else may be a value the client misplaced.
 */
class UpdateServiceSettingsRequest extends SettingsRequest
{
    protected const MEMBERS = ['values'];

    protected bool $requiresNonEmptyBody = true;

    private ?ServiceDescription $description = null;

    protected function authorizeCaller(Principal $principal, SettingsPolicy $policy): void
    {
        $policy->requireAdmin($principal);
        app(ServiceSettingsAvailability::class)->require();
        $this->description = app(ServiceSettingsService::class)->describe((string) $this->route('service'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['values' => ['bail', 'required', 'array']];
    }

    protected function memberViolations(array $body): array
    {
        $violations = [];
        $unnamed = false;

        foreach ($body as $member => $value) {
            $member = (string) $member;

            if ($member === 'values') {
                if (is_array($value) && $value !== [] && array_is_list($value)) {
                    $violations['values'] = self::make('invalidType', ['expected' => 'object']);
                }
            } elseif (preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/D', $member) === 1) {
                $violations[$member] = self::make('unknownField', [], 'This member is not accepted here.');
            } else {
                $unnamed = true;
            }
        }

        if ($unnamed) {
            $violations['body'] = self::make('unknownField', [], 'The body takes the member values only.');
        }

        return $violations;
    }

    /** The published description of the service of the route, found during authorisation. */
    public function description(): ServiceDescription
    {
        return $this->description ?? app(ServiceSettingsService::class)->describe((string) $this->route('service'));
    }

    /**
     * The `values` member as sent: setting name => value or null.
     *
     * @return array<int|string, mixed>
     */
    public function values(): array
    {
        $values = $this->json()->all()['values'] ?? [];

        return is_array($values) ? $values : [];
    }
}
