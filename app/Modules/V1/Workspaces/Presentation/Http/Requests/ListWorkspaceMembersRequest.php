<?php

namespace App\Modules\V1\Workspaces\Presentation\Http\Requests;

use App\Modules\V1\Workspaces\Domain\ValueObjects\WorkspaceMemberStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListWorkspaceMembersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(WorkspaceMemberStatusEnum::class)],
            'role_id' => ['nullable', 'integer'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'search' => ['description' => 'Search by member name or email.', 'example' => 'Ahmed'],
            'status' => ['description' => 'Filter by workspace member status.', 'example' => 'active'],
            'role_id' => ['description' => 'Filter by a role belonging to this workspace.', 'example' => 3],
        ];
    }
}
