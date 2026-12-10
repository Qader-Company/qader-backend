<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAdminTalentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'state' => ['nullable', 'array'],
            'state.*' => [Rule::in(['accepted', 'rejected', 'blacklisted'])],
            'rejection_stage' => ['nullable', Rule::in(['before_interview', 'after_interview'])],
            'job_title_id' => ['nullable', 'integer', 'exists:job_titles,id'],
            'reviewer_admin_id' => ['nullable', 'integer', 'exists:admins,id'],
            'decided_by_admin_id' => ['nullable', 'integer', 'exists:admins,id'],
            'submitted_from' => ['nullable', 'date'],
            'submitted_to' => ['nullable', 'date', 'after_or_equal:submitted_from'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'state' => ['description' => 'Filter by one or more talent states: accepted, rejected, or blacklisted.', 'example' => ['accepted']],
            'rejection_stage' => ['description' => 'Filter rejected talents by before_interview or after_interview.', 'example' => 'after_interview'],
            'job_title_id' => ['description' => 'Filter by job title ID.', 'example' => 10],
            'reviewer_admin_id' => ['description' => 'Filter by the assigned reviewer admin ID.', 'example' => 3],
            'decided_by_admin_id' => ['description' => 'Filter by the admin who made the final decision.', 'example' => 3],
            'submitted_from' => ['description' => 'Include applications submitted on or after this date.', 'example' => '2026-12-01'],
            'submitted_to' => ['description' => 'Include applications submitted on or before this date.', 'example' => '2026-12-10'],
            'search' => ['description' => 'Search by talent name, email, or talent code.', 'example' => 'QDR-2847'],
            'sort' => ['description' => 'Sort by decision date: newest or oldest.', 'example' => 'newest'],
            'per_page' => ['description' => 'Number of records per page.', 'example' => 20],
        ];
    }
}
