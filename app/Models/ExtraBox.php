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
        // عملات مرتبطة بالخزنة الإلكترونية
        'SHAM_USD' => 'شام كاش دولار',
        'SHAM_SYP' => 'شام كاش ليرة',
        'USDT'     => 'USDT',
    ];

    /**
     * ربط العملة بخزنة: الإيداع في الصندوق يخصم من الخزنة، والسحب يُعيد إليها.
     * العملات غير المذكورة هنا (EUR, KWD, SAR, QAR) مستقلة ولا ترتبط بأي خزنة.
     *   office => OfficeSafe  (balance = دولار، balance_sy = ليرة)
     *   esafe  => ElectronicSafe (usd_sham_cash, syp_sham_cash, usdt)
     */
    public const SAFE_LINKS = [
        'USD'      => ['office', 'balance'],
        'SYP'      => ['office', 'balance_sy'],
        'SHAM_USD' => ['esafe',  'usd_sham_cash'],
        'SHAM_SYP' => ['esafe',  'syp_sham_cash'],
        'USDT'     => ['esafe',  'usdt'],
    ];

    public static function safeLink(string $code): ?array
    {
        return self::SAFE_LINKS[$code] ?? null;
    }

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
