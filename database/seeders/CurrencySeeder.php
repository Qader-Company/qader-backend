<?php

namespace Database\Seeders;

use App\Modules\V1\Currencies\Domain\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        $currencies = [
            ['code' => 'EGP', 'en' => 'Egyptian Pound', 'ar' => 'الجنيه المصري', 'symbol' => 'E£'],
            ['code' => 'SAR', 'en' => 'Saudi Riyal', 'ar' => 'الريال السعودي', 'symbol' => '﷼'],
            ['code' => 'AED', 'en' => 'UAE Dirham', 'ar' => 'الدرهم الإماراتي', 'symbol' => 'د.إ'],
            ['code' => 'USD', 'en' => 'US Dollar', 'ar' => 'الدولار الأمريكي', 'symbol' => '$'],
            ['code' => 'EUR', 'en' => 'Euro', 'ar' => 'اليورو', 'symbol' => '€'],
            ['code' => 'GBP', 'en' => 'British Pound', 'ar' => 'الجنيه الإسترليني', 'symbol' => '£'],
            ['code' => 'QAR', 'en' => 'Qatari Riyal', 'ar' => 'الريال القطري', 'symbol' => 'ر.ق'],
            ['code' => 'KWD', 'en' => 'Kuwaiti Dinar', 'ar' => 'الدينار الكويتي', 'symbol' => 'د.ك'],
            ['code' => 'BHD', 'en' => 'Bahraini Dinar', 'ar' => 'الدينار البحريني', 'symbol' => 'د.ب'],
            ['code' => 'OMR', 'en' => 'Omani Rial', 'ar' => 'الريال العُماني', 'symbol' => 'ر.ع'],
            ['code' => 'JOD', 'en' => 'Jordanian Dinar', 'ar' => 'الدينار الأردني', 'symbol' => 'د.أ'],
        ];

        foreach ($currencies as $data) {
            $currency = Currency::query()->firstOrNew(['code' => $data['code']]);
            $currency->fill([
                'symbol' => $data['symbol'],
                'is_active' => true,
                'en' => ['name' => $data['en']],
                'ar' => ['name' => $data['ar']],
            ]);
            $currency->save();
        }
    }
}
