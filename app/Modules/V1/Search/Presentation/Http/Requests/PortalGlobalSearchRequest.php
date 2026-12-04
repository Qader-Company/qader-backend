<?php

namespace App\Modules\V1\Search\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PortalGlobalSearchRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'q' => [
                'description' => 'Search the resources visible to the authenticated portal user.',
                'example' => 'Backend',
            ],
            'limit' => [
                'description' => 'Maximum results returned per group.',
                'example' => 5,
            ],
        ];
    }
}
