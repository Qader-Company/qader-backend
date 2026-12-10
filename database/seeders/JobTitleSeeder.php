<?php

namespace Database\Seeders;

use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class JobTitleSeeder extends Seeder
{
    public function run(): void
    {
        $records = [
            [
                'name' => 'Software Engineer',
                'professional_fields' => ['Software Development'],
            ],
            [
                'name' => 'Frontend Developer',
                'professional_fields' => ['Software Development'],
            ],
            [
                'name' => 'Backend Developer',
                'professional_fields' => ['Software Development'],
            ],
            [
                'name' => 'QA Engineer',
                'professional_fields' => ['Software Development'],
            ],
            [
                'name' => 'Digital Marketing Specialist',
                'professional_fields' => ['Marketing'],
            ],
            [
                'name' => 'Content Creator',
                'professional_fields' => ['Marketing'],
            ],
            [
                'name' => 'Social Media Specialist',
                'professional_fields' => ['Marketing'],
            ],
            [
                'name' => 'Sales Representative',
                'professional_fields' => ['Sales'],
            ],
            [
                'name' => 'Business Development Representative',
                'professional_fields' => ['Sales'],
            ],
            [
                'name' => 'Account Executive',
                'professional_fields' => ['Sales'],
            ],
            [
                'name' => 'Customer Service Representative',
                'professional_fields' => [
                    'Customer Service',
                ],
            ],
            [
                'name' => 'Call Center Agent',
                'professional_fields' => [
                    'Customer Service',
                ],
            ],
            ['name' => 'UI/UX Designer', 'professional_fields' => ['Design']],
            ['name' => 'Graphic Designer', 'professional_fields' => ['Design']],
            ['name' => 'Product Designer', 'professional_fields' => ['Design']],
            ['name' => 'HR Specialist', 'professional_fields' => ['Human Resources']],
            ['name' => 'Talent Acquisition Specialist', 'professional_fields' => ['Human Resources']],
            ['name' => 'People Operations Specialist', 'professional_fields' => ['Human Resources']],
            ['name' => 'Accountant', 'professional_fields' => ['Finance & Accounting']],
            ['name' => 'Financial Analyst', 'professional_fields' => ['Finance & Accounting']],
            ['name' => 'Treasury Specialist', 'professional_fields' => ['Finance & Accounting']],
            ['name' => 'Operations Specialist', 'professional_fields' => ['Operations']],
            ['name' => 'Logistics Coordinator', 'professional_fields' => ['Operations']],
            ['name' => 'Supply Chain Specialist', 'professional_fields' => ['Operations']],
            ['name' => 'Data Analyst', 'professional_fields' => ['Data & Analytics']],
            ['name' => 'Business Intelligence Analyst', 'professional_fields' => ['Data & Analytics']],
            ['name' => 'Data Scientist', 'professional_fields' => ['Data & Analytics']],
            ['name' => 'Project Manager', 'professional_fields' => ['Project Management']],
            ['name' => 'Scrum Master', 'professional_fields' => ['Project Management']],
            ['name' => 'PMO Specialist', 'professional_fields' => ['Project Management']],
            ['name' => 'Executive Assistant', 'professional_fields' => ['Administrative Support']],
            ['name' => 'Office Administrator', 'professional_fields' => ['Administrative Support']],
            ['name' => 'Data Entry Specialist', 'professional_fields' => ['Administrative Support']],
            ['name' => 'Legal Counsel', 'professional_fields' => ['Legal & Compliance']],
            ['name' => 'Paralegal', 'professional_fields' => ['Legal & Compliance']],
            ['name' => 'Compliance Specialist', 'professional_fields' => ['Legal & Compliance']],
            ['name' => 'Full Stack Developer', 'professional_fields' => ['Software Development']],
            ['name' => 'Mobile App Developer', 'professional_fields' => ['Software Development']],
            ['name' => 'DevOps Engineer', 'professional_fields' => ['Software Development']],
            ['name' => 'Performance Marketing Specialist', 'professional_fields' => ['Marketing']],
            ['name' => 'SEO Specialist', 'professional_fields' => ['Marketing']],
            ['name' => 'Account Manager', 'professional_fields' => ['Sales']],
            ['name' => 'Customer Success Specialist', 'professional_fields' => ['Customer Service']],
        ];

        $professionalFieldIds = DB::table('professional_fields')
            ->join(
                'professional_field_translations',
                'professional_field_translations.professional_field_id',
                '=',
                'professional_fields.id',
            )
            ->where('professional_field_translations.locale', 'en')
            ->pluck(
                'professional_fields.id',
                'professional_field_translations.name',
            );

        foreach ($records as $record) {
            $jobTitle = JobTitle::query()->updateOrCreate(
                ['name' => $record['name']],
                ['is_active' => true],
            );
            $ids = collect($record['professional_fields'])
                ->map(
                    fn (string $name) => $professionalFieldIds->get($name),
                )
                ->filter()
                ->values()
                ->all();

            $jobTitle->professionalFields()->sync($ids);
        }
    }
}
