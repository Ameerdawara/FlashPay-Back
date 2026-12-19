<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Models\ElectronicSafe;
use App\Models\ElectronicSafeLog;
use App\Models\OfficeSafe;

class ElectronicSafeController extends Controller
{


public function getAllBalances(Request $request)
{
    if (Auth::user()->role !== 'super_admin') {
        return response()->json(['message' => 'غير مصرح'], 403);
    }
    $safes = ElectronicSafe::all()->keyBy('office_id');
    return response()->json(['status' => 'success', 'data' => $safes]);
}
    /* ═══════════════════════════════════════════════════
       GET /electronic-safe/balances
       جلب أرصدة الخزنة الإلكترونية للمكتب الحالي
    ═══════════════════════════════════════════════════ */
    public function getBalances(Request $request)
    {
        $user  = Auth::user();
        $eSafe = ElectronicSafe::where('office_id', $user->office_id)->first();

        if (!$eSafe) {
            return response()->json([
                'status' => 'success',
                'data'   => [
                    'syp_sham_cash' => 0,
                    'usd_sham_cash' => 0,
                    'usdt'          => 0,
                ],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'syp_sham_cash' => (float) $eSafe->syp_sham_cash,
                'usd_sham_cash' => (float) $eSafe->usd_sham_cash,
                'usdt'          => (float) $eSafe->usdt,
            ],
        ]);
    }

    /* ═══════════════════════════════════════════════════
       POST /electronic-safe/buy
       شراء: خصم من خزنة المكتب → زيادة في الخزنة الإلكترونية
    ═══════════════════════════════════════════════════ */
    public function buy(Request $request)
    {
        $request->validate([
            'currency_type'   => 'required|in:syp_sham_cash,usd_sham_cash,usdt',
            'amount'          => 'required|numeric|min:0.01',
            'commission_rate' => 'required|numeric|min:0|max:100',
            'note'            => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($request) {
            $user         = Auth::user();
            $amount       = (float) $request->amount;
            $commRate     = (float) $request->commission_rate;
            $currencyType = $request->currency_type;

            $profit      = ($amount * $commRate) / 100;
            $netToDeduct = $amount - $profit;

            $isSyrian        = ($currencyType === 'syp_sham_cash');
            $officeSafeField = $isSyrian ? 'balance_sy' : 'balance';

            $officeSafe = OfficeSafe::where('office_id', $user->office_id)->lockForUpdate()->first();

            if (!$officeSafe || $officeSafe->$officeSafeField < $netToDeduct) {
                $currencyLabel = $isSyrian ? 'ليرة سورية' : 'دولار';
                return response()->json([
                    'status'  => 'error',
                    'message' => "رصيد الخزنة الورقية ($currencyLabel) غير كافٍ. المطلوب خصم: $netToDeduct"
                ], 400);
            }

            $officeSafe->decrement($officeSafeField, $netToDeduct);

            $eSafe = ElectronicSafe::firstOrCreate(['office_id' => $user->office_id]);
            $eSafe->increment($currencyType, $amount);

            ElectronicSafeLog::create([
                'office_id'       => $user->office_id,
                'currency_type'   => $currencyType,
                'action_type'     => 'buy',
                'amount'          => $amount,
                'commission_rate' => $commRate,
                'net_amount'      => $netToDeduct,
                'profit'          => $profit,
                'note'            => $request->note ?? "شراء {$currencyType} بخصم عمولة {$commRate}%",
                'performed_by'    => $user->id,   // ← المنفذ
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'تمت عملية الشراء بنجاح',
                'details' => [
                    'amount_added_to_esafe'       => $amount,
                    'amount_deducted_from_office' => $netToDeduct,
                    'profit_documented'           => $profit,
                    'office_balance_remaining'    => $officeSafe->fresh()->$officeSafeField,
                ],
            ], 200);
        });
    }

    /* ═══════════════════════════════════════════════════
       POST /electronic-safe/sell
       بيع: خصم من الخزنة الإلكترونية → زيادة في خزنة المكتب
    ═══════════════════════════════════════════════════ */
    public function sell(Request $request)
    {
        $request->validate([
            'currency_type'   => 'required|in:syp_sham_cash,usd_sham_cash,usdt',
            'amount'          => 'required|numeric|min:0.01',
            'commission_rate' => 'required|numeric|min:0|max:100',
            'exchange_rate'   => 'required|numeric|min:0.000001',
            'note'            => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($request) {
            $user         = Auth::user();
            $amount       = (float) $request->amount;
            $commRate     = (float) $request->commission_rate;
            $exchangeRate = (float) $request->exchange_rate;
            $currencyType = $request->currency_type;
            $note         = $request->note ?? null;

            $profit         = ($amount * $commRate) / 100;
            $totalToDeposit = $amount + $profit;

            $eSafe = ElectronicSafe::where('office_id', $user->office_id)->lockForUpdate()->first();

            if (!$eSafe || $eSafe->$currencyType < $amount) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'رصيد الخزنة الإلكترونية غير كافٍ — المتاح: ' . number_format($eSafe?->$currencyType ?? 0, 2),
                ], 400);
            }

            $eSafe->decrement($currencyType, $amount);

            $isSyrian        = ($currencyType === 'syp_sham_cash');
            $officeSafeField = $isSyrian ? 'balance_sy' : 'balance';

            $officeSafe = OfficeSafe::where('office_id', $user->office_id)->lockForUpdate()->first();
            if (!$officeSafe) {
                return response()->json(['message' => 'خزنة المكتب غير موجودة'], 404);
            }

            $officeSafe->increment($officeSafeField, $totalToDeposit);

            ElectronicSafeLog::create([
                'office_id'       => $user->office_id,
                'currency_type'   => $currencyType,
                'action_type'     => 'sell',
                'amount'          => $amount,
                'commission_rate' => $commRate,
                'net_amount'      => $totalToDeposit,
                'profit'          => $profit,
                'note'            => $note ?? "بيع {$currencyType} | سعر: {$exchangeRate} | عمولة: {$commRate}%",
                'performed_by'    => $user->id,   // ← المنفذ
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'تمت عملية البيع بنجاح',
                'details' => [
                    'currency_type'        => $currencyType,
                    'amount_sold'          => $amount,
                    'commission'           => round($profit, 4),
                    'esafe_balance_after'  => (float) $eSafe->fresh()->$currencyType,
                    'office_balance_after' => (float) $officeSafe->fresh()->$officeSafeField,
                ],
            ], 200);
        });
    }

    /* ═══════════════════════════════════════════════════
       POST /electronic-safe/deposit   — إضافة رصيد يدوية
       POST /electronic-safe/withdraw  — سحب رصيد يدوي
       يغيّر رصيد الخزنة الإلكترونية فقط (الحقل المختار)
       ولا يمس خزنة المكتب ولا التداول ولا الأرباح ولا الصناديق الإضافية
       للمدير (admin) فقط. الملاحظة إلزامية (سبب العملية)
    ═══════════════════════════════════════════════════ */
    public function deposit(Request $request)
    {
        return $this->manualAdjust($request, 'deposit');
    }

    public function withdraw(Request $request)
    {
        return $this->manualAdjust($request, 'withdraw');
    }

    private function manualAdjust(Request $request, string $type)
    {
        $user = Auth::user();

        if ($user->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'غير مصرح — هذه العملية للمدير فقط'], 403);
        }
        if (!$user->office_id) {
            return response()->json(['status' => 'error', 'message' => 'حسابك غير مرتبط بمكتب'], 400);
        }

        $request->validate([
            'currency_type' => 'required|in:syp_sham_cash,usd_sham_cash,usdt',
            'amount'        => 'required|numeric|min:0.01',
            'note'          => 'required|string|max:500',
        ]);

        return DB::transaction(function () use ($request, $user, $type) {
            $field  = $request->currency_type;
            $amount = (float) $request->amount;

            ElectronicSafe::firstOrCreate(['office_id' => $user->office_id]);
            $eSafe = ElectronicSafe::where('office_id', $user->office_id)->lockForUpdate()->firstOrFail();

            $current = (float) $eSafe->$field;

            if ($type === 'withdraw' && $current < $amount) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'رصيد الخزنة الإلكترونية غير كافٍ — المتاح: ' . number_format($current, 2),
                ], 400);
            }

            $eSafe->$field = $type === 'deposit' ? $current + $amount : $current - $amount;
            $eSafe->save();
            $newBalance = (float) $eSafe->$field;

            ElectronicSafeLog::create([
                'office_id'       => $user->office_id,
                'currency_type'   => $field,
                'action_type'     => $type,
                'amount'          => $amount,
                'commission_rate' => 0,
                'net_amount'      => $amount,
                'profit'          => 0,
                'note'            => $request->note,
                'performed_by'    => $user->id,
            ]);

            // سجل الخزائن العام (اختياري — لا يُفشل العملية إن لم يقبله الجدول)
            try {
                $codes = ['syp_sham_cash' => 'SHAM_SYP', 'usd_sham_cash' => 'SHAM_USD', 'usdt' => 'USDT'];
                DB::table('safe_action_logs')->insert([
                    'office_id'        => $user->office_id,
                    'safe_type'        => 'electronic_safe',
                    'action_type'      => $type,
                    'currency'         => $codes[$field],
                    'amount'           => $amount,
                    'description'      => ($type === 'deposit' ? 'إضافة رصيد يدوية' : 'سحب رصيد يدوي')
                                        . " ({$codes[$field]}) — {$request->note}",
                    'performed_by'     => $user->id,
                    'balance_after'    => $newBalance,
                    'balance_sy_after' => 0,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            } catch (\Exception $e) { /* تجاهل */ }

            return response()->json([
                'status'      => 'success',
                'message'     => $type === 'deposit' ? 'تمت إضافة الرصيد بنجاح' : 'تم سحب الرصيد بنجاح',
                'currency'    => $field,
                'new_balance' => $newBalance,
            ]);
        });
    }

    /* ═══════════════════════════════════════════════════
       GET /electronic-safe/logs
       سجل العمليات — فلاتر:
         currency_type, action_type, date_from, date_to, per_page
    ═══════════════════════════════════════════════════ */
    public function logs(Request $request)
    {
        $user    = Auth::user();
        $perPage = min((int) $request->query('per_page', 50), 500);

        $logs = ElectronicSafeLog::with('performer:id,name')   // ← جلب اسم المنفذ
            ->where('office_id', $user->office_id)
            ->when($request->currency_type, fn($q) => $q->where('currency_type', $request->currency_type))
            ->when($request->action_type,   fn($q) => $q->where('action_type',   $request->action_type))
            ->when($request->date_from,     fn($q) => $q->whereDate('created_at', '>=', $request->date_from))
            ->when($request->date_to,       fn($q) => $q->whereDate('created_at', '<=', $request->date_to))
            ->orderBy('created_at', 'desc')
            ->limit($perPage)
            ->get();

        return response()->json([
            'status' => 'success',
            'count'  => $logs->count(),
            'totals' => [
                'total_buy_profit'  => round($logs->where('action_type', 'buy')->sum('profit'), 4),
                'total_sell_profit' => round($logs->where('action_type', 'sell')->sum('profit'), 4),
                'total_profit'      => round($logs->sum('profit'), 4),
            ],
            'data' => $logs,   // يحتوي على performer.name تلقائياً
        ]);
    }
}
