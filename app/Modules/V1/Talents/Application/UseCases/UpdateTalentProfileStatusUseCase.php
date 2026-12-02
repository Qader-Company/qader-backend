<?php

namespace App\Modules\V1\Talents\Application\UseCases;

use App\Modules\V1\Talents\Domain\Models\Talent;

class UpdateTalentProfileStatusUseCase
{
    public function execute(Talent $talent, bool $isActive): Talent
    {
        $talent->update(['is_profile_active' => $isActive]);

        return $talent->refresh();
    }
}
