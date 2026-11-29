<?php

namespace App\Modules\V1\Workspaces\Presentation\Http\Requests;

use App\Modules\V1\Workspaces\Domain\ValueObjects\WorkspaceSizeBandEnum;
use App\Modules\V1\Workspaces\Domain\ValueObjects\WorkspaceSocialPlatformEnum;
use App\Support\Validation\SecureUploadedFile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWorkspaceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'industry_ids' => ['required', 'array', 'min:1'],
            'industry_ids.*' => ['required', 'integer', 'distinct', Rule::exists('industries', 'id')->where('is_active', true)],
            'professional_field_ids' => ['required', 'array', 'min:1'],
            'professional_field_ids.*' => ['required', 'integer', 'distinct', Rule::exists('professional_fields', 'id')->where('is_active', true)],
            'description' => ['required', 'string', 'max:5000'], 'is_company' => ['required', 'boolean'],
            'cr_number' => ['nullable', 'string', 'max:64'],
            'tax_card' => ['nullable', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', SecureUploadedFile::pdfOrRasterImage(), 'max:10240'],
            'country_id' => ['required', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => ['nullable', Rule::exists('cities', 'id')->where(fn ($q) => $q->where('country_id', $this->input('country_id'))->where('is_active', true))],
            'size_band' => ['required', Rule::enum(WorkspaceSizeBandEnum::class)],
            'website_url' => ['nullable', 'url', 'max:2048'],
            'logo' => ['nullable', 'file', 'mimetypes:image/png,image/jpeg,image/webp', SecureUploadedFile::rasterImage(), 'max:5120'],
            'social_links' => ['nullable', 'array', 'max:30'],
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
