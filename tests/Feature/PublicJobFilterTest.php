<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\JobForms\Domain\Models\JobPosting;
use App\Modules\V1\JobForms\Domain\ValueObjects\JobPublishingStatusEnum;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicJobFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_jobs_are_filtered_by_professional_field_and_job_title(): void
    {
        $this->withoutMiddleware(CheckApiKey::class);
        $admin = $this->admin();
        $software = $this->field('Software Development', 'تطوير البرمجيات');
        $marketing = $this->field('Marketing', 'التسويق');
        $backend = JobTitle::query()->create(['name' => 'Backend Developer', 'is_active' => true]);
        $marketer = JobTitle::query()->create(['name' => 'Digital Marketer', 'is_active' => true]);
        $this->posting($admin, $software, $backend, 'Backend Developer');
        $this->posting($admin, $marketing, $marketer, 'Digital Marketer');

        $this->getJson('/api/v1/public/jobs/filters')
            ->assertOk()
            ->assertJsonCount(2, 'data.professional_fields')
            ->assertJsonCount(2, 'data.job_titles')
            ->assertJsonMissingPath('data.experience_ranges');

        $this->getJson("/api/v1/public/jobs?professional_field_id={$software->id}&job_title_id={$backend->id}")
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.jobs.0.job_title.id', $backend->id)
            ->assertJsonPath('data.jobs.0.professional_field.id', $software->id);

        $this->getJson("/api/v1/public/jobs?professional_field_id={$software->id}&job_title_id={$marketer->id}")
            ->assertOk()
            ->assertJsonPath('data.meta.total', 0);
    }

    private function admin(): Admin
    {
        $user = User::query()->create([
            'first_name' => 'Jobs',
            'last_name' => 'Admin',
            'email' => 'public-job-filter-admin@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN,
            'is_active' => true,
        ]);

        return Admin::query()->create(['user_id' => $user->id]);
    }

    private function field(string $english, string $arabic): ProfessionalField
    {
        return ProfessionalField::query()->create([
            'is_active' => true,
            'en' => ['name' => $english],
            'ar' => ['name' => $arabic],
        ]);
    }

    private function posting(Admin $admin, ProfessionalField $field, JobTitle $title, string $name): JobPosting
    {
        $posting = JobPosting::query()->create([
            'professional_field_id' => $field->id,
            'job_title_id' => $title->id,
            'title' => $name,
            'slug' => str($name)->slug().'-'.$title->id,
            'summary' => "Join us as a {$name}.",
            'about_role' => "About the {$name} role.",
            'work_type' => 'full_time',
            'work_mode' => 'remote',
            'status' => JobPublishingStatusEnum::PUBLISHED,
            'is_active' => true,
            'published_at' => now(),
            'created_by_admin_id' => $admin->id,
        ]);

        $posting->versions()->create([
            'version_number' => 1,
            'status' => 'published',
            'job_details_snapshot' => [
                'title' => $name,
                'summary' => "Join us as a {$name}.",
                'about_role' => "About the {$name} role.",
                'work_type' => 'full_time',
                'work_mode' => 'remote',
                'professional_field' => ['id' => $field->id, 'name' => $field->name],
                'job_title' => ['id' => $title->id, 'name' => $title->name],
            ],
            'identity_fields_snapshot' => [],
            'published_at' => now(),
        ]);

        return $posting;
    }
}
