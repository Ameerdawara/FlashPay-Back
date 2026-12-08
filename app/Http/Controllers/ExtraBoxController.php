<?php

namespace App\Http\Controllers;

use App\Models\ExtraBox;
use App\Models\OfficeSafe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExtraBoxController extends Controller
{
    public function index()
    {
        return response()->json(['status' => 'success', 'data' => ExtraBox::all()], 200);
    }

    /**
     * POST /extra-boxes
     * body: { name, currency, amount_debit, amount_credit, office_id }
     * كل صندوق له عملة واحدة تُحدَّد عند الإنشاء.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name'          => 'required|string|max:255',
            'currency'      => 'nullable|in:' . implode(',', ExtraBox::currencyCodes()),
            'amount_debit'  => 'nullable|numeric|min:0',
            'amount_credit' => 'nullable|numeric|min:0',
            'office_id'     => 'required|exists:offices,id',
        ]);

        $currency = strtoupper($request->currency ?? 'USD');
        $debit    = (float)($request->amount_debit  ?? 0);
        $credit   = (float)($request->amount_credit ?? 0);
        $net      = $debit - $credit;

        $box = ExtraBox::create([
            'name'      => $request->name,
            'amount'    => $net,
            'office_id' => $request->office_id,
            'currency'  => $currency,
        ]);

        $curName = ExtraBox::currencyName($currency);

        if ($debit > 0) {
            $this->writeLog(array_merge([
                'office_id'    => $box->office_id,
                'safe_type'    => 'extra_box',
                'action_type'  => 'deposit',
                'currency'     => $currency,
                'amount'       => $debit,
                'description'  => "إيداع أولي (منه) بعملة {$curName} عند إنشاء صندوق: {$box->name}",
                'performed_by' => $request->user()?->id,
            ], $this->balanceCols($currency, (float)$box->amount)));
        }

        if ($credit > 0) {
            $this->writeLog(array_merge([
                'office_id'    => $box->office_id,
                'safe_type'    => 'extra_box',
                'action_type'  => 'withdraw',
                'currency'     => $currency,
                'amount'       => $credit,
                'description'  => "مديونية أولية (عليه) بعملة {$curName} عند إنشاء صندوق: {$box->name}",
                'performed_by' => $request->user()?->id,
            ], $this->balanceCols($currency, (float)$box->amount)));
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'تم إنشاء الصندوق بنجاح',
            'data'    => $box,
        ], 201);
    }

    public function show($id)
    {
        $box = ExtraBox::findOrFail($id);
        return response()->json(['status' => 'success', 'data' => $box], 200);
    }

    public function update(Request $request, $id)
    {
        $request->validate(['name' => 'sometimes|required|string|max:255']);
        $box = ExtraBox::findOrFail($id);
        // العملة لا تُعدَّل بعد الإنشاء حتى لا تتغير قيمة الرصيد الحالي
        $box->update($request->only(['name']));
        return response()->json(['status' => 'success', 'message' => 'تم التعديل بنجاح', 'data' => $box], 200);
    }

    // ─── POST /extra-boxes/{id}/deposit ──────────────────────────────────
    public function deposit(Request $request, $id)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'notes'  => 'nullable|string|max:500',
        ]);

        try {
            return DB::transaction(function () use ($request, $id) {
                $box = ExtraBox::where('id', $id)->lockForUpdate()->firstOrFail();
                $box->increment('amount', (float)$request->amount);

                $newBalance = (float)$box->fresh()->amount;
                $currency   = $box->currency ?: 'USD';

                $this->writeLog(array_merge([
                    'office_id'    => $box->office_id,
                    'safe_type'    => 'extra_box',
                    'action_type'  => 'deposit',
                    'currency'     => $currency,
                    'amount'       => (float)$request->amount,
                    'description'  => "إيداع ({$currency}) في صندوق إضافي: {$box->name}"
                                   . ($request->notes ? " — {$request->notes}" : ''),
                    'performed_by' => $request->user()?->id,
                ], $this->balanceCols($currency, $newBalance)));

                return response()->json([
                    'status'      => 'success',
                    'message'     => 'تم الإيداع بنجاح',
                    'new_balance' => $newBalance,
                    'currency'    => $currency,
                ]);
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    // ─── POST /extra-boxes/{id}/withdraw ─────────────────────────────────
    public function withdraw(Request $request, $id)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'notes'  => 'nullable|string|max:500',
        ]);

        try {
            return DB::transaction(function () use ($request, $id) {
                $box = ExtraBox::where('id', $id)->lockForUpdate()->firstOrFail();

                // السحب والتحويل مسموح حتى لو النتيجة سالبة (مديونية)
                $box->decrement('amount', (float)$request->amount);

                $newBalance = (float)$box->fresh()->amount;
                $currency   = $box->currency ?: 'USD';

                $this->writeLog(array_merge([
                    'office_id'    => $box->office_id,
                    'safe_type'    => 'extra_box',
                    'action_type'  => 'withdraw',
                    'currency'     => $currency,
                    'amount'       => (float)$request->amount,
                    'description'  => "سحب ({$currency}) من صندوق إضافي: {$box->name}"
                                   . ($request->notes ? " — {$request->notes}" : ''),
                    'performed_by' => $request->user()?->id,
                ], $this->balanceCols($currency, $newBalance)));

                return response()->json([
                    'status'      => 'success',
                    'message'     => 'تم السحب بنجاح',
                    'new_balance' => $newBalance,
                    'currency'    => $currency,
                ]);
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    // ─── POST /extra-boxes/{id}/transfer-to-office ───────────────────────
    /**
     * body: { amount, notes, target_currency: USD|SYP, rate }
     *  - amount          : المبلغ المسحوب من الصندوق (بعملة الصندوق)
     *  - target_currency : عملة خزنة المكتب المستلمة (دولار أو ليرة)
     *  - rate            : سعر الصرف = كم وحدة من target_currency تساوي 1 من عملة الصندوق
     *                      (يُتجاهل ويصبح 1 إذا كانت عملة الصندوق = العملة المستهدفة)
     *  المبلغ المضاف للخزنة = amount × rate
     */
    public function transferToOfficeSafe(Request $request, $id)
    {
        $request->validate([
            'amount'          => 'required|numeric|min:0.01',
            'notes'           => 'required|string|max:500',
            'target_currency' => 'nullable|in:USD,SYP',
            'rate'            => 'nullable|numeric|gt:0',
        ]);

        try {
            return DB::transaction(function () use ($request, $id) {
                $box = ExtraBox::where('id', $id)->lockForUpdate()->firstOrFail();
                $boxCurrency = $box->currency ?: 'USD';

                // العملة المستهدفة: إن لم تُرسَل ونوع الصندوق USD/SYP نستخدم نفس عملته
                $target = strtoupper($request->target_currency
                    ?? (in_array($boxCurrency, ['USD', 'SYP']) ? $boxCurrency : ''));

                if (!in_array($target, ['USD', 'SYP'])) {
                    throw new \Exception('اختر عملة الخزنة المستلمة (دولار أو ليرة سورية)');
                }

                if ($target === $boxCurrency) {
                    $rate = 1.0;
                } else {
                    $rate = (float)($request->rate ?? 0);
                    if ($rate <= 0) {
                        throw new \Exception('أدخل سعر الصرف لإتمام التحويل');
                    }
                }

                $amount   = (float)$request->amount;
                $received = round($amount * $rate, 2);

                // التحويل مسموح حتى لو النتيجة سالبة (مديونية)
                $officeSafe = OfficeSafe::where('office_id', $box->office_id)
                    ->lockForUpdate()->firstOrFail();

                $box->decrement('amount', $amount);

                if ($target === 'USD') {
                    $officeSafe->balance = (float)$officeSafe->balance + $received;
                } else {
                    $officeSafe->balance_sy = (float)($officeSafe->balance_sy ?? 0) + $received;
                }
                $officeSafe->save();

                $boxBalance          = (float)$box->fresh()->amount;
                $officeSafeBalance   = (float)$officeSafe->balance;
                $officeSafeBalanceSy = (float)($officeSafe->balance_sy ?? 0);

                $rateText = $target === $boxCurrency
                    ? ''
                    : " (سعر الصرف: 1 {$boxCurrency} = " . rtrim(rtrim(number_format($rate, 6, '.', ''), '0'), '.') . " {$target})";

                // ─ log الصندوق الإضافي (المُرسِل) — بعملة الصندوق ─
                $this->writeLog(array_merge([
                    'office_id'    => $box->office_id,
                    'safe_type'    => 'extra_box',
                    'action_type'  => 'transfer',
                    'currency'     => $boxCurrency,
                    'amount'       => $amount,
                    'description'  => "تحويل من صندوق [{$box->name}] إلى خزنة المكتب{$rateText} — {$request->notes}",
                    'performed_by' => $request->user()?->id,
                ], $this->balanceCols($boxCurrency, $boxBalance)));

                // ─ log خزنة المكتب (المُستقبِل) — بالعملة المستهدفة والمبلغ بعد الصرف ─
                $this->writeLog([
                    'office_id'        => $box->office_id,
                    'safe_type'        => 'office_safe',
                    'action_type'      => 'deposit',
                    'currency'         => $target,
                    'amount'           => $received,
                    'description'      => "استلام من صندوق [{$box->name}] ({$amount} {$boxCurrency}){$rateText} — {$request->notes}",
                    'performed_by'     => $request->user()?->id,
                    'balance_after'    => $officeSafeBalance,
                    'balance_sy_after' => $officeSafeBalanceSy,
                ]);

                return response()->json([
                    'status'              => 'success',
                    'message'             => 'تم التحويل إلى خزنة المكتب بنجاح',
                    'box_balance'         => $boxBalance,
                    'office_safe_balance' => $officeSafeBalance,
                    'office_safe_balance_sy' => $officeSafeBalanceSy,
                    'received_amount'     => $received,
                    'target_currency'     => $target,
                ]);
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    public function destroy($id)
    {
        $box = ExtraBox::findOrFail($id);
        $box->delete();
        return response()->json(['status' => 'success', 'message' => 'تم حذف الصندوق بنجاح'], 200);
    }

    // ─── مساعد: أعمدة الرصيد بعد العملية حسب عملة الصندوق ─────────────────
    // الليرة تُسجَّل في balance_sy_after، وباقي العملات في balance_after
    private function balanceCols(string $currency, float $balance): array
    {
        return $currency === 'SYP'
            ? ['balance_after' => 0,        'balance_sy_after' => $balance]
            : ['balance_after' => $balance, 'balance_sy_after' => 0];
    }

    // ─── مساعد: كتابة سجل الصناديق ───────────────────────────────────────
    private function writeLog(array $data): void
    {
        try {
            DB::table('safe_action_logs')->insert(array_merge([
                'created_at' => now(),
                'updated_at' => now(),
            ], $data));
        } catch (\Exception $e) {
            // الجدول غير موجود بعد — نتجاهل الخطأ
        }
    }
}
