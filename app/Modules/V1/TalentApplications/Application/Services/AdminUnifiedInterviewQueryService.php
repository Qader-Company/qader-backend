<?php

namespace App\Modules\V1\TalentApplications\Application\Services;

use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\HiringRequests\Domain\Models\HiringInterview;
use App\Modules\V1\TalentApplications\Domain\Models\Interview;
use App\Modules\V1\Users\Domain\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AdminUnifiedInterviewQueryService
{
    public function __construct(
        private readonly InterviewStateSynchronizer $synchronizer,
        private readonly AdminInterviewQueryService $applicationInterviews,
    ) {}

    public function paginate(array $filters, Admin $actor, User $user): LengthAwarePaginator
    {
        $application = Interview::query()->whereHas('application.talent');
        $hiring = HiringInterview::query()->whereHas('item.hiringRequest');

        $this->applyApplicationFilters($application, $filters, $actor);
        $this->applyHiringFilters($hiring, $filters, $actor);

        $applicationIndex = $application->selectRaw("'talent_application' as source_type, interviews.id, interviews.created_at");
        $hiringIndex = $hiring->selectRaw("'hiring_request' as source_type, hiring_interviews.id, hiring_interviews.created_at");

        $paginator = DB::query()
            ->fromSub($applicationIndex->toBase()->unionAll($hiringIndex->toBase()), 'interview_index')
            ->orderBy('created_at', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->orderBy('id', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->paginate((int) ($filters['per_page'] ?? 20));

        $rows = $paginator->getCollection();
        $applicationIds = $rows->where('source_type', 'talent_application')->pluck('id');
        $hiringIds = $rows->where('source_type', 'hiring_request')->pluck('id');

        $applications = Interview::query()
            ->with([
                'application.talent.user', 'application.talent.jobTitle', 'admins.user', 'slots',
                'evaluation.evaluator.user',
            ])
            ->whereKey($applicationIds)
            ->get()
            ->mapWithKeys(function (Interview $interview) use ($actor, $user): array {
                $interview = $this->synchronizer->synchronize($interview);
                $interview->setAttribute(
                    'available_actions',
                    $this->applicationInterviews->availableActions($interview, $user, $actor),
                );

                return [$interview->getKey() => $interview];
            });

        $hiringInterviews = HiringInterview::query()
            ->with([
                'item.talent.user', 'item.jobTitle', 'item.hiringRequest.workspace',
                'item.hiringRequest.assignedAdmin.user', 'proposedByAdmin.user', 'confirmedByAdmin.user',
            ])
            ->whereKey($hiringIds)
            ->get()
            ->keyBy('id');

        $paginator->setCollection($rows->map(fn (object $row) => $row->source_type === 'talent_application'
            ? $applications->get($row->id)
            : $hiringInterviews->get($row->id))->filter()->values());

        return $paginator;
    }

    private function applyApplicationFilters(Builder $query, array $filters, Admin $actor): void
    {
        if (($filters['scope'] ?? 'all') === 'my') {
            $query->whereHas('application', fn (Builder $application) => $application
                ->where('assigned_admin_id', $actor->id));
        }
        if (isset($filters['interviewer_admin_id'])) {
            $query->whereHas('admins', fn (Builder $admins) => $admins
                ->whereKey($filters['interviewer_admin_id']));
        }
        $this->applyStatuses($query, $filters['status'] ?? [], [
            'awaiting_slot_selection', 'awaiting_new_slots', 'confirmed', 'in_progress', 'completed', 'cancelled',
        ]);
        $interviewTypes = $filters['interview_type'] ?? $filters['type'] ?? [];
        if ($interviewTypes !== []) {
            $query->whereIn('type', $interviewTypes);
        }
        if (isset($filters['scheduled_from'])) {
            $query->whereHas('slots', fn (Builder $slots) => $slots
                ->whereDate('starts_at', '>=', $filters['scheduled_from']));
        }
        if (isset($filters['scheduled_to'])) {
            $query->whereHas('slots', fn (Builder $slots) => $slots
                ->whereDate('starts_at', '<=', $filters['scheduled_to']));
        }
        if (($filters['search'] ?? '') !== '') {
            $search = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->whereHas('application', fn (Builder $application) => $application->where(
                fn (Builder $application) => $application
                    ->where('submission_snapshot->user->first_name', 'like', $search)
                    ->orWhere('submission_snapshot->user->last_name', 'like', $search)
                    ->orWhere('submission_snapshot->user->email', 'like', $search),
            ));
        }
    }

    private function applyHiringFilters(Builder $query, array $filters, Admin $actor): void
    {
        if (($filters['scope'] ?? 'all') === 'my') {
            $query->whereHas('item.hiringRequest', fn (Builder $request) => $request
                ->where('assigned_admin_id', $actor->id));
        }
        if (isset($filters['interviewer_admin_id'])) {
            $adminId = $filters['interviewer_admin_id'];
            $query->where(fn (Builder $query) => $query
                ->where('proposed_by_admin_id', $adminId)
                ->orWhere('confirmed_by_admin_id', $adminId)
                ->orWhereHas('item.hiringRequest', fn (Builder $request) => $request
                    ->where('assigned_admin_id', $adminId)));
        }
        $this->applyStatuses($query, $filters['status'] ?? [], [
            'awaiting_responses', 'awaiting_admin_confirmation', 'awaiting_reschedule',
            'confirmed', 'in_progress', 'completed', 'cancelled',
        ]);
        if (($filters['interview_type'] ?? $filters['type'] ?? []) !== []) {
            $query->whereRaw('1 = 0');
        }
        if (isset($filters['scheduled_from'])) {
            $query->whereDate('starts_at', '>=', $filters['scheduled_from']);
        }
        if (isset($filters['scheduled_to'])) {
            $query->whereDate('starts_at', '<=', $filters['scheduled_to']);
        }
        if (($filters['search'] ?? '') !== '') {
            $search = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->whereHas('item', fn (Builder $item) => $item->where(function (Builder $item) use ($search): void {
                $item->where('reference', 'like', $search)
                    ->orWhereHas('talent.user', fn (Builder $user) => $user
                        ->where('first_name', 'like', $search)
                        ->orWhere('last_name', 'like', $search)
                        ->orWhere('email', 'like', $search))
                    ->orWhereHas('jobTitle', fn (Builder $jobTitle) => $jobTitle->where('name', 'like', $search))
                    ->orWhereHas('hiringRequest', fn (Builder $request) => $request
                        ->where('reference', 'like', $search)
                        ->orWhereHas('workspace', fn (Builder $workspace) => $workspace->where('name', 'like', $search)));
            }));
        }
    }

    private function applyStatuses(Builder $query, array $requested, array $supported): void
    {
        if ($requested === []) {
            return;
        }

        $statuses = array_values(array_intersect($requested, $supported));
        $statuses === [] ? $query->whereRaw('1 = 0') : $query->whereIn('status', $statuses);
    }
}
