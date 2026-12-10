<?php

namespace Database\Seeders;

use App\Modules\V1\Tools\Domain\Models\Tool;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ToolSeeder extends Seeder
{
    public function run(): void
    {
        $records = [
            ['name' => 'GitHub', 'professional_fields' => ['Software Development']],
            ['name' => 'GitLab', 'professional_fields' => ['Software Development']],
            ['name' => 'Jira', 'professional_fields' => ['Software Development']],
            ['name' => 'Postman', 'professional_fields' => ['Software Development']],
            ['name' => 'Google Analytics', 'professional_fields' => ['Marketing']],
            ['name' => 'Meta Ads Manager', 'professional_fields' => ['Marketing']],
            ['name' => 'Mailchimp', 'professional_fields' => ['Marketing']],
            ['name' => 'Canva', 'professional_fields' => ['Marketing']],
            [
                'name' => 'Salesforce',
                'professional_fields' => [
                    'Sales',
                    'Customer Service',
                ],
            ],
            [
                'name' => 'HubSpot CRM',
                'professional_fields' => ['Marketing', 'Sales'],
            ],
            ['name' => 'Zoho CRM', 'professional_fields' => ['Sales']],
            [
                'name' => 'Zendesk',
                'professional_fields' => [
                    'Customer Service',
                ],
            ],
            [
                'name' => 'Freshdesk',
                'professional_fields' => [
                    'Customer Service',
                ],
            ],
            [
                'name' => 'Intercom',
                'professional_fields' => [
                    'Customer Service',
                ],
            ],
            ['name' => 'Figma', 'professional_fields' => ['Design']],
            ['name' => 'Adobe Photoshop', 'professional_fields' => ['Design']],
            ['name' => 'Adobe Illustrator', 'professional_fields' => ['Design']],
            ['name' => 'BambooHR', 'professional_fields' => ['Human Resources']],
            ['name' => 'Workday', 'professional_fields' => ['Human Resources']],
            ['name' => 'LinkedIn Recruiter', 'professional_fields' => ['Human Resources']],
            ['name' => 'Microsoft Excel', 'professional_fields' => ['Finance & Accounting', 'Operations']],
            ['name' => 'QuickBooks', 'professional_fields' => ['Finance & Accounting']],
            ['name' => 'SAP', 'professional_fields' => ['Finance & Accounting', 'Operations']],
            ['name' => 'Odoo', 'professional_fields' => ['Operations']],
            ['name' => 'Microsoft Project', 'professional_fields' => ['Operations']],
            ['name' => 'Power BI', 'professional_fields' => ['Data & Analytics', 'Finance & Accounting']],
            ['name' => 'Tableau', 'professional_fields' => ['Data & Analytics']],
            ['name' => 'Google Looker Studio', 'professional_fields' => ['Data & Analytics', 'Marketing']],
            ['name' => 'Jupyter Notebook', 'professional_fields' => ['Data & Analytics']],
            ['name' => 'Asana', 'professional_fields' => ['Project Management', 'Operations']],
            ['name' => 'Trello', 'professional_fields' => ['Project Management', 'Operations']],
            ['name' => 'Monday.com', 'professional_fields' => ['Project Management', 'Operations']],
            ['name' => 'Microsoft Office', 'professional_fields' => ['Administrative Support']],
            ['name' => 'Google Workspace', 'professional_fields' => ['Administrative Support']],
            ['name' => 'DocuSign', 'professional_fields' => ['Legal & Compliance', 'Administrative Support']],
            ['name' => 'LexisNexis', 'professional_fields' => ['Legal & Compliance']],
            ['name' => 'Visual Studio Code', 'professional_fields' => ['Software Development']],
            ['name' => 'Docker', 'professional_fields' => ['Software Development']],
            ['name' => 'Figma FigJam', 'professional_fields' => ['Design', 'Project Management']],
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
            $tool = Tool::query()->updateOrCreate(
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

            $tool->professionalFields()->sync($ids);
        }
    }
}
