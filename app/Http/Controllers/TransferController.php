<?php

namespace App\Http\Controllers;

use App\Models\Transfer;
use App\Models\MainSafe;
use App\Models\Currency;
use App\Models\TransferHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TransferController extends Controller
{
    public function index(Request $request)
{
    $user  = Auth::user();
    $query = Transfer::query();

    // إذا طلب المستخدم الحوالات المؤرشفة تحديداً
    if ($request->has('archived') && $request->archived == 1) {
        $query->where('status', 'archived');
    } else {
        // الافتراضي: جلب كل شيء ما عدا المؤرشف لكي لا تزدحم الشاشة
        $query->where('status', '!=', 'archived');
    }

    if ($request->has('status') && $request->status !== 'archived') {
        $query->where('status', $request->status);
    }

    $query->with(['sender.country', 'sender.city', 'currency', 'sendCurrency', 'destinationOffice', 'destinationCountry']);

    if ($user->role !== 'super_admin') {
        $query->where('destination_office_id', $user->office_id);
    }

    $transfers = $query->orderBy('created_at', 'desc')->get();

    return response()->json([
        'status' => 'success',
        'data'   => $transfers,
    ], 200);
}

    // ─────────────────────────────────────────────────────────────────────
    // إنشاء حوالة عادية (زبون / كاشير)
    // ─────────────────────────────────────────────────────────────────────
    public function store(Request $request)
    {
        $validated = $request->validate([
            'amount'                 => 'required|numeric|min:1',
            'currency_id'            => 'required|exists:currencies,id',
            'send_currency_id'       => 'required|exists:currencies,id',
            'receiver_name'          => 'required|string|max:255',
            'receiver_phone'         => 'required|string|max:20',
            'destination_office_id'  => 'required_without:destination_country_id|nullable|exists:offices,id',
            'destination_country_id' => 'required_without:destination_office_id|nullable|exists:countries,id',
            'destination_city'       => 'required_with:destination_country_id|nullable|string',
        ]);

        $trackingCode = 'TRX-' . strtoupper(Str::random(8));

        $currency        = Currency::with(['rates', 'sypRates'])->findOrFail($validated['send_currency_id']);
        $receiveCurrency = Currency::findOrFail($validated['currency_id']);

        // عملة الاستلام تحدد جهة التصريف: SYP → أسعار السوري، غير ذلك → أسعار الدولار
        $rateType = $receiveCurrency->receiveRateType();

        if (!$currency->supportsRateType($rateType)) {
            return response()->json([
                'status'  => 'error',
                'message' => "لا يوجد سعر صرف بالسوري للعملة {$currency->code}",
            ], 422);
        }

        [$amountInUsd, $appliedRate, $amountInSyp] = $this->resolveRates(
            $currency,
            (float) $validated['amount'],
            $rateType
        );

        $transfer = Transfer::create([
            'tracking_code'          => $trackingCode,
            'sender_id'              => $request->input('sender_id', Auth::id()),
            'amount'                 => $validated['amount'],
            'amount_in_usd'          => $amountInUsd,
            'rate_type'              => $rateType,
            'applied_rate'           => $appliedRate,
            'amount_in_syp'          => $amountInSyp,
            'currency_id'            => $validated['currency_id'],
            'send_currency_id'       => $validated['send_currency_id'],
            'destination_office_id'  => $validated['destination_office_id'] ?? null,
            'destination_country_id' => $validated['destination_country_id'] ?? null,
            'destination_city'       => $validated['destination_city'] ?? null,
            'receiver_name'          => $validated['receiver_name'],
            'receiver_phone'         => $validated['receiver_phone'],
            'status'                 => $request->input('status', 'waiting'),
            'fee'                    => 0,
            'receiver_id_image'      => null,
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Transfer created successfully',
            'data'    => $transfer,
        ], 201);
    }

    // ─────────────────────────────────────────────────────────────────────
    // إنشاء حوالة الوكيل (agent)
    // - الأموال تذهب إلى super_safe
    // - نسبة من fee تذهب إلى صندوق المندوب (main_safe)
    // - الباقي يذهب إلى super_safe
    // ─────────────────────────────────────────────────────────────────────
    public function storeAgentTransfer(Request $request)
    {
        $validated = $request->validate([
            'amount'                => 'required|numeric|min:1',
            'currency_id'           => 'required|exists:currencies,id',
            'send_currency_id'      => 'required|exists:currencies,id',
            'receiver_name'         => 'required|string|max:255',
            'receiver_phone'        => 'required|string|max:20',
            'destination_city'      => 'required|string',
            'destination_office_id' => 'required|exists:offices,id',
        ]);

        return DB::transaction(function () use ($validated) {
            $agent    = Auth::user();
            $currency        = Currency::with(['rates', 'sypRates'])->findOrFail($validated['send_currency_id']);
            $receiveCurrency = Currency::findOrFail($validated['currency_id']);
            $amount          = (float) $validated['amount'];

            // عملة الاستلام تحدد جهة التصريف: SYP → أسعار السوري، غير ذلك → أسعار الدولار
            $rateType = $receiveCurrency->receiveRateType();

            if (!$currency->supportsRateType($rateType)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => "لا يوجد سعر صرف بالسوري للعملة {$currency->code}",
                ], 422);
            }

            [$amountInUsd, $appliedRate, $amountInSyp] = $this->resolveRates($currency, $amount, $rateType);

            // ── حساب الـ fee = فرق السعر (سعر البيع - سعر التكلفة) × المبلغ ──
            // بالدولار: يُحفظ في fee (كما كان).  بالسوري: يُحفظ في fee_syp ولا يختلط مع الدولار.
            $totalFee    = 0;
            $totalFeeSyp = null;

            if ($rateType === Currency::RATE_SYP) {
                $costSyp     = $currency->costPrice(Currency::RATE_SYP, $appliedRate);
                $totalFeeSyp = max(0, $amount * ($appliedRate - $costSyp));
            } else {
                $priceDiff = $appliedRate - (float) ($currency->main_price ?? $appliedRate);
                $totalFee  = max(0, $amount * $priceDiff);
            }

            // ── صندوق المندوب (main_safe) ──────────────────────────────
            $agentSafe = MainSafe::where('owner_type', 'App\\Models\\User')
                ->where('owner_id', $agent->id)
                ->lockForUpdate()
                ->first();

            // نسبة ربح المندوب تُطبَّق على الـ fee (لا على المبلغ كله)
            $agentRatio  = $agentSafe ? (float) $agentSafe->agent_profit_ratio : 0;
            $agentProfit = $amountInUsd * ($agentRatio / 100);

            $trackingCode = 'TRX-' . strtoupper(Str::random(8));

            // ── إنشاء الحوالة ──────────────────────────────────────────
            $transfer = Transfer::create([
                'tracking_code'         => $trackingCode,
                'sender_id'             => $agent->id,
                'amount'                => $amount,
                'amount_in_usd'         => $amountInUsd,
                'rate_type'             => $rateType,
                'applied_rate'          => $appliedRate,
                'amount_in_syp'         => $amountInSyp,
                'currency_id'           => $validated['currency_id'],
                'send_currency_id'      => $validated['send_currency_id'],
                'destination_office_id' => $validated['destination_office_id'],
                'destination_city'      => $validated['destination_city'],
                'receiver_name'         => $validated['receiver_name'],
                'receiver_phone'        => $validated['receiver_phone'],
                'status'                => 'ready',
                'fee'                   => $totalFee,       // ✅ الـ fee الحقيقي (بالدولار)
                'fee_syp'               => $totalFeeSyp,    // ✅ الـ fee بالسوري (إن كانت الحوالة بالسوري)
                'agent_profit'          => $agentProfit,    // ✅ نسبة المندوب من fee
            ]);

            // ── تحديث صندوق المندوب — يُضاف الربح هنا فقط (مرة واحدة عند الإنشاء) ──
            // لا تُضف مرة ثانية عند completed (راجع update())
            if ($agentSafe && $agentProfit > 0) {
                $agentSafe->increment('agent_profit', $agentProfit);
            }

            return response()->json([
                'status'  => 'success',
                'message' => 'تم إنشاء الحوالة بنجاح',
                'data'    => $transfer,
            ], 201);
        });
    }

    // ─────────────────────────────────────────────────────────────────────
    // تعديل حوالة (admin / super_admin)
    // ─────────────────────────────────────────────────────────────────────
    public function editTransfer(Request $request, $id)
    {
        $transfer = Transfer::findOrFail($id);
        $user     = Auth::user();

        if (!in_array($user->role, ['admin', 'super_admin'])) {
            return response()->json(['message' => 'غير مصرح لك بتعديل الحوالة'], 403);
        }

        $validated = $request->validate([
            'receiver_name'  => 'sometimes|string|max:255',
            'receiver_phone' => 'sometimes|string|max:20',
            'amount'         => 'sometimes|numeric|min:1',
            'fee'            => 'sometimes|numeric|min:0',
            'notes'          => 'sometimes|nullable|string|max:500',
        ]);

        $updateFields = array_filter($validated, fn($k) => $k !== 'notes', ARRAY_FILTER_USE_KEY);

        if (isset($updateFields['amount'])) {
            $currency = Currency::with(['rates', 'sypRates'])->find($transfer->send_currency_id);
            if ($currency) {
                [$amountInUsd, $appliedRate, $amountInSyp] = $this->resolveRates(
                    $currency,
                    (float) $updateFields['amount'],
                    $transfer->rate_type ?? Currency::RATE_USD
                );

                $updateFields['amount_in_usd'] = $amountInUsd;
                $updateFields['applied_rate']  = $appliedRate;
                $updateFields['amount_in_syp'] = $amountInSyp;
            }
        }

        $oldValues = [];
        foreach (array_keys($updateFields) as $k) {
            $oldValues[$k] = $transfer->{$k};
        }

        $transfer->update($updateFields);

        $this->recordHistory($transfer, $oldValues, $updateFields, 'edited');

        return response()->json([
            'status'  => 'success',
            'message' => 'تم تعديل الحوالة بنجاح',
            'data'    => $transfer->load(['sender', 'currency', 'sendCurrency']),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // سجل تعديلات الحوالة
    // ─────────────────────────────────────────────────────────────────────
    public function transferHistory(Request $request, $id = null)
    {
        $user = Auth::user();

        // علاقة الموظف في الموديل اسمها admin (وليس editor)
        if ($id) {
            $history = TransferHistory::where('transfer_id', $id)
                ->with('admin:id,name')
                ->orderBy('created_at', 'desc')
                ->get();
        } else {
            if (!in_array($user->role, ['admin', 'super_admin', 'accountant'])) {
                return response()->json(['message' => 'غير مصرح لك بعرض سجل التعديلات'], 403);
            }

            $query = TransferHistory::with([
                'transfer:id,tracking_code,sender_id,receiver_name,destination_office_id',
                'transfer.sender:id,name',
                'admin:id,name',
            ])->orderBy('created_at', 'desc');

            // غير السوبر أدمن: سجلات حوالات مكتبه فقط
            if ($user->role !== 'super_admin') {
                $query->whereHas('transfer', fn ($q) => $q->where('destination_office_id', $user->office_id));
            }

            $history = $query->get();   // بدون حد 200: كل السجلات تُعرض
        }

        return response()->json(['status' => 'success', 'count' => $history->count(), 'data' => $history]);
    }

    /** تسجيل سجل تعديل — لا يُسقط العملية الأصلية إن فشل */
    private function recordHistory(Transfer $transfer, array $old, array $new, string $action): void
    {
        try {
            TransferHistory::create([
                'transfer_id' => $transfer->id,
                'admin_id'    => Auth::id(),
                'old_data'    => $old,
                'new_data'    => $new,
                'action'      => $action,
            ]);
        } catch (\Throwable $e) {
            Log::error('فشل تسجيل سجل التعديل للحوالة ' . $transfer->id . ': ' . $e->getMessage());
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // تحديث حالة الحوالة + احتساب الأرباح
    // ─────────────────────────────────────────────────────────────────────
 public function update(Request $request, $id)
{
    $transfer = Transfer::findOrFail($id);
    $user = Auth::user();
    $oldSnapshot = ['status' => $transfer->status, 'fee' => $transfer->fee];

    // 1. التحقق من الصلاحيات والبيانات المرسلة حسب دور الموظف
    if (in_array($user->role, ['admin', 'super_admin'])) {
        $request->validate([
            'status' => 'required|in:ready,rejected',
            'fee'    => 'required_if:status,ready|nullable|numeric|min:0'
        ]);
    } elseif (in_array($user->role, ['cashier', 'accountant'])) {
        $request->validate([
            'status'            => 'required|in:completed',
            'receiver_id_image' => 'required|image|mimes:jpeg,png,jpg|max:4096'
        ]);
    } else {
        return response()->json(['message' => 'ليس لديك صلاحية لتحديث الحوالة'], 403);
    }

    // 2. تطبيق التعديلات داخل Transaction
    try {
    return DB::transaction(function () use ($request, $transfer, $user, $oldSnapshot) {

        // الإدمن يوافق على الحوالة الواردة ويجهزها للاستلام
       if (in_array($user->role, ['admin', 'super_admin'])) {
            if ($transfer->status !== 'waiting') {
                return response()->json(['message' => 'لا يمكن تعديل حوالة تمت معالجتها مسبقاً'], 422);
            }

            if ($request->status === 'ready') {
                // الإشعارات لا يجب أن تُسقط العملية أبداً: أي فشل فيها يُسجَّل فقط
                try {
                    $customer = \App\Models\User::find($transfer->sender_id);
                    if ($customer && $customer->fcm_token) {
                        $fcmService = new \App\Services\FcmService();
                        $fcmService->sendNotification(
                            $customer->fcm_token,
                            "حوالتك جاهزة! ✅",
                            "طلبك للحوالة رقم ({$transfer->tracking_code}) أصبح جاهزاً للاستلام.",
                            [
                                'transfer_id'  => (string) $transfer->id,
                                'type'         => 'transfer_ready',
                                'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                            ]
                        );
                    }
                } catch (\Throwable $e) {
                    Log::error('فشل إشعار FCM للحوالة ' . $transfer->id . ': ' . $e->getMessage());
                }

                // واتساب: يعمل فقط عند ضبط الرابط في config/services.php (whatsapp.url / whatsapp.token)
                $waUrl = config('services.whatsapp.url');
                if ($waUrl) {
                    try {
                        $amount   = round((float) $transfer->receive_amount, 2);
                        $currency = $transfer->currency->code ?? '';
                        Http::timeout(5)->post($waUrl, [
                            'token' => config('services.whatsapp.token'),
                            'to'    => $transfer->receiver_phone,
                            'body'  => "مرحباً المستلم الكريم، نعلمك أن حوالتك رقم ({$transfer->tracking_code}) بقيمة $amount $currency أصبحت جاهزة للاستلام الآن من مكتبنا.",
                        ]);
                    } catch (\Throwable $e) {
                        Log::error('فشل إرسال واتساب للحوالة ' . $transfer->id . ': ' . $e->getMessage());
                    }
                }

                $transfer->fee = $request->fee ?? 0;
            }

            $transfer->status = $request->status;
        }

        // الكاشير يسلم المبلغ وينهي الحوالة
        elseif (in_array($user->role, ['cashier', 'accountant'])) {
            if ($request->status === 'completed' && $transfer->status === 'ready') {

                // جلب بيانات مرسل الحوالة للتحقق من دوره
                $sender = \App\Models\User::find($transfer->sender_id);
                $isAgent = $sender && $sender->role === 'agent';

                if ($isAgent) {
                    // حوالة الوكيل: سحب المبلغ من صندوق المكتب فقط
                    // ✅ الربح لا يُضاف هنا — أُضيف بالفعل عند إنشاء الحوالة في storeAgentTransfer
                   $officeSafe = \App\Models\MainSafe::where('owner_id', $transfer->destination_office_id)
                        ->where('owner_type', 'App\Models\Office')
                        ->lockForUpdate()
                        ->first();
                    if (!$officeSafe) throw new \DomainException("صندوق المكتب غير موجود (MainSafe) للمكتب رقم {$transfer->destination_office_id}");
                    if ($officeSafe->balance < $transfer->amount_in_usd) {
                        throw new \DomainException("رصيد صندوق المكتب الرئيسي غير كافٍ لتسليم الحوالة (المتاح: " . number_format($officeSafe->balance, 2) . " — المطلوب: " . number_format($transfer->amount_in_usd, 2) . ")");
                    }

                    $officeSafe->decrement('balance', $transfer->amount_in_usd);
                    // توثيق عملية السحب من السوبر أدمن (مستحسن لضبط الحسابات)
                    \App\Models\SuperSafeLog::create([
                        'type'           => 'withdraw',
                        'amount'         => $transfer->amount_in_usd,
                        'office_id'      => $transfer->destination_office_id,
                        'office_name'    => 'تسليم حوالة وكيل',
                        'note'           => "سحب لتسليم حوالة وكيل | كود: {$transfer->tracking_code}",

                    ]);

                } else {
                    // 2. حالة حوالة الزبون العادي (ليس وكيل)
                    // تحديث رصيد الصندوق الرئيسي للمكتب وحساب الأرباح
                    $officeSafe = \App\Models\MainSafe::where('owner_id', $transfer->destination_office_id)
                        ->where('owner_type', 'App\Models\Office')
                        ->lockForUpdate()
                        ->first();

                    if (!$officeSafe) throw new \DomainException("صندوق المكتب غير موجود (MainSafe) للمكتب رقم {$transfer->destination_office_id}");
                    if ($officeSafe->balance < $transfer->amount_in_usd) {
                        throw new \DomainException("رصيد صندوق المكتب الرئيسي غير كافٍ لتسليم الحوالة (المتاح: " . number_format($officeSafe->balance, 2) . " — المطلوب: " . number_format($transfer->amount_in_usd, 2) . ")");
                    }

                    $officeSafe->decrement('balance', $transfer->amount_in_usd);
                }
                    // حساب الربح
                    $currency = \App\Models\Currency::with(['rates', 'sypRates'])->find($transfer->send_currency_id);
                    if ($currency) {
                        $amount   = (float) $transfer->amount;
                        $rateType = $transfer->rate_type ?? \App\Models\Currency::RATE_USD;

                        if ($rateType === \App\Models\Currency::RATE_SYP) {
                            // حوالة بالسوري: الربح بالسوري يُحفظ في fee_syp ولا يُضاف لصندوق الأرباح (بالدولار)
                            $appliedRate = $currency->effectiveRate($amount, \App\Models\Currency::RATE_SYP);
                            $costSyp     = $currency->costPrice(\App\Models\Currency::RATE_SYP, $appliedRate);
                            $transfer->fee_syp = max(0, $amount * ($appliedRate - $costSyp));
                        } else {
                            // حوالة بالدولار: كما كانت تماماً (لكن الآن الشرائح من نوع usd فقط)
                            $appliedRate = $currency->effectiveRate($amount, \App\Models\Currency::RATE_USD);
                            $priceDiff   = abs($appliedRate - (float) $currency->main_price);
                            $profit      = $amount * $priceDiff;

                            $transfer->fee = $profit;

                            $profitSafe = \App\Models\ProfitSafe::firstOrCreate(
                                ['office_id' => $transfer->destination_office_id],
                                ['profit_trade' => 0, 'profit_main' => 0]
                            );
                            $profitSafe->increment('profit_main', $profit);
                        }
                    }


                // --- الإجراءات المشتركة (رفع الصورة وتحديث الحالة) ---

                // رفع صورة الهوية
                if ($request->hasFile('receiver_id_image')) {
                    $path = $request->file('receiver_id_image')->store('receipts', 'public');
                    $transfer->receiver_id_image = $path;
                }

                $transfer->status = $request->status;
            }
        }

        // حفظ التغييرات النهائية
        $transfer->save();

        // سجل التعديلات: تغيير الحالة / العمولة
        $this->recordHistory(
            $transfer,
            $oldSnapshot,
            ['status' => $transfer->status, 'fee' => $transfer->fee],
            'status_change'
        );

        // إشعار اكتمال الحوالة
        if ($transfer->status === 'completed') {
            $sender = \App\Models\User::find($transfer->sender_id);
            if ($sender && $sender->fcm_token) {
              try {
                $fcmService = new \App\Services\FcmService();
                $fcmService->sendNotification(
                    $sender->fcm_token,
                    'اكتملت الحوالة! 🎉',
                    "تم تسليم حوالتك رقم ({$transfer->tracking_code}) بنجاح.",
                    [
                        'transfer_id'     => (string) $transfer->id,
                        'tracking_code'   => (string) $transfer->tracking_code,
                        'current_user_id' => (string) $sender->id,
                        'type'            => 'transfer_completed',
                    ]
                );
              } catch (\Throwable $e) {
                Log::error('فشل إشعار اكتمال الحوالة ' . $transfer->id . ': ' . $e->getMessage());
              }
            }
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'تم تحديث الحوالة وتعديل الصناديق بنجاح',
            'data'    => $transfer->load(['sender', 'currency', 'sendCurrency', 'sender.country']),
        ], 200);
    });
    } catch (\DomainException $e) {
        return response()->json(['message' => $e->getMessage()], 422);
    } catch (\Throwable $e) {
        Log::error('update transfer ' . $id . ' failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        return response()->json([
            'message' => config('app.debug') ? $e->getMessage() : 'حدث خطأ غير متوقع أثناء تحديث الحوالة',
        ], 500);
    }
}
    // ─────────────────────────────────────────────────────────────────────
    // GET /agent/safe  — رصيد وسجل الصندوق الخاص بالمندوب
    // ─────────────────────────────────────────────────────────────────────
    public function agentSafeDetails(Request $request)
    {
        $agent = $request->user();

        if ($agent->role !== 'agent') {
            return response()->json(['message' => 'غير مصرح'], 403);
        }

        $safe = MainSafe::where('owner_type', 'App\\Models\\User')
            ->where('owner_id', $agent->id)
            ->first();

        // ✅ آخر 50 حوالة للمندوب — بـ sender_id (لا agent_id)
        $transfers = Transfer::where('sender_id', $agent->id)
            ->with(['currency', 'sendCurrency', 'destinationOffice'])
            ->orderBy('created_at', 'desc')
            ->take(50)
            ->get();

        // ✅ قراءة النسبة من MainSafe أولاً ثم من users كـ fallback
        $profitRatio = 0.0;
        if ($safe && $safe->agent_profit_ratio > 0) {
            $profitRatio = (float) $safe->agent_profit_ratio;
        } elseif ($agent->agent_profit_ratio > 0) {
            $profitRatio = (float) $agent->agent_profit_ratio;
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'balance'            => $safe ? (float) $safe->balance : 0,
                'agent_profit'       => $safe ? (float) $safe->agent_profit : 0,
                'agent_profit_ratio' => $profitRatio,
                'transfers'          => $transfers,
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // PATCH /agent/safe/update-ratio  (super_admin فقط)
    // تحديث نسبة ربح المندوب
    // ─────────────────────────────────────────────────────────────────────
    public function updateAgentProfitRatio(Request $request)
    {
        if (Auth::user()->role !== 'super_admin') {
            return response()->json(['message' => 'غير مصرح'], 403);
        }

        $validated = $request->validate([
            'agent_id'           => 'required|exists:users,id',
            'agent_profit_ratio' => 'required|numeric|min:0|max:100',
        ]);

        $safe = MainSafe::where('owner_type', 'App\\Models\\User')
            ->where('owner_id', $validated['agent_id'])
            ->first();

        if (!$safe) {
            $safe = MainSafe::create([
                'owner_type'         => 'App\\Models\\User',
                'owner_id'           => $validated['agent_id'],
                'balance'            => 0,
                'agent_profit_ratio' => $validated['agent_profit_ratio'],
                'agent_profit'       => 0,
            ]);
        } else {
            $safe->update(['agent_profit_ratio' => $validated['agent_profit_ratio']]);
        }

        return response()->json([
            'status'             => 'success',
            'message'            => 'تم تحديث نسبة ربح المندوب بنجاح',
            'agent_profit_ratio' => (float) $safe->agent_profit_ratio,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // سعر الصرف الفعلي (شرائح أو افتراضي)
    // ─────────────────────────────────────────────────────────────────────
    private function getEffectiveRate(Currency $currency, float $amount): float
    {
        return $currency->effectiveRate($amount, Currency::RATE_USD);
    }

    // ─────────────────────────────────────────────────────────────────────
    // يحسب [المبلغ بالدولار، السعر المطبّق، المبلغ بالسوري]
    // - amount_in_usd يُحسب دائماً بسعر الدولار (حتى تبقى الصناديق كما هي)
    // - السعر المطبّق والمبلغ بالسوري يُحسبان حسب rate_type
    // ─────────────────────────────────────────────────────────────────────
    private function resolveRates(Currency $currency, float $amount, string $rateType): array
    {
        $amountInUsd = $amount * $currency->effectiveRate($amount, Currency::RATE_USD);
        $appliedRate = $currency->effectiveRate($amount, $rateType);
        $amountInSyp = $rateType === Currency::RATE_SYP ? $amount * $appliedRate : null;

        return [$amountInUsd, $appliedRate, $amountInSyp];
    }

    // ─────────────────────────────────────────────────────────────────────
    // POST /users/{id}/nullify-transfers
    // يُفرّغ sender_id في الحوالات لتجنب قيود المفاتيح الخارجية عند الحذف
    // ─────────────────────────────────────────────────────────────────────
    public function nullifyUserTransfers(Request $request, $id)
    {
        $user = Auth::user();

        if ($user->role !== 'super_admin') {
            return response()->json(['message' => 'غير مصرح'], 403);
        }

        // ✅ تفريغ sender_id → null للحفاظ على السجل المالي
        // (يعمل بعد migration يجعل sender_id nullable)
        $count = Transfer::where('sender_id', $id)->count();
        Transfer::where('sender_id', $id)->update(['sender_id' => null]);

        return response()->json([
            'status'   => 'success',
            'message'  => 'تم تفريغ مرجع المستخدم من الحوالات مع الحفاظ على السجل المالي',
            'affected' => $count,
        ]);
    }
}
