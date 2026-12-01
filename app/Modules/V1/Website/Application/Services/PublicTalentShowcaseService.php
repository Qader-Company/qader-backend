<?php

namespace App\Modules\V1\Website\Application\Services;

use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\TalentMarketplace\Application\Services\TalentMarketplaceService;
use App\Modules\V1\Talents\Domain\Models\Talent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublicTalentShowcaseService
{
    private const TALENTS_PER_FIELD = 4;

    public function __construct(
        private readonly TalentMarketplaceService $marketplace,
    ) {}

    /** @return Collection<int, array{slug: string, name: string, talents: Collection}> */
    public function groups(): Collection
    {
        $fields = ProfessionalField::query()
            ->where('is_active', true)
            ->with('translations')
            ->orderBy('id')
            ->get();
        $allIds = $this->topTalentIds();
        $fieldTalentIds = $this->topTalentIdsByField();
        $talents = $this->loadTalents($allIds->merge($fieldTalentIds->flatten())->unique()->values())
            ->keyBy('id');
        $groups = collect([
            [
                'slug' => 'all',
                'name' => __('website.all_specializations'),
                'talents' => $allIds->map(fn (int $id) => $talents->get($id))->filter()->values(),
            ],
        ]);

        $fields->each(function (ProfessionalField $field) use ($fieldTalentIds, $groups, $talents): void {
            $fieldTalents = $fieldTalentIds->get($field->id, collect())
                ->map(fn (int $id) => $talents->get($id))
                ->filter()
                ->values();

            if ($fieldTalents->isEmpty()) {
                return;
            }

            $groups->push([
                'slug' => $field->slug,
                'name' => $field->name,
                'talents' => $fieldTalents,
            ]);
        });

        return $groups;
    }

    /** @return Collection<int, int> */
    private function topTalentIds(): Collection
    {
        return $this->marketplace
            ->eligibleQuery()
            ->whereHas('professionalField', fn (Builder $query) => $query->where('is_active', true))
            ->orderByDesc($this->latestAcceptanceQuery())
            ->orderBy('talents.id')
            ->limit(self::TALENTS_PER_FIELD)
            ->pluck('talents.id');
    }

    /** @return Collection<int, Collection<int, int>> */
    private function topTalentIdsByField(): Collection
    {
        $candidates = $this->marketplace
            ->eligibleQuery()
            ->whereHas('professionalField', fn (Builder $query) => $query->where('is_active', true))
            ->select(['talents.id', 'talents.professional_field_id'])
            ->selectSub($this->latestAcceptanceQuery(), 'accepted_at');
        $ranked = DB::query()
            ->fromSub($candidates, 'candidates')
            ->select(['id', 'professional_field_id'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY professional_field_id ORDER BY accepted_at DESC, id ASC) AS field_rank');

        return DB::query()
            ->fromSub($ranked, 'ranked_talents')
            ->where('field_rank', '<=', self::TALENTS_PER_FIELD)
            ->orderBy('professional_field_id')
            ->orderBy('field_rank')
            ->get()
            ->groupBy('professional_field_id')
            ->map(fn (Collection $rows): Collection => $rows->pluck('id')->map(fn ($id): int => (int) $id));
    }

    /** @param Collection<int, int> $ids */
    private function loadTalents(Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }

        return Talent::query()
            ->whereIn('id', $ids)
            ->with([
                'jobTitle',
                'residenceCountry.translations',
                'expectedCurrency.translations',
                'skills' => fn ($query) => $query
                    ->where('skills.is_active', true)
                    ->orderBy('skills.name'),
            ])
            ->get();
    }

    private function latestAcceptanceQuery(): Builder
    {
        return TalentApplication::query()
            ->selectRaw('MAX(review_decided_at)')
            ->whereColumn('talent_applications.talent_id', 'talents.id')
            ->where('status', TalentApplicationStatusEnum::ACCEPTED->value);
    }
}
