<?php

namespace App\Modules\V1\Workspaces\Presentation\Http\Requests;

use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\ValueObjects\WorkspaceSizeBandEnum;
use App\Modules\V1\Workspaces\Domain\ValueObjects\WorkspaceSocialPlatformEnum;
use App\Support\Validation\SecureUploadedFile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWorkspaceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $routeWorkspace = $this->route('workspace');
        $countryId = $this->input('country_id');
        if ($countryId === null && $routeWorkspace instanceof Workspace) {
            $countryId = $routeWorkspace->country_id;
        }

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'industry_ids' => ['sometimes', 'array', 'min:1'],
            'industry_ids.*' => ['required', 'integer', 'distinct', Rule::exists('industries', 'id')->where('is_active', true)],
            'professional_field_ids' => ['sometimes', 'array', 'min:1'],
            'professional_field_ids.*' => ['required', 'integer', 'distinct', Rule::exists('professional_fields', 'id')->where('is_active', true)],
            'description' => ['sometimes', 'string', 'max:5000'], 'is_company' => ['sometimes', 'boolean'],
            'cr_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'tax_card' => ['sometimes', 'nullable', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', SecureUploadedFile::pdfOrRasterImage(), 'max:10240'],
            'remove_tax_card' => ['sometimes', 'boolean'],
            'country_id' => ['sometimes', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => ['sometimes', 'nullable', Rule::exists('cities', 'id')->where(fn ($q) => $q->where('country_id', $countryId)->where('is_active', true))],
            'size_band' => ['sometimes', Rule::enum(WorkspaceSizeBandEnum::class)], 'website_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'logo' => ['sometimes', 'nullable', 'file', 'mimetypes:image/png,image/jpeg,image/webp', SecureUploadedFile::rasterImage(), 'max:5120'],
            'remove_logo' => ['sometimes', 'boolean'], 'social_links' => ['sometimes', 'nullable', 'array', 'max:30'],
            'social_links.*.platform' => ['required', Rule::enum(WorkspaceSocialPlatformEnum::class)],
            'social_links.*.url' => [
                'required',
                'string',
                'max:2048',
                'regex:~^(?:https?://)?(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}(?::\d{1,5})?(?:[/?#][^\s]*)?$~i',
            ],
        ];
    }
}
