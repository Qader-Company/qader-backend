<?php

namespace App\Modules\V1\AccessControl\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListWorkspaceRolesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active')) {
            $this->merge(['is_active' => $this->boolean('is_active')]);
        }
    }

    public function queryParameters(): array
    {
        return [
            'search' => ['description' => 'Search by the Arabic or English role name.', 'example' => 'Manager'],
            'is_active' => ['description' => 'Filter active or inactive roles.', 'example' => true],
        ];
    }
}
