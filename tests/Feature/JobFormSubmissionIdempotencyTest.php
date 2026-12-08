<?php

namespace Tests\Feature;

use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\JobForms\Application\Services\JobFormWorkflow;
use App\Modules\V1\JobForms\Domain\Models\JobPosting;
use App\Modules\V1\JobForms\Domain\ValueObjects\JobFormVersionStatusEnum;
use App\Modules\V1\JobForms\Domain\ValueObjects\JobPublishingStatusEnum;
use App\Modules\V1\JobForms\Presentation\Http\Resources\JobSubmissionResource;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class JobFormSubmissionIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_exact_retry_returns_the_original_submission_without_duplication(): void
    {
        $posting = $this->publishedPosting();
        $key = (string) Str::uuid();
        $workflow = app(JobFormWorkflow::class);

        $first = $workflow->submit($posting, $this->submissionData($key));
        $retry = $workflow->submit($posting, $this->submissionData($key));

        $this->assertSame($first->id, $retry->id);
        $this->assertNotNull($first->request_fingerprint);
        $this->assertDatabaseCount('job_form_submissions', 1);
    }

    public function test_reusing_the_key_with_different_content_is_rejected(): void
    {
        $posting = $this->publishedPosting();
        $key = (string) Str::uuid();
        $workflow = app(JobFormWorkflow::class);

        $workflow->submit($posting, $this->submissionData($key));

        $this->expectException(ConflictHttpException::class);

        $workflow->submit($posting, [
            ...$this->submissionData($key),
            'phone_number' => '1009999999',
        ]);
    }

    public function test_submission_resource_returns_the_cv_size(): void
    {
        $submission = app(JobFormWorkflow::class)->submit(
            $this->publishedPosting(),
            $this->submissionData((string) Str::uuid()),
        )->fresh()->load('media');

        $data = (new JobSubmissionResource($submission))->resolve(Request::create('/'));

        $this->assertSame($submission->getFirstMedia('cv')->size, $data['cv']['size']);
        $this->assertGreaterThan(0, $data['cv']['size']);
    }

    private function publishedPosting(): JobPosting
    {
        $user = User::query()->create([
            'first_name' => 'Job',
            'last_name' => 'Admin',
            'email' => Str::uuid().'@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $admin = Admin::query()->create(['user_id' => $user->id]);
        $field = ProfessionalField::query()->create([
            'is_active' => true,
            'en' => ['name' => 'Software Development'],
            'ar' => ['name' => 'تطوير البرمجيات'],
        ]);
        $title = JobTitle::query()->create([
            'name' => 'Backend Developer',
            'is_active' => true,
        ]);
        $posting = JobPosting::query()->create([
            'professional_field_id' => $field->id,
            'job_title_id' => $title->id,
            'title' => 'Backend Developer',
            'slug' => 'backend-developer-'.Str::lower(Str::random(8)),
            'summary' => 'Build backend services.',
            'about_role' => 'Backend role.',
            'work_type' => 'full_time',
            'work_mode' => 'remote',
            'status' => JobPublishingStatusEnum::PUBLISHED,
            'is_active' => true,
            'published_at' => now(),
            'created_by_admin_id' => $admin->id,
        ]);
        $posting->versions()->create([
            'version_number' => 1,
            'status' => JobFormVersionStatusEnum::PUBLISHED,
            'job_details_snapshot' => ['title' => 'Backend Developer'],
            'identity_fields_snapshot' => ['applicant_name', 'email', 'phone_country_code', 'phone_number', 'cv'],
            'published_at' => now(),
        ]);

        return $posting;
    }

    /** @return array<string, mixed> */
    private function submissionData(string $key): array
    {
        return [
            'applicant_name' => 'Ahmed Hassan',
            'email' => 'AHMED@example.test',
            'phone_country_code' => '+20',
            'phone_number' => '1001234567',
            'cv' => UploadedFile::fake()->createWithContent('resume.pdf', "%PDF-1.4\nresume-content"),
            'consent' => true,
            'idempotency_key' => $key,
            'answers' => [],
        ];
    }
}
