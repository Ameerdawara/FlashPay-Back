<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExtraBox extends Model
{
    // ملاحظة: العمودان amount و currency قديمان ولم يعودا مستخدمين.
    // الأرصدة الفعلية في جدول extra_box_balances (صف لكل عملة).
    protected $fillable = ['name', 'amount', 'office_id', 'currency'];

    /**
     * العملات المدعومة في الصناديق الإضافية (الرمز => الاسم).
     * لإضافة عملة جديدة أضفها هنا وفي EB_CURRENCIES داخل admin.js.
     */
    public const CURRENCIES = [
        'USD' => 'دولار أمريكي',
        'SYP' => 'ليرة سورية',
        'EUR' => 'يورو',
        'KWD' => 'دينار كويتي',
        'SAR' => 'ريال سعودي',
        'QAR' => 'ريال قطري',
    ];

    public static function currencyCodes(): array
    {
        return array_keys(self::CURRENCIES);
    }

    public static function currencyName(string $code): string
    {
        return self::CURRENCIES[$code] ?? $code;
    }

    public function balances()
    {
        return $this->hasMany(ExtraBoxBalance::class, 'extra_box_id');
    }
}
