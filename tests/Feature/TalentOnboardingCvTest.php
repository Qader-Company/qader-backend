<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\ProfessionalFields\Domain\ValueObjects\ProfessionalFormFieldEnum;
use App\Modules\V1\TalentApplications\Application\Contracts\ApplicationFormFieldPolicyProviderInterface;
use App\Modules\V1\TalentApplications\Application\Data\ApplicationFormFieldPolicy;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Talents\Domain\ValueObjects\OnboardingStepEnum;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TalentOnboardingCvTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Talent $talent;

    private ProfessionalField $professionalField;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->withoutMiddleware(CheckApiKey::class);
        $this->seed(PermissionSeeder::class);
        $this->app->instance(
            ApplicationFormFieldPolicyProviderInterface::class,
            new CvOnboardingFieldPolicy,
        );

        $this->professionalField = ProfessionalField::query()->create([
            'is_active' => true,
            'en' => ['name' => 'Software Development'],
            'ar' => ['name' => 'تطوير البرمجيات'],
        ]);
        $this->user = User::query()->create([
            'first_name' => 'Resume',
            'last_name' => 'Talent',
            'email' => 'onboarding-cv@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $this->talent = Talent::query()->create([
            'user_id' => $this->user->id,
            'professional_field_id' => $this->professionalField->id,
        ]);

        Sanctum::actingAs($this->user, ['access', 'talent']);
    }

    public function test_cv_is_required_when_the_talent_has_no_saved_cv(): void
    {
        $this->postJson('/api/v1/talent/onboarding/personal-information', [
            'professional_field_id' => $this->professionalField->id,
            'full_name' => 'Resume Talent',
        ])->assertUnprocessable()->assertJsonValidationErrors('cv');
    }

    public function test_existing_cv_is_returned_and_preserved_when_no_new_file_is_sent(): void
    {
        $this->saveCv('existing-resume.pdf');
        $mediaId = $this->talent->getFirstMedia('cv')->id;

        $this->postJson('/api/v1/talent/onboarding/personal-information', [
            'professional_field_id' => $this->professionalField->id,
            'full_name' => 'Updated Talent Name',
        ])->assertOk();

        $this->assertDatabaseHas('media', [
            'id' => $mediaId,
            'model_id' => $this->talent->id,
            'collection_name' => 'cv',
            'file_name' => 'existing-resume.pdf',
        ]);

        $this->getJson('/api/v1/talent/onboarding')
            ->assertOk()
            ->assertJsonPath('data.steps.0.data.cv.id', $mediaId)
            ->assertJsonPath('data.steps.0.data.cv.file_name', 'existing-resume.pdf')
            ->assertJsonPath('data.steps.0.data.cv.size', $this->validPdf()->getSize());
    }

    public function test_uploading_a_new_cv_replaces_the_saved_file(): void
    {
        $this->saveCv('old-resume.pdf');

        $this->post('/api/v1/talent/onboarding/personal-information', [
            'professional_field_id' => $this->professionalField->id,
            'full_name' => 'Resume Talent',
            'cv' => $this->validPdf('new-resume.pdf'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(1, $this->talent->fresh()->getMedia('cv')->count());
        $this->assertSame('new-resume.pdf', $this->talent->fresh()->getFirstMedia('cv')->file_name);
    }

    private function saveCv(string $fileName): void
    {
        $this->talent
            ->addMedia($this->validPdf($fileName))
            ->toMediaCollection('cv', 'local');
    }

    private function validPdf(string $fileName = 'resume.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $fileName,
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF",
        );
    }
}

class CvOnboardingFieldPolicy implements ApplicationFormFieldPolicyProviderInterface
{
    public function all(?int $professionalFieldId): array
    {
        return collect(OnboardingStepEnum::cases())
            ->mapWithKeys(fn (OnboardingStepEnum $step): array => [
                $step->value => $this->forStep($professionalFieldId, $step),
            ])
            ->all();
    }

    public function forStep(
        ?int $professionalFieldId,
        OnboardingStepEnum $step,
    ): ApplicationFormFieldPolicy {
        if ($step !== OnboardingStepEnum::PERSONAL_INFORMATION) {
            return new ApplicationFormFieldPolicy([], []);
        }

        $fields = [
            ProfessionalFormFieldEnum::PROFESSIONAL_FIELD->value,
            ProfessionalFormFieldEnum::FULL_NAME->value,
            ProfessionalFormFieldEnum::CV->value,
        ];

        return new ApplicationFormFieldPolicy($fields, $fields);
    }
}
