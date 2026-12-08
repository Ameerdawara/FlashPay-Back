<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\OfficeSafe;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ExpenseController extends Controller
{
    public const CATEGORIES = [
        'rent', 'utilities', 'transport', 'supplies',
        'maintenance', 'marketing', 'government', 'other',
    ];

    /* ═══════════════════════════════════════════════════════════
     *  أدوات مساعدة
     * ═══════════════════════════════════════════════════════════ */

    private function scoped(Request $request)
    {
        $user = Auth::user();
        $q = Expense::with(['employee:id,name,role', 'creator:id,name', 'office:id,name']);

        if ($user->role === 'super_admin') {
            if ($request->filled('office_id')) {
                $q->where('office_id', $request->office_id);
            }
        } else {
            $q->where('office_id', $user->office_id);
        }
        return $q;
    }

    private function totals($rows): array
    {
        $sal = $rows->where('type', 'salary');
        $oth = $rows->where('type', '!=', 'salary');

        return [
            'salaries_usd' => round($sal->sum('amount_usd'), 2),
            'salaries_syp' => round($sal->sum('amount_syp'), 2),
            'other_usd'    => round($oth->sum('amount_usd'), 2),
            'other_syp'    => round($oth->sum('amount_syp'), 2),
            'total_usd'    => round($rows->sum('amount_usd'), 2),
            'total_syp'    => round($rows->sum('amount_syp'), 2),
            'count'        => $rows->count(),
        ];
    }

    private function fmt($n, int $d = 2): string
    {
        return number_format((float) $n, $d, '.', ',');
    }

    private function safePayload(?OfficeSafe $safe): ?array
    {
        return $safe ? [
            'balance'    => (float) $safe->balance,
            'balance_sy' => (float) $safe->balance_sy,
        ] : null;
    }

    /* ═══════════════════════════════════════════════════════════
     *  الخزنة الأساسية (OfficeSafe): قفل + فحص رصيد + خصم/إرجاع + تسجيل
     *  يجب استدعاؤها داخل DB::transaction
     * ═══════════════════════════════════════════════════════════ */

    private function lockSafe(int $officeId): OfficeSafe
    {
        $safe = OfficeSafe::where('office_id', $officeId)->lockForUpdate()->first();
        if (!$safe) {
            throw new \DomainException('هذا المكتب لا يملك خزنة أساسية!');
        }
        return $safe;
    }

    private function assertCovers(OfficeSafe $safe, float $usd, float $syp): void
    {
        $missing = [];
        if (round($usd - (float) $safe->balance, 2) > 0) {
            $missing[] = 'الدولار (المطلوب $' . $this->fmt($usd) . ' — المتاح $' . $this->fmt($safe->balance) . ')';
        }
        if (round($syp - (float) $safe->balance_sy, 2) > 0) {
            $missing[] = 'الليرة السورية (المطلوب ' . $this->fmt($syp, 0) . ' — المتاح ' . $this->fmt($safe->balance_sy, 0) . ')';
        }
        if ($missing) {
            throw new \DomainException('رصيد الخزنة الأساسية غير كافٍ: ' . implode('، ', $missing));
        }
    }

    private function logSafe(OfficeSafe $safe, string $actionType, string $currency, float $amount, string $description): void
    {
        DB::table('safe_action_logs')->insert([
            'office_id'        => $safe->office_id,
            'safe_type'        => 'office_safe',
            'action_type'      => $actionType,
            'currency'         => $currency,
            'amount'           => $amount,
            'description'      => mb_substr($description, 0, 255),
            'performed_by'     => Auth::id(),
            'balance_after'    => $safe->balance,
            'balance_sy_after' => $safe->balance_sy,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    /** خصم من الخزنة الأساسية (دولار و/أو ليرة) + سطر سجل لكل عملة */
    private function deduct(int $officeId, float $usd, float $syp, string $actionType, string $description): OfficeSafe
    {
        $safe = $this->lockSafe($officeId);
        $this->assertCovers($safe, $usd, $syp);

        if ($usd > 0) $safe->decrement('balance', $usd);
        if ($syp > 0) $safe->decrement('balance_sy', $syp);
        $safe->refresh();

        if ($usd > 0) $this->logSafe($safe, $actionType, 'USD', $usd, $description);
        if ($syp > 0) $this->logSafe($safe, $actionType, 'SYP', $syp, $description);

        return $safe;
    }

    /** إرجاع مبلغ إلى الخزنة الأساسية (عند حذف مصروف سبق خصمه) */
    private function credit(int $officeId, float $usd, float $syp, string $actionType, string $description): OfficeSafe
    {
        $safe = $this->lockSafe($officeId);

        if ($usd > 0) $safe->increment('balance', $usd);
        if ($syp > 0) $safe->increment('balance_sy', $syp);
        $safe->refresh();

        if ($usd > 0) $this->logSafe($safe, $actionType, 'USD', $usd, $description);
        if ($syp > 0) $this->logSafe($safe, $actionType, 'SYP', $syp, $description);

        return $safe;
    }

    /* ═══════════════════════════════════════════════════════════
     *  المصاريف
     * ═══════════════════════════════════════════════════════════ */

    /** GET /expenses?month=YYYY-MM&office_id= */
    public function index(Request $request)
    {
        $request->validate(['month' => ['nullable', 'regex:/^\d{4}-\d{2}$/']]);

        $q = $this->scoped($request);
        if ($request->filled('month')) {
            $q->where('month', $request->month);
        }
        $rows = $q->orderBy('expense_date', 'desc')->orderBy('id', 'desc')->get();

        return response()->json(['status' => 'success', 'totals' => $this->totals($rows), 'data' => $rows]);
    }

    /** POST /expenses  — يُخصم من الخزنة الأساسية للمكتب */
    public function store(Request $request)
    {
        $user = Auth::user();

        $v = $request->validate([
            'title'        => 'required|string|max:255',
            'category'     => 'required|in:' . implode(',', self::CATEGORIES),
            'amount_usd'   => 'nullable|numeric|min:0',
            'amount_syp'   => 'nullable|numeric|min:0',
            'expense_date' => 'required|date',
            'notes'        => 'nullable|string|max:1000',
            'office_id'    => 'nullable|exists:offices,id',
        ]);

        $usd = (float) ($v['amount_usd'] ?? 0);
        $syp = (float) ($v['amount_syp'] ?? 0);
        if ($usd <= 0 && $syp <= 0) {
            return response()->json(['message' => 'يجب إدخال مبلغ بالدولار أو بالليرة السورية (أو كليهما)'], 422);
        }

        $officeId = $user->role === 'super_admin' ? ($v['office_id'] ?? null) : $user->office_id;
        if (!$officeId) {
            return response()->json(['message' => 'يرجى تحديد المكتب'], 422);
        }

        try {
            [$expense, $safe] = DB::transaction(function () use ($v, $user, $officeId, $usd, $syp) {
                $safe = $this->deduct($officeId, $usd, $syp, 'expense', 'مصروف خارجي: ' . $v['title']);

                $expense = Expense::create([
                    'office_id'    => $officeId,
                    'type'         => 'other',
                    'category'     => $v['category'],
                    'title'        => $v['title'],
                    'amount_usd'   => $usd,
                    'amount_syp'   => $syp,
                    'expense_date' => $v['expense_date'],
                    'month'        => substr($v['expense_date'], 0, 7),
                    'notes'        => $v['notes'] ?? null,
                    'deducted'     => true,
                    'created_by'   => $user->id,
                ]);

                return [$expense, $safe];
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'تمت إضافة المصروف وخصمه من الخزنة الأساسية',
            'data'    => $expense,
            'safe'    => $this->safePayload($safe),
        ], 201);
    }

    /** DELETE /expenses/{id} — يُرجع المبلغ للخزنة إن كان قد خُصم */
    public function destroy($id)
    {
        $user = Auth::user();

        try {
            return DB::transaction(function () use ($id, $user) {
                $expense = Expense::lockForUpdate()->findOrFail($id);

                if ($user->role !== 'super_admin' && $expense->office_id !== $user->office_id) {
                    return response()->json(['message' => 'غير مصرح'], 403);
                }
                // المحاسب لا يحذف سجلات الرواتب
                if ($expense->type === 'salary' && $user->role === 'accountant') {
                    return response()->json(['message' => 'حذف الرواتب للمدير فقط'], 403);
                }

                $safe = null;
                if ($expense->deducted) {
                    $safe = $this->credit(
                        $expense->office_id,
                        (float) $expense->amount_usd,
                        (float) $expense->amount_syp,
                        'expense_refund',
                        'استرجاع ' . ($expense->type === 'salary' ? 'راتب' : 'مصروف') . ': ' . $expense->title
                    );
                }

                $expense->delete();

                return response()->json([
                    'status'  => 'success',
                    'message' => $expense->deducted ? 'تم الحذف وإرجاع المبلغ إلى الخزنة الأساسية' : 'تم الحذف',
                    'safe'    => $this->safePayload($safe),
                ]);
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /* ═══════════════════════════════════════════════════════════
     *  الرواتب
     * ═══════════════════════════════════════════════════════════ */

    /** موظفو المكتب المسموح للمستخدم الحالي بصرف رواتبهم */
    private function staffQuery(Request $request)
    {
        $actor   = Auth::user();
        $allowed = $actor->role === 'admin'
            ? ['cashier', 'accountant']
            : ['admin', 'cashier', 'accountant'];

        $q = User::whereIn('role', $allowed)
            ->whereNotNull('office_id')
            ->where('is_active', 1);

        if ($actor->role === 'super_admin') {
            if ($request->filled('office_id')) $q->where('office_id', $request->office_id);
        } else {
            $q->where('office_id', $actor->office_id);
        }
        return $q;
    }

    private function salaryPaid(int $userId, string $month): bool
    {
        return Expense::where('user_id', $userId)->where('month', $month)->where('type', 'salary')->exists();
    }

    /** ينشئ سجل راتب ويخصمه من الخزنة. داخل transaction فقط. */
    private function paySalaryRecord(User $u, string $month): Expense
    {
        $usd = (float) $u->salary_usd;
        $syp = (float) $u->salary_syp;

        $this->deduct($u->office_id, $usd, $syp, 'salary', "راتب {$u->name} — شهر {$month}");

        $day = str_pad((string) min((int) now()->format('d'), 28), 2, '0', STR_PAD_LEFT);

        return Expense::create([
            'office_id'    => $u->office_id,
            'type'         => 'salary',
            'category'     => 'salary',
            'title'        => 'راتب ' . $u->name,
            'amount_usd'   => $usd,
            'amount_syp'   => $syp,
            'user_id'      => $u->id,
            'expense_date' => "{$month}-{$day}",
            'month'        => $month,
            'deducted'     => true,
            'created_by'   => Auth::id(),
        ]);
    }

    /** GET /salaries/employees?month=YYYY-MM&office_id= — قائمة الموظفين مع حالة صرف الراتب */
    public function employees(Request $request)
    {
        $v = $request->validate([
            'month'     => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'office_id' => 'nullable|exists:offices,id',
        ]);

        $actor = Auth::user();
        $order = ['admin' => 0, 'accountant' => 1, 'cashier' => 2];

        $staff = $this->staffQuery($request)->with('office:id,name')->get()
            ->sortBy(fn ($u) => ($order[$u->role] ?? 9) . '-' . $u->name)
            ->values();

        $paid = Expense::where('month', $v['month'])->where('type', 'salary')
            ->whereIn('user_id', $staff->pluck('id'))->get()->keyBy('user_id');

        $officeId = $actor->role === 'super_admin' ? ($v['office_id'] ?? null) : $actor->office_id;
        $safe     = $officeId ? OfficeSafe::where('office_id', $officeId)->first() : null;

        return response()->json([
            'status' => 'success',
            'month'  => $v['month'],
            'safe'   => $this->safePayload($safe),
            'data'   => $staff->map(function ($u) use ($paid) {
                $e = $paid->get($u->id);
                return [
                    'id'          => $u->id,
                    'name'        => $u->name,
                    'role'        => $u->role,
                    'phone'       => $u->phone,
                    'office_id'   => $u->office_id,
                    'office_name' => $u->office?->name,
                    'salary_usd'  => (float) $u->salary_usd,
                    'salary_syp'  => (float) $u->salary_syp,
                    'paid'        => (bool) $e,
                    'expense_id'  => $e?->id,
                    'paid_date'   => $e?->expense_date?->format('Y-m-d'),
                ];
            }),
        ]);
    }

    /** POST /salaries/pay-one  body: { user_id, month } — صرف راتب موظف واحد */
    public function payOne(Request $request)
    {
        $v = $request->validate([
            'user_id'   => 'required|integer|exists:users,id',
            'month'     => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'office_id' => 'nullable|exists:offices,id',
        ]);

        $u = $this->staffQuery($request)->where('id', $v['user_id'])->first();
        if (!$u) {
            return response()->json(['message' => 'لا يمكنك صرف راتب هذا الموظف (خارج مكتبك أو غير فعّال)'], 403);
        }
        if ((float) $u->salary_usd <= 0 && (float) $u->salary_syp <= 0) {
            return response()->json(['message' => 'لم يُحدد راتب لهذا الموظف بعد'], 422);
        }

        try {
            $safe = DB::transaction(function () use ($u, $v) {
                // القفل أولاً ليتسلسل الصرف المتزامن على نفس المكتب، ثم فحص التكرار
                $this->lockSafe($u->office_id);

                if ($this->salaryPaid($u->id, $v['month'])) {
                    throw new \DomainException('تم صرف راتب هذا الموظف لهذا الشهر مسبقاً');
                }

                $this->paySalaryRecord($u, $v['month']);
                return OfficeSafe::where('office_id', $u->office_id)->first();
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'status'  => 'success',
            'message' => "تم صرف راتب {$u->name} وخصمه من الخزنة الأساسية",
            'safe'    => $this->safePayload($safe),
        ]);
    }

    /**
     * POST /salaries/pay   body: { month, user_ids?[], office_id? }
     * صرف رواتب الكل: كل شيء أو لا شيء (إن لم يكفِ الرصيد لا يُصرف أي راتب).
     */
    public function paySalaries(Request $request)
    {
        $v = $request->validate([
            'month'      => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'user_ids'   => 'nullable|array',
            'user_ids.*' => 'integer|exists:users,id',
            'office_id'  => 'nullable|exists:offices,id',
        ]);

        $users = $this->staffQuery($request)
            ->where(fn ($q) => $q->where('salary_usd', '>', 0)->orWhere('salary_syp', '>', 0));
        if (!empty($v['user_ids'])) $users->whereIn('id', $v['user_ids']);

        $byOffice = $users->get()->groupBy('office_id');

        $paid = 0; $skipped = 0; $lastSafe = null;

        try {
            DB::transaction(function () use ($byOffice, $v, &$paid, &$skipped, &$lastSafe) {
                foreach ($byOffice as $officeId => $group) {
                    $safe = $this->lockSafe((int) $officeId);

                    $pending = $group->filter(fn ($u) => !$this->salaryPaid($u->id, $v['month']));
                    $skipped += $group->count() - $pending->count();
                    if ($pending->isEmpty()) { $lastSafe = $safe; continue; }

                    $this->assertCovers($safe, (float) $pending->sum('salary_usd'), (float) $pending->sum('salary_syp'));

                    foreach ($pending as $u) {
                        $this->paySalaryRecord($u, $v['month']);
                        $paid++;
                    }
                    $lastSafe = OfficeSafe::where('office_id', $officeId)->first();
                }
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $msg = $paid
            ? "تم صرف {$paid} راتب وخصمها من الخزنة الأساسية" . ($skipped ? " (تخطّي {$skipped} مصروف مسبقاً)" : '')
            : 'لا توجد رواتب للصرف (جميعها مصروفة أو لم تُحدد)';

        return response()->json([
            'status'  => 'success',
            'message' => $msg,
            'paid'    => $paid,
            'skipped' => $skipped,
            'safe'    => $this->safePayload($lastSafe),
        ]);
    }

    /** GET /expenses/monthly-report?month=YYYY-MM */
    public function monthlyReport(Request $request)
    {
        $v = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/']]);

        $rows = $this->scoped($request)->where('month', $v['month'])
            ->orderBy('expense_date')->get();

        $byCategory = $rows->groupBy('category')->map(fn ($g, $cat) => [
            'category'   => $cat,
            'count'      => $g->count(),
            'amount_usd' => round($g->sum('amount_usd'), 2),
            'amount_syp' => round($g->sum('amount_syp'), 2),
        ])->values();

        return response()->json([
            'status'      => 'success',
            'month'       => $v['month'],
            'totals'      => $this->totals($rows),
            'by_category' => $byCategory,
            'data'        => $rows,
        ]);
    }
}
