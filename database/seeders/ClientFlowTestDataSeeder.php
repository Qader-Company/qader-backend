<?php

namespace Database\Seeders;

use App\Modules\V1\AccessControl\Domain\Models\WorkspaceRole;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\Cities\Domain\Models\City;
use App\Modules\V1\ContractTypes\Domain\Models\ContractType;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use App\Modules\V1\HiringRequests\Domain\Models\HiringInterview;
use App\Modules\V1\HiringRequests\Domain\Models\HiringOffer;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestEvent;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringContractTypeEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringInterviewResponseEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringInterviewStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferPartyEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentStatusEnum;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\Models\TalentEvaluation;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Talents\Domain\ValueObjects\SeniorityLevelEnum;
use App\Modules\V1\Talents\Domain\ValueObjects\WorkModeEnum;
use App\Modules\V1\Talents\Domain\ValueObjects\WorkTypeEnum;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use App\Modules\V1\Workspaces\Domain\ValueObjects\WorkspaceMemberStatusEnum;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ClientFlowTestDataSeeder extends Seeder
{
    private const WORKSPACE_ID = 3;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Client flow test data may only be seeded in local or testing environments.');
        }

        DB::transaction(function (): void {
            $workspace = Workspace::query()->findOrFail(self::WORKSPACE_ID);
            $workspace->load('owner.user');

            if ($workspace->owner?->user?->email !== 'client@qader.test') {
                throw new RuntimeException('Workspace 3 is not owned by client@qader.test.');
            }

            $admin = Admin::query()->with('user')->firstOrFail();
            $currency = Currency::query()->where('code', 'USD')->first() ?? Currency::query()->firstOrFail();
            $jobTitle = JobTitle::query()->orderBy('id')->firstOrFail();
            $contractType = ContractType::query()->where('type', HiringContractTypeEnum::MANAGED->value)->first();
            $member = $this->ownerMember($workspace);

            $expertTalent = $this->acceptedTalent(
                'expert-opinion',
                $jobTitle,
                $currency,
                $admin,
                true,
                'talent@qader.test',
            );
            $interviewTalent = $this->acceptedTalent('confirmed-interview', $jobTitle, $currency, $admin);
            $rejectedTalent = $this->acceptedTalent('rejected', $jobTitle, $currency, $admin);
            $replacementTalent = $this->acceptedTalent('replacement', $jobTitle, $currency, $admin);

            $payment = $this->unlockExpertOpinion($workspace, $expertTalent);
            [$completedRequest, $acceptedItem] = $this->completedHire(
                $workspace,
                $member,
                $admin,
                $expertTalent,
                $currency,
                $contractType,
            );
            [$interviewRequest, $interviewItem, $interview] = $this->confirmedInterview(
                $workspace,
                $member,
                $admin,
                $interviewTalent,
                $currency,
                $contractType,
            );
            [$replacementRequest, $rejectedItem] = $this->rejectedReplacementSource(
                $workspace,
                $member,
                $admin,
                $rejectedTalent,
                $currency,
                $contractType,
            );

            $this->command?->info(json_encode([
                'workspace_id' => $workspace->id,
                'expert_opinion' => [
                    'talent_id' => $expertTalent->id,
                    'payment_reference' => $payment->reference,
                ],
                'hired_talent' => [
                    'hiring_request_id' => $completedRequest->id,
                    'item_id' => $acceptedItem->id,
                ],
                'confirmed_interview' => [
                    'hiring_request_id' => $interviewRequest->id,
                    'item_id' => $interviewItem->id,
                    'interview_id' => $interview->id,
                    'starts_at' => $interview->starts_at?->toIso8601String(),
                    'ends_at' => $interview->ends_at?->toIso8601String(),
                ],
                'suggested_replacements' => [
                    'hiring_request_id' => $replacementRequest->id,
                    'rejected_item_id' => $rejectedItem->id,
                    'eligible_talent_id' => $replacementTalent->id,
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        });
    }

    private function ownerMember(Workspace $workspace): WorkspaceMember
    {
        $member = WorkspaceMember::withTrashed()->firstOrNew([
            'workspace_id' => $workspace->id,
            'client_id' => $workspace->owner_client_id,
        ]);
        $member->fill([
            'status' => WorkspaceMemberStatusEnum::ACTIVE,
            'joined_at' => $member->joined_at ?? now(),
        ]);
        $member->deleted_at = null;
        $member->removed_from_trash_at = null;
        $member->save();

        $ownerRole = WorkspaceRole::withTrashed()->firstOrNew([
            'workspace_id' => $workspace->id,
            'key' => 'owner',
        ]);
        $ownerRole->fill([
            'name_en' => 'Owner',
            'name_ar' => 'المالك',
            'is_active' => true,
        ]);
        $ownerRole->deleted_at = null;
        $ownerRole->removed_from_trash_at = null;
        $ownerRole->save();
        $member->roles()->syncWithoutDetaching([$ownerRole->id]);

        return $member;
    }

    private function acceptedTalent(
        string $key,
        JobTitle $jobTitle,
        Currency $currency,
        Admin $admin,
        bool $withEvaluation = false,
        ?string $existingEmail = null,
    ): Talent {
        $user = $existingEmail === null
            ? User::query()->updateOrCreate([
                'email' => "qa.client-flow.{$key}@qader.test",
                'type' => PortalTypeEnum::TALENT,
            ], [
                'first_name' => 'QA',
                'last_name' => Str::headline($key),
                'password' => 'Password123!',
                'is_active' => true,
                'email_verified_at' => now(),
            ])
            : User::query()
                ->where('email', $existingEmail)
                ->where('type', PortalTypeEnum::TALENT)
                ->firstOrFail();

        if ($existingEmail !== null) {
            $user->forceFill([
                'is_active' => true,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
        }

        $residenceCountryId = Country::query()->where('code', 'EG')->value('id');
        $residenceCityId = City::query()
            ->where('country_id', $residenceCountryId)
            ->orderBy('id')
            ->value('id');

        $talent = Talent::query()->updateOrCreate(['user_id' => $user->id], [
            'phone_country_code' => '+20',
            'phone_number' => '1000000000',
            'residence_country_id' => $residenceCountryId,
            'residence_city_id' => $residenceCityId,
            'job_title_id' => $jobTitle->id,
            'seniority_level' => SeniorityLevelEnum::SENIOR,
            'years_of_experience' => 7,
            'professional_summary' => 'QA fixture for the client hiring flow.',
            'linkedin_url' => 'https://www.linkedin.com/in/qa-client-flow',
            'profile_completion_percentage' => 100,
            'onboarding_completed_at' => now(),
            'notice_period_days' => 30,
            'expected_salary_min' => 5000,
            'expected_salary_max' => 8000,
            'expected_currency_id' => $currency->id,
            'is_profile_active' => true,
        ]);

        $application = TalentApplication::query()->updateOrCreate([
            'talent_id' => $talent->id,
            'status' => TalentApplicationStatusEnum::ACCEPTED,
        ], [
            'submitted_at' => now()->subDays(10),
            'profile_completion_at_submission' => 100,
            'snapshot_version' => 1,
            'snapshot_captured_at' => now()->subDays(10),
            'assigned_admin_id' => $admin->id,
            'review_decided_by_admin_id' => $admin->id,
            'review_decided_at' => now()->subDays(5),
        ]);

        if ($withEvaluation) {
            TalentEvaluation::query()->updateOrCreate(['application_id' => $application->id], [
                'evaluator_admin_id' => $admin->id,
                'technical_skills_rating' => 4,
                'communication_skills_rating' => 4,
                'problem_solving_rating' => 5,
                'soft_skills_rating' => 4,
                'recommended_salary_min' => 5500,
                'recommended_salary_max' => 7500,
                'currency_id' => $currency->id,
                'hr_report' => 'Strong communication and professional conduct.',
                'technical_report' => 'Strong technical foundations and delivery skills.',
                'psychology_report' => 'Adaptable and collaborative under pressure.',
            ]);
        }

        return $talent;
    }

    private function unlockExpertOpinion(Workspace $workspace, Talent $talent): Payment
    {
        $purchaseKey = hash('sha256', "qa-expert-opinion-{$workspace->owner_client_id}-{$talent->id}");
        $payment = Payment::query()->firstOrCreate(['purchase_key' => $purchaseKey], [
            'reference' => (string) Str::uuid(),
            'payer_user_id' => $workspace->owner->user_id,
            'owner_client_id' => $workspace->owner_client_id,
            'talent_id' => $talent->id,
            'service' => PaidServiceEnum::QADER_EXPERT_OPINION,
            'amount' => 250,
            'currency' => 'EGP',
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ]);
        $payment->forceFill([
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ])->save();

        return $payment;
    }

    private function completedHire(
        Workspace $workspace,
        WorkspaceMember $member,
        Admin $admin,
        Talent $talent,
        Currency $currency,
        ?ContractType $contractType,
    ): array {
        $request = $this->request('HR-QA-HIRED', $workspace, $member, $admin, HiringRequestStatusEnum::COMPLETED);
        $item = $this->item('RI-QA-HIRED', $request, $talent, $contractType, HiringRequestItemStatusEnum::ACCEPTED);
        $this->offer($item, $admin, $currency, HiringOfferStatusEnum::ACCEPTED);
        HiringRequestEvent::query()->updateOrCreate([
            'hiring_request_id' => $request->id,
            'action' => 'completed',
        ], [
            'request_item_id' => null,
            'actor_user_id' => $admin->user_id,
            'data' => ['source' => 'client-flow-test-data'],
            'created_at' => now()->subDay(),
        ]);

        return [$request, $item];
    }

    private function confirmedInterview(
        Workspace $workspace,
        WorkspaceMember $member,
        Admin $admin,
        Talent $talent,
        Currency $currency,
        ?ContractType $contractType,
    ): array {
        $request = $this->request('HR-QA-INTERVIEW', $workspace, $member, $admin, HiringRequestStatusEnum::ACTIVE);
        $item = $this->item('RI-QA-INTERVIEW', $request, $talent, $contractType, HiringRequestItemStatusEnum::INTERVIEW);
        $this->offer($item, $admin, $currency, HiringOfferStatusEnum::ACCEPTED);
        $interview = HiringInterview::query()->updateOrCreate(['request_item_id' => $item->id], [
            'status' => HiringInterviewStatusEnum::CONFIRMED,
            'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addMinutes(55),
            'proposed_by_admin_id' => $admin->id,
            'proposed_at' => now()->subMinutes(15),
            'client_response' => HiringInterviewResponseEnum::ACCEPTED,
            'client_responded_at' => now()->subMinutes(12),
            'talent_response' => HiringInterviewResponseEnum::ACCEPTED,
            'talent_responded_at' => now()->subMinutes(10),
            'confirmed_by_admin_id' => $admin->id,
            'confirmed_at' => now()->subMinutes(8),
            'google_calendar_event_id' => 'qa-client-flow-interview',
            'meeting_url' => 'https://meet.google.com/qa-client-flow',
        ]);

        return [$request, $item, $interview];
    }

    private function rejectedReplacementSource(
        Workspace $workspace,
        WorkspaceMember $member,
        Admin $admin,
        Talent $talent,
        Currency $currency,
        ?ContractType $contractType,
    ): array {
        $request = $this->request('HR-QA-REPLACEMENTS', $workspace, $member, $admin, HiringRequestStatusEnum::ACTIVE);
        $item = $this->item('RI-QA-REJECTED', $request, $talent, $contractType, HiringRequestItemStatusEnum::REJECTED);
        $item->forceFill(['rejection_reason' => 'QA fixture for suggested replacements.'])->save();
        $this->offer($item, $admin, $currency, HiringOfferStatusEnum::REJECTED);

        return [$request, $item];
    }

    private function request(
        string $reference,
        Workspace $workspace,
        WorkspaceMember $member,
        Admin $admin,
        HiringRequestStatusEnum $status,
    ): HiringRequest {
        return HiringRequest::query()->updateOrCreate(['reference' => $reference], [
            'workspace_id' => $workspace->id,
            'created_by_member_id' => $member->id,
            'assigned_admin_id' => $admin->id,
            'status' => $status,
            'submitted_at' => now()->subDays(2),
            'started_at' => now()->subDays(2),
        ]);
    }

    private function item(
        string $reference,
        HiringRequest $request,
        Talent $talent,
        ?ContractType $contractType,
        HiringRequestItemStatusEnum $status,
    ): HiringRequestItem {
        return HiringRequestItem::query()->updateOrCreate(['reference' => $reference], [
            'hiring_request_id' => $request->id,
            'talent_id' => $talent->id,
            'job_title_id' => $talent->job_title_id,
            'contract_type' => HiringContractTypeEnum::MANAGED,
            'contract_type_id' => $contractType?->id,
            'contract_configuration_snapshot' => null,
            'interview_required' => true,
            'status' => $status,
        ]);
    }

    private function offer(
        HiringRequestItem $item,
        Admin $admin,
        Currency $currency,
        HiringOfferStatusEnum $status,
    ): HiringOffer {
        return HiringOffer::query()->updateOrCreate(['request_item_id' => $item->id], [
            'proposed_by' => HiringOfferPartyEnum::CLIENT,
            'sent_by_admin_id' => $admin->id,
            'salary_amount' => 6500,
            'currency_id' => $currency->id,
            'work_type' => WorkTypeEnum::FULL_TIME,
            'work_mode' => WorkModeEnum::HYBRID,
            'work_start_day' => 'sunday',
            'work_end_day' => 'thursday',
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
            'hybrid_work_days' => ['thursday'],
            'work_hours' => 8,
            'notice_period_days' => 30,
            'work_location' => 'Cairo, Egypt',
            'work_latitude' => 30.0444200,
            'work_longitude' => 31.2357120,
            'status' => $status,
            'sent_at' => now()->subDays(2),
            'response_due_at' => now()->addDay(),
            'responded_at' => now()->subDay(),
        ]);
    }
}
