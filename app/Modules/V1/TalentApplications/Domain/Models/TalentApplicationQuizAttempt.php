<?php

namespace App\Modules\V1\TalentApplications\Domain\Models;

use Illuminate\Database\Eloquent\Model;

class TalentApplicationQuizAttempt extends Model
{
    protected $fillable = ['questions', 'answers', 'started_at', 'expires_at', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'answers' => 'array',
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }
}
