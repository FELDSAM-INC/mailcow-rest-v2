<?php

namespace App\Http\Requests\Api\V2;

class QuarantineLinkRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'token' => ['bail', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'action' => ['required', 'string', 'in:release,delete'],
        ];
    }

    /**
     * The link's secret is accepted from the JSON body only, never from the address.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->jsonBody();
    }
}
