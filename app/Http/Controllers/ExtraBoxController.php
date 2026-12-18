<?php

namespace App\Http\Controllers;

use App\Models\ElectronicSafe;
use App\Models\ExtraBox;
use App\Models\ExtraBoxBalance;
use App\Models\ExtraBoxLog;
use App\Models\OfficeSafe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExtraBoxController extends Controller
{
    // ─── GET /extra-boxes ────────────────────────────────────────────────
    public function index(Request $request)
    {
        $boxes = $this->scoped(ExtraBox::query(), $request)->with('balances')->get();
        return response()->json(['status' => 'success', 'data' => $boxes], 200);
    }

    /**
     * POST /extra-boxes
     * body: {
     *   name, office_id,
     *   balances: [ { currency, amount_debit, amount_credit }, ... ]   // أكثر من عملة
     * }
     * (الصيغة القديمة: currency + amount_debit + amount_credit ما زالت مقبولة)
     */
    public function store(Request $request)
    {
        $codes = implode(',', ExtraBox::currencyCodes());

        $request->validate([
            'name'                      => 'required|string|max:255',
            'office_id'                 => 'required|exists:offices,id',
            'balances'                  => 'nullable|array',
            'balances.*.currency'       => 'required|in:' . $codes,
            'balances.*.amount_debit'   => 'nullable|numeric|min:0',
            'balances.*.amount_credit'  => 'nullable|numeric|min:0',
            // توافق مع الصيغة القديمة
            'currency'                  => 'nullable|in:' . $codes,
            'amount_debit'              => 'nullable|numeric|min:0',
            'amount_credit'             => 'nullable|numeric|min:0',
        ]);

        $user = $request->user();
        if ($user && $user->role !== 'super_admin' && (int)$request->office_id !== (int)$user->office_id) {
            return response()->json(['status' => 'error', 'message' => 'غير مصرح لك بإضافة صندوق لمكتب آخر'], 403);
        }

        $rows = $request->input('balances');
        if (!is_array($rows) || count($rows) === 0) {
            $rows = ($request->filled('amount_debit') || $request->filled('amount_credit'))
                ? [[
                    'currency'      => $request->currency ?? 'USD',
                    'amount_debit'  => $request->amount_debit,
                    'amount_credit' => $request->amount_credit,
                ]]
                : [];
        }

        // دمج الصفوف المكررة لنفس العملة
        $byCurrency = [];
        foreach ($rows as $row) {
            $cur = strtoupper($row['currency']);
            $byCurrency[$cur] = $byCurrency[$cur] ?? ['debit' => 0.0, 'credit' => 0.0];
            $byCurrency[$cur]['debit']  += (float)($row['amount_debit']  ?? 0);
            $byCurrency[$cur]['credit'] += (float)($row['amount_credit'] ?? 0);
        }

        try {
            $box = DB::transaction(function () use ($request, $byCurrency) {
                $box = ExtraBox::create([
                    'name'      => $request->name,
                    'amount'    => 0, // عمود قديم
                    'office_id' => $request->office_id,
                    'currency'  => 'USD', // عمود قديم قصير (لا يتسع لـ SHAM_USD) ولم يعد مستخدماً
                ]);

                foreach ($byCurrency as $currency => $v) {
                    $debit  = $v['debit'];
                    $credit = $v['credit'];
                    $net    = $debit - $credit;

                    if ($debit == 0 && $credit == 0) {
                        continue;
                    }

                    ExtraBoxBalance::create([
                        'extra_box_id' => $box->id,
                        'currency'     => $currency,
                        'amount'       => $net,
                    ]);

                    $curName = ExtraBox::currencyName($currency);

                    if ($debit > 0) {
                        $this->writeLog(array_merge([
                            'office_id'    => $box->office_id,
                            'safe_type'    => 'extra_box',
                            'action_type'  => 'deposit',
                            'currency'     => $currency,
                            'amount'       => $debit,
                            'description'  => "رصيد افتتاحي (عليه) بعملة {$curName} عند إنشاء صندوق: {$box->name}",
                            'performed_by' => $request->user()?->id,
                        ], $this->balanceCols($currency, $net)));
                    }

                    if ($credit > 0) {
                        $this->writeLog(array_merge([
                            'office_id'    => $box->office_id,
                            'safe_type'    => 'extra_box',
                            'action_type'  => 'withdraw',
                            'currency'     => $currency,
                            'amount'       => $credit,
                            'description'  => "رصيد افتتاحي (له) بعملة {$curName} عند إنشاء صندوق: {$box->name}",
                            'performed_by' => $request->user()?->id,
                        ], $this->balanceCols($currency, $net)));
                    }

                    // سجل الصندوق: الرصيد الافتتاحي
                    $linkInfo = ExtraBox::safeLink($currency);
                    $running  = 0.0;
                    if ($debit > 0) {
                        $running += $debit;
                        $this->boxLog($box, 'on', $currency, $debit, $running, 'رصيد افتتاحي',
                            $this->safeEffect($linkInfo, $currency, 'on'), $request->user()?->id);
                    }
                    if ($credit > 0) {
                        $running -= $credit;
                        $this->boxLog($box, 'for', $currency, $credit, $running, 'رصيد افتتاحي',
                            $this->safeEffect($linkInfo, $currency, 'for'), $request->user()?->id);
                    }

                    // العملات المرتبطة بخزنة: «منه» يُخصم من الخزنة، و«عليه» يُضاف إليها
                    if ($link = ExtraBox::safeLink($currency)) {
                        if ($debit > 0) {
                            $this->applySafeLink($request, $box, $currency, $debit, 'deposit', $link, 'رصيد افتتاحي (عليه)');
                        }
                        if ($credit > 0) {
                            $this->applySafeLink($request, $box, $currency, $credit, 'withdraw', $link, 'رصيد افتتاحي (له)');
                        }
                    }
                }

                return $box;
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'تم إنشاء الصندوق بنجاح',
            'data'    => $box->load('balances'),
        ], 201);
    }

    public function show(Request $request, $id)
    {
        $box = $this->scoped(ExtraBox::query(), $request)->with('balances')->findOrFail($id);
        return response()->json(['status' => 'success', 'data' => $box], 200);
    }

    public function update(Request $request, $id)
    {
        $request->validate(['name' => 'sometimes|required|string|max:255']);
        $box = $this->scoped(ExtraBox::query(), $request)->findOrFail($id);
        $box->update($request->only(['name']));
        return response()->json(['status' => 'success', 'message' => 'تم التعديل بنجاح', 'data' => $box->load('balances')], 200);
    }

    // ─── حسابات الديون: الرصيد الموجب = «عليه» (دين على الشخص)، السالب = «له» ───

    // ─── POST /extra-boxes/{id}/deposit  (= «عليه») ──────────────────────
    // body: { currency, amount, notes }
    // تسليم مبلغ للشخص: يزيد دينه. USD/SYP يُخصم من خزنة المكتب، SHAM_USD/SHAM_SYP/USDT من الخزنة الإلكترونية.
    // باقي العملات: مستقلة
    public function deposit(Request $request, $id)
    {
        return $this->moveMoney($request, $id, 'deposit');
    }

    // ─── POST /extra-boxes/{id}/withdraw  (= «له») ───────────────────────
    // body: { currency, amount, notes }
    // استلام مبلغ من الشخص: يُنقص دينه (وقد يصير الرصيد «له»). العملات المرتبطة تُضاف المبالغ إلى الخزنة.
    public function withdraw(Request $request, $id)
    {
        return $this->moveMoney($request, $id, 'withdraw');
    }

    private function moveMoney(Request $request, $id, string $type)
    {
        $request->validate([
            'currency' => 'required|in:' . implode(',', ExtraBox::currencyCodes()),
            'amount'   => 'required|numeric|min:0.01',
            'notes'    => 'nullable|string|max:500',
        ]);

        try {
            return DB::transaction(function () use ($request, $id, $type) {
                $box      = $this->lockBox($request, $id);
                $currency = strtoupper($request->currency);
                $amount   = (float)$request->amount;
                $balance  = $this->lockBalance($box, $currency);
                $link     = ExtraBox::safeLink($currency);

                // الخزنة المرتبطة: الإيداع في الصندوق = خصم منها، والسحب = إعادة إليها
                if ($link) {
                    $this->applySafeLink($request, $box, $currency, $amount, $type, $link);
                }

                $type === 'deposit'
                    ? $balance->increment('amount', $amount)
                    : $balance->decrement('amount', $amount);

                $newBalance = (float)$balance->fresh()->amount;
                $label      = $type === 'deposit' ? 'تسجيل «عليه»' : 'تسجيل «له»';
                $logType    = $type === 'deposit' ? 'on' : 'for';

                $this->boxLog($box, $logType, $currency, $amount, $newBalance, $request->notes,
                    $this->safeEffect($link, $currency, $logType), $request->user()?->id);

                $this->writeLog(array_merge([
                    'office_id'    => $box->office_id,
                    'safe_type'    => 'extra_box',
                    'action_type'  => $type,
                    'currency'     => $currency,
                    'amount'       => $amount,
                    'description'  => "{$label} ({$currency}) على صندوق: {$box->name}"
                                   . ($request->notes ? " — {$request->notes}" : ''),
                    'performed_by' => $request->user()?->id,
                ], $this->balanceCols($currency, $newBalance)));

                return response()->json([
                    'status'      => 'success',
                    'message'     => $type === 'deposit' ? 'تم تسجيل المبلغ عليه' : 'تم تسجيل المبلغ له',
                    'new_balance' => $newBalance,
                    'currency'    => $currency,
                    'balances'    => $box->balances()->get(),
                ]);
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    // ─── مساعد: تطبيق الربط مع الخزنة (خصم عند الإيداع / إعادة عند السحب) ───
    private function applySafeLink(Request $request, ExtraBox $box, string $currency, float $amount, string $type, array $link, ?string $noteOverride = null): void
    {
        [$kind, $field] = $link;
        $isDeposit  = $type === 'deposit';                 // إيداع في الصندوق
        $safeAction = $isDeposit ? 'withdraw' : 'deposit'; // على الخزنة العكس
        $notes      = $noteOverride ? " — {$noteOverride}" : ($request->notes ? " — {$request->notes}" : '');
        $curName    = ExtraBox::currencyName($currency);

        if ($kind === 'office') {
            $safe = OfficeSafe::where('office_id', $box->office_id)->lockForUpdate()->first();
            if (!$safe) {
                throw new \Exception('هذا المكتب لا يملك خزنة!');
            }
            $current = (float)($safe->$field ?? 0);
            if ($isDeposit && $current < $amount) {
                throw new \Exception("رصيد {$curName} في خزنة المكتب غير كافٍ — المتاح: " . number_format($current, 2));
            }
            $safe->$field = $isDeposit ? $current - $amount : $current + $amount;
            $safe->save();

            $this->writeLog([
                'office_id'        => $box->office_id,
                'safe_type'        => 'office_safe',
                'action_type'      => $safeAction,
                'currency'         => $currency,
                'amount'           => $amount,
                'description'      => ($isDeposit ? "تسليم مبلغ لصندوق" : "استلام من صندوق") . " [{$box->name}] ({$curName})" . $notes,
                'performed_by'     => $request->user()?->id,
                'balance_after'    => (float)$safe->balance,
                'balance_sy_after' => (float)($safe->balance_sy ?? 0),
            ]);
            return;
        }

        // الخزنة الإلكترونية (شام كاش / USDT)
        ElectronicSafe::firstOrCreate(['office_id' => $box->office_id]);
        $safe = ElectronicSafe::where('office_id', $box->office_id)->lockForUpdate()->firstOrFail();
        $current = (float)($safe->$field ?? 0);
        if ($isDeposit && $current < $amount) {
            throw new \Exception("رصيد {$curName} في الخزنة الإلكترونية غير كافٍ — المتاح: " . number_format($current, 2));
        }
        $safe->$field = $isDeposit ? $current - $amount : $current + $amount;
        $safe->save();

        $this->writeLog([
            'office_id'        => $box->office_id,
            'safe_type'        => 'electronic_safe',
            'action_type'      => $safeAction,
            'currency'         => $currency,
            'amount'           => $amount,
            'description'      => ($isDeposit ? "تسليم مبلغ لصندوق" : "استلام من صندوق") . " [{$box->name}] ({$curName})" . $notes,
            'performed_by'     => $request->user()?->id,
            'balance_after'    => (float)$safe->$field,
            'balance_sy_after' => 0,
        ]);
    }

    // ─── POST /extra-boxes/{id}/transfer-to-office  (= تسديد دين «عليه») ──
    // لا يُقبل إلا على رصيد «عليه» وبمبلغ لا يتجاوز الدين الحالي
    /**
     * body: { currency, amount, notes, target_currency: USD|SYP, rate }
     *  - currency        : عملة الصندوق التي يُسحب منها المبلغ
     *  - amount          : المبلغ المسحوب (بعملة currency)
     *  - target_currency : عملة خزنة المكتب المستلمة (دولار أو ليرة)
     *  - rate            : كم وحدة من target_currency تساوي 1 من currency
     *                      (يُتجاهل ويصبح 1 إذا كانت العملتان متطابقتين)
     *  المبلغ المضاف للخزنة = amount × rate
     */
    public function transferToOfficeSafe(Request $request, $id)
    {
        $request->validate([
            'currency'        => 'required|in:' . implode(',', ExtraBox::currencyCodes()),
            'amount'          => 'required|numeric|min:0.01',
            'notes'           => 'required|string|max:500',
            'target_currency' => 'nullable|in:USD,SYP',
            'rate'            => 'nullable|numeric|gt:0',
        ]);

        try {
            return DB::transaction(function () use ($request, $id) {
                $box         = $this->lockBox($request, $id);
                $boxCurrency = strtoupper($request->currency);

                // شام كاش / USDT: النقل يذهب إلى الخزنة الإلكترونية (نفس العملة، بدون سعر صرف)
                $link = ExtraBox::safeLink($boxCurrency);
                if ($link && $link[0] === 'esafe') {
                    return $this->transferToElectronicSafe($request, $box, $boxCurrency, $link[1]);
                }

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

                $officeSafe = OfficeSafe::where('office_id', $box->office_id)
                    ->lockForUpdate()->firstOrFail();

                $boxBalanceRow = $this->lockBalance($box, $boxCurrency);
                $this->assertSettleable($boxBalanceRow, $amount, $boxCurrency);

                // التحويل مسموح حتى لو النتيجة سالبة (مديونية)
                $boxBalanceRow->decrement('amount', $amount);

                if ($target === 'USD') {
                    $officeSafe->balance = (float)$officeSafe->balance + $received;
                } else {
                    $officeSafe->balance_sy = (float)($officeSafe->balance_sy ?? 0) + $received;
                }
                $officeSafe->save();

                $boxBalance          = (float)$boxBalanceRow->fresh()->amount;
                $officeSafeBalance   = (float)$officeSafe->balance;
                $officeSafeBalanceSy = (float)($officeSafe->balance_sy ?? 0);

                $rateText = $target === $boxCurrency
                    ? ''
                    : " (سعر الصرف: 1 {$boxCurrency} = " . rtrim(rtrim(number_format($rate, 6, '.', ''), '0'), '.') . " {$target})";

                $this->boxLog($box, 'settle', $boxCurrency, $amount, $boxBalance, $request->notes,
                    'أُضيف ' . number_format($received, 2) . " {$target} إلى خزنة المكتب{$rateText}",
                    $request->user()?->id);

                // ─ log الصندوق الإضافي (المُرسِل) — بعملة السحب ─
                $this->writeLog(array_merge([
                    'office_id'    => $box->office_id,
                    'safe_type'    => 'extra_box',
                    'action_type'  => 'transfer',
                    'currency'     => $boxCurrency,
                    'amount'       => $amount,
                    'description'  => "تسديد من صندوق [{$box->name}] إلى خزنة المكتب{$rateText} — {$request->notes}",
                    'performed_by' => $request->user()?->id,
                ], $this->balanceCols($boxCurrency, $boxBalance)));

                // ─ log خزنة المكتب (المُستقبِل) — بالعملة المستهدفة والمبلغ بعد الصرف ─
                $this->writeLog([
                    'office_id'        => $box->office_id,
                    'safe_type'        => 'office_safe',
                    'action_type'      => 'deposit',
                    'currency'         => $target,
                    'amount'           => $received,
                    'description'      => "استلام تسديد من صندوق [{$box->name}] ({$amount} {$boxCurrency}){$rateText} — {$request->notes}",
                    'performed_by'     => $request->user()?->id,
                    'balance_after'    => $officeSafeBalance,
                    'balance_sy_after' => $officeSafeBalanceSy,
                ]);

                return response()->json([
                    'status'                 => 'success',
                    'message'                => 'تم التسديد إلى خزنة المكتب بنجاح',
                    'box_balance'            => $boxBalance,
                    'box_currency'           => $boxCurrency,
                    'office_safe_balance'    => $officeSafeBalance,
                    'office_safe_balance_sy' => $officeSafeBalanceSy,
                    'received_amount'        => $received,
                    'target_currency'        => $target,
                ]);
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    // ─── نقل من صندوق إضافي (شام كاش / USDT) إلى الخزنة الإلكترونية ──────────
    private function transferToElectronicSafe(Request $request, ExtraBox $box, string $currency, string $field)
    {
        $amount = (float)$request->amount;
        $curName = ExtraBox::currencyName($currency);

        $boxRow = $this->lockBalance($box, $currency);
        $this->assertSettleable($boxRow, $amount, $currency);

        ElectronicSafe::firstOrCreate(['office_id' => $box->office_id]);
        $safe = ElectronicSafe::where('office_id', $box->office_id)->lockForUpdate()->firstOrFail();

        $boxRow->decrement('amount', $amount);
        $safe->$field = (float)($safe->$field ?? 0) + $amount;
        $safe->save();

        $boxBalance = (float)$boxRow->fresh()->amount;

        $this->boxLog($box, 'settle', $currency, $amount, $boxBalance, $request->notes,
            "أُضيف إلى الخزنة الإلكترونية ({$curName})", $request->user()?->id);

        $this->writeLog(array_merge([
            'office_id'    => $box->office_id,
            'safe_type'    => 'extra_box',
            'action_type'  => 'transfer',
            'currency'     => $currency,
            'amount'       => $amount,
            'description'  => "تسديد من صندوق [{$box->name}] إلى الخزنة الإلكترونية ({$curName}) — {$request->notes}",
            'performed_by' => $request->user()?->id,
        ], $this->balanceCols($currency, $boxBalance)));

        $this->writeLog([
            'office_id'        => $box->office_id,
            'safe_type'        => 'electronic_safe',
            'action_type'      => 'deposit',
            'currency'         => $currency,
            'amount'           => $amount,
            'description'      => "استلام تسديد من صندوق [{$box->name}] ({$curName}) — {$request->notes}",
            'performed_by'     => $request->user()?->id,
            'balance_after'    => (float)$safe->$field,
            'balance_sy_after' => 0,
        ]);

        return response()->json([
            'status'          => 'success',
            'message'         => 'تم التسديد إلى الخزنة الإلكترونية بنجاح',
            'box_balance'     => $boxBalance,
            'box_currency'    => $currency,
            'received_amount' => $amount,
            'target_currency' => $currency,
            'target_safe'     => 'electronic_safe',
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $box = $this->scoped(ExtraBox::query(), $request)->findOrFail($id);

        DB::transaction(function () use ($box) {
            ExtraBoxBalance::where('extra_box_id', $box->id)->delete();
            $box->delete();
        });

        return response()->json(['status' => 'success', 'message' => 'تم حذف الصندوق بنجاح'], 200);
    }

    // ─── GET /extra-boxes/{id}/logs ──────────────────────────────────────
    // سجل عمليات صندوق واحد (الأحدث أولاً)
    public function logs(Request $request, $id)
    {
        $box = $this->scoped(ExtraBox::query(), $request)->findOrFail($id);

        try {
            $logs = ExtraBoxLog::where('extra_box_id', $box->id)
                ->orderByDesc('id')->limit(300)->get();
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'success', 'count' => 0, 'data' => [],
                'note'   => 'جدول سجل الصناديق غير موجود — نفّذ php artisan migrate',
            ]);
        }

        $ids   = $logs->pluck('performed_by')->filter()->unique()->values();
        $names = $ids->isNotEmpty()
            ? DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->toArray()
            : [];

        $data = $logs->map(fn($l) => [
            'id'                => $l->id,
            'action_type'       => $l->action_type,
            'currency'          => $l->currency,
            'amount'            => $l->amount,
            'balance_after'     => $l->balance_after,
            'note'              => $l->note,
            'safe_effect'       => $l->safe_effect,
            'performed_by_name' => $names[$l->performed_by] ?? null,
            'created_at'        => $l->created_at,
        ]);

        return response()->json(['status' => 'success', 'count' => $data->count(), 'data' => $data]);
    }

    // ─── مساعد: التسديد يكون فقط على رصيد «عليه» وبحد أقصى قيمة الدين ────────
    // (رصيد «له» دخل الخزنة أصلاً عند تسجيله، فلا معنى لتسديده)
    private function assertSettleable(ExtraBoxBalance $row, float $amount, string $currency): void
    {
        $balance = (float)$row->amount;

        if ($balance <= 0.000001) {
            $state = $balance < -0.000001
                ? 'رصيد الصندوق بهذه العملة «له» ' . number_format(abs($balance), 2)
                : 'رصيد الصندوق بهذه العملة متوازن';
            throw new \Exception("لا يوجد دين «عليه» بعملة {$currency} للتسديد — {$state}");
        }

        if ($amount > $balance + 0.000001) {
            throw new \Exception('مبلغ التسديد أكبر من الدين الحالي — المتاح للتسديد: ' . number_format($balance, 2) . " {$currency}");
        }
    }

    // ─── مساعد: نص أثر العملية على الخزنة المرتبطة ───────────────────────
    private function safeEffect(?array $link, string $currency, string $type): ?string
    {
        if (!$link) {
            return null;
        }
        [$kind, $field] = $link;
        $label = $kind === 'office'
            ? 'خزنة المكتب (' . ($field === 'balance' ? 'دولار' : 'ليرة سورية') . ')'
            : 'الخزنة الإلكترونية (' . ExtraBox::currencyName($currency) . ')';

        return ($type === 'on' ? 'خُصم من ' : 'أُضيف إلى ') . $label;
    }

    // ─── مساعد: كتابة سجل الصندوق (on = عليه | for = له | settle = تسديد) ──
    private function boxLog(ExtraBox $box, string $type, string $currency, float $amount,
                            float $balanceAfter, ?string $note, ?string $effect, $userId): void
    {
        try {
            ExtraBoxLog::create([
                'extra_box_id'  => $box->id,
                'office_id'     => $box->office_id,
                'action_type'   => $type,
                'currency'      => $currency,
                'amount'        => $amount,
                'balance_after' => $balanceAfter,
                'note'          => $note,
                'safe_effect'   => $effect,
                'performed_by'  => $userId,
            ]);
        } catch (\Throwable $e) {
            report($e); // لا نُفشل العملية المالية بسبب السجل (مثلاً قبل تشغيل migrate)
        }
    }

    // ─── مساعد: تقييد الصناديق بمكتب المستخدم (إلا super_admin) ───────────
    private function scoped($query, Request $request)
    {
        $user = $request->user();
        if ($user && $user->role !== 'super_admin') {
            $query->where('office_id', $user->office_id);
        }
        return $query;
    }

    // ─── مساعد: قفل الصندوق (يُسلسل العمليات المتزامنة على نفس الصندوق) ────
    private function lockBox(Request $request, $id): ExtraBox
    {
        return $this->scoped(ExtraBox::query(), $request)
            ->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    // ─── مساعد: صف رصيد العملة (يُنشأ بصفر إن لم يكن موجوداً) مع قفل ───────
    private function lockBalance(ExtraBox $box, string $currency): ExtraBoxBalance
    {
        ExtraBoxBalance::firstOrCreate(
            ['extra_box_id' => $box->id, 'currency' => $currency],
            ['amount' => 0]
        );

        return ExtraBoxBalance::where('extra_box_id', $box->id)
            ->where('currency', $currency)
            ->lockForUpdate()->firstOrFail();
    }

    // ─── مساعد: أعمدة الرصيد بعد العملية حسب العملة ───────────────────────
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
