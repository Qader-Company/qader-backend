<?php

namespace Tests\Feature;

use Database\Seeders\CitySeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\IndustrySeeder;
use Database\Seeders\JobTitleSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ProfessionalFieldSeeder;
use Database\Seeders\SkillSeeder;
use Database\Seeders\TalentQuizQuestionSeeder;
use Database\Seeders\ToolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MasterDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_sample_quiz_bank_seeds_active_job_titles_and_preserves_changes_on_rerun(): void
    {
        $this->seed([JobTitleSeeder::class, TalentQuizQuestionSeeder::class]);

        $this->assertDatabaseCount('talent_quiz_questions', 18);
        $backend = DB::table('job_titles')->where('name', 'Backend Developer')->value('id');
        $questions = DB::table('talent_quiz_questions')->where('job_title_id', $backend);
        $this->assertSame(3, $questions->count());
        $this->assertSame(1, (clone $questions)->where('type', 'text')->count());

        $questionId = (clone $questions)->where('type', 'multiple_choice')->value('id');
        DB::table('talent_quiz_questions')->where('id', $questionId)->update(['is_active' => false]);
        $this->seed(TalentQuizQuestionSeeder::class);

        $this->assertDatabaseCount('talent_quiz_questions', 18);
        $this->assertDatabaseHas('talent_quiz_questions', ['id' => $questionId, 'is_active' => false]);
    }

    public function test_master_data_seeders_are_complete_and_idempotent(): void
    {
        $seeders = [
            CountrySeeder::class,
            CitySeeder::class,
            LanguageSeeder::class,
            ProfessionalFieldSeeder::class,
            JobTitleSeeder::class,
            SkillSeeder::class,
            ToolSeeder::class,
            CurrencySeeder::class,
            IndustrySeeder::class,
        ];

        $this->seed($seeders);
        $counts = collect([
            'countries', 'cities', 'languages', 'professional_fields', 'job_titles',
            'skills', 'tools', 'currencies', 'industries',
        ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()]);

        $this->seed($seeders);

        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), "{$table} seeder is not idempotent.");
        }

        foreach (['USD', 'EGP', 'SAR'] as $code) {
            $this->assertDatabaseHas('currencies', ['code' => $code, 'is_active' => true]);
        }

        $this->assertSame(3, DB::table('currencies')->where('is_active', true)->count());

        foreach (['QA', 'KW', 'BH', 'OM', 'JO'] as $code) {
            $this->assertDatabaseHas('countries', ['code' => $code, 'is_active' => true]);
        }

        foreach (['Data & Analytics', 'Project Management', 'Administrative Support', 'Legal & Compliance'] as $name) {
            $this->assertDatabaseHas('professional_field_translations', ['locale' => 'en', 'name' => $name]);
        }

        $this->assertDatabaseHas('job_titles', ['name' => 'Data Analyst', 'is_active' => true]);
        $this->assertDatabaseHas('skills', ['name' => 'Data Analysis', 'is_active' => true]);
        $this->assertDatabaseHas('tools', ['name' => 'Power BI', 'is_active' => true]);
        $this->assertDatabaseHas('industries', ['slug' => 'telecommunications', 'is_active' => true]);
    }
}
