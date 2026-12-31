<?php

namespace App\Modules\V1\TalentApplications\Domain\Models;

use Illuminate\Database\Eloquent\Model;

class TalentQuizQuestion extends Model
{
    protected $fillable = ['job_title_id', 'type', 'prompt', 'options', 'correct_option_index', 'is_active'];

    protected function casts(): array
    {
        return ['options' => 'array', 'correct_option_index' => 'integer', 'is_active' => 'boolean'];
    }
}
