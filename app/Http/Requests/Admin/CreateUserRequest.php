<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Api\V1\BaseApiRequest;

class CreateUserRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'name'             => ['required', 'string', 'max:100'],
            'email'            => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'username'         => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-zA-Z0-9_-]+$/', 'unique:profiles,username', \App\Services\UsernameService::notReservedRule()],
            // Password is optional — auto-generated securely if omitted
            'password'         => ['sometimes', 'nullable', 'string', 'min:8', 'max:100'],
            'role'             => ['sometimes', 'string', 'in:user,moderator,admin'],
            'status'           => ['sometimes', 'string', 'in:active,suspended,banned'],
            // Validity plan links user to an expiry schedule
            'validity_plan_id' => ['sometimes', 'nullable', 'string', 'exists:validity_plans,id'],
            // Price this card was actually sold for; overrides the plan's list price when sent.
            'custom_price'     => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'show_branding'    => ['sometimes', 'boolean'],
            // "Create card": the card's design (an approved template) and the customer's phone.
            'template_id'      => ['sometimes', 'nullable', 'string', \Illuminate\Validation\Rule::in(array_keys(\App\Services\TemplateService::APPROVED_TEMPLATES))],
            'mobile'           => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }
}
