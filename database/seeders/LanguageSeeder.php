<?php

namespace Database\Seeders;

use App\Modules\V1\Languages\Domain\Models\Language;
use Illuminate\Database\Seeder;

class LanguageSeeder extends Seeder
{
    public function run(): void
    {
        $languages = [
            ['code' => 'ar', 'en' => 'Arabic', 'ar' => 'العربية'],
            ['code' => 'en', 'en' => 'English', 'ar' => 'الإنجليزية'],
            ['code' => 'fr', 'en' => 'French', 'ar' => 'الفرنسية'],
            ['code' => 'de', 'en' => 'German', 'ar' => 'الألمانية'],
            ['code' => 'es', 'en' => 'Spanish', 'ar' => 'الإسبانية'],
            ['code' => 'it', 'en' => 'Italian', 'ar' => 'الإيطالية'],
            ['code' => 'pt', 'en' => 'Portuguese', 'ar' => 'البرتغالية'],
            ['code' => 'tr', 'en' => 'Turkish', 'ar' => 'التركية'],
            ['code' => 'hi', 'en' => 'Hindi', 'ar' => 'الهندية'],
            ['code' => 'ur', 'en' => 'Urdu', 'ar' => 'الأردية'],
        ];

        foreach ($languages as $data) {
            $language = Language::query()->firstOrNew(['code' => $data['code']]);
            $language->fill([
                'is_active' => true,
                'en' => ['name' => $data['en']],
                'ar' => ['name' => $data['ar']],
            ]);
            $language->save();
        }
    }
}
