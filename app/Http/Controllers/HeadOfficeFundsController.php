<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\OfficeSafe;
use App\Models\SuperSafe;
use App\Models\SuperSafeLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * الأموال المستلمة من الإدارة العامة (السوبر أدمن) لمكتب الأدمن + إعادتها.
 *
 * المبلغ المستحق للإدارة = مجموع transfer_to_office − مجموع transfer_from_office
 * لنفس المكتب في super_safe_logs. الإعادة تُسجَّل كـ transfer_from_office
 * فتظهر أيضاً في سجل السوبر أدمن وتبقى الأرقام متطابقة.
 */
class HeadOfficeFundsController extends Controller
{
    private function totals(int $officeId): array
    {
        $received = (float) SuperSafeLog::where('office_id', $officeId)
            ->where('type', 'transfer_to_office')->sum('amount');
        $returned = (float) SuperSafeLog::where('office_id', $officeId)
            ->where('type', 'transfer_from_office')->sum('amount');

        return [$received, $returned, max(0, round($received - $returned, 2))];
    }

    /**
     * GET /head-office-funds   (admin)
     */
    public function index(Request $request)
    {
        $officeId = $request->user()->office_id;
        if (!$officeId) {
            return response()->json(['status' => 'error', 'message' => 'لا يوجد مكتب مرتبط بحسابك'], 422);
        }

        [$received, $returned, $outstanding] = $this->totals($officeId);

        $recent = SuperSafeLog::where('office_id', $officeId)
            ->whereIn('type', ['transfer_to_office', 'transfer_from_office'])
            ->orderBy('created_at', 'desc')
            ->take(10)
            ->get(['type', 'amount', 'note', 'created_at']);

        $officeSafe = OfficeSafe::where('office_id', $officeId)->first();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'received'            => $received,
                'returned'            => $returned,
                'outstanding'         => $outstanding,
                'office_safe_balance' => (float) ($officeSafe->balance ?? 0),
                'recent'              => $recent,
            ],
        ]);
    }

    /**
     * POST /head-office-funds/return   (admin)
     * body: { amount, note? }  — يُخصم من خزنة المكتب (USD) ويُضاف لصندوق السوبر
     */
    public function returnFunds(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'note'   => 'nullable|string|max:255',
        ]);

        $officeId = $request->user()->office_id;
        if (!$officeId) {
            return response()->json(['status' => 'error', 'message' => 'لا يوجد مكتب مرتبط بحسابك'], 422);
        }

        try {
            return DB::transaction(function () use ($request, $officeId) {
                // نفس ترتيب القفل المستخدم في SuperSafeController (السوبر ثم المكتب)
                $superSafe  = SuperSafe::instance()->lockForUpdate()->first() ?? SuperSafe::instance();
                $officeSafe = OfficeSafe::where('office_id', $officeId)->lockForUpdate()->firstOrFail();
                $office     = Office::findOrFail($officeId);

                $amount = round(abs((float) $request->amount), 2);
                [, , $outstanding] = $this->totals($officeId);

                if ($amount > $outstanding) {
                    throw new \Exception('المبلغ أكبر من المستحق للإدارة العامة (' . $outstanding . ')');
                }
                if ((float) $officeSafe->balance < $amount) {
                    throw new \Exception('رصيد الدولار في خزنة المكتب غير كافٍ');
                }

                $balanceBefore = $superSafe->balance;

                $officeSafe->decrement('balance', $amount);
                $superSafe->increment('balance', $amount);

                SuperSafeLog::create([
                    'type'           => 'transfer_from_office',
                    'amount'         => $amount,
                    'office_id'      => $office->id,
                    'office_name'    => $office->name,
                    'note'           => $request->note ?: 'إعادة مبلغ من أدمن المكتب',
                    'balance_before' => $balanceBefore,
                    'balance_after'  => $superSafe->fresh()->balance,
                ]);

                try {
                    DB::table('safe_action_logs')->insert([
                        'office_id'        => $office->id,
                        'safe_type'        => 'office_safe',
                        'action_type'      => 'withdraw',
                        'currency'         => 'USD',
                        'amount'           => $amount,
                        'description'      => 'إعادة مبلغ إلى الإدارة العامة'
                                           . ($request->note ? " — {$request->note}" : ''),
                        'performed_by'     => $request->user()?->id,
                        'balance_after'    => $officeSafe->fresh()->balance,
                        'balance_sy_after' => $officeSafe->fresh()->balance_sy ?? 0,
                        'created_at'       => now(),
                        'updated_at'       => now(),
                    ]);
                } catch (\Exception $e) { /* جدول السجل غير موجود بعد */ }

                [, , $newOutstanding] = $this->totals($officeId);

                return response()->json([
                    'status'              => 'success',
                    'message'             => "تمت إعادة {$amount} إلى الإدارة العامة",
                    'outstanding'         => $newOutstanding,
                    'office_safe_balance' => (float) $officeSafe->fresh()->balance,
                ]);
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }
}
