<?php

namespace App\Http\Controllers;

use App\Models\Expense;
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

    /** POST /expenses */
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
            'created_by'   => $user->id,
        ]);

        return response()->json(['status' => 'success', 'message' => 'تمت إضافة المصروف', 'data' => $expense], 201);
    }

    /** DELETE /expenses/{id} */
    public function destroy($id)
    {
        $user    = Auth::user();
        $expense = Expense::findOrFail($id);

        if ($user->role !== 'super_admin' && $expense->office_id !== $user->office_id) {
            return response()->json(['message' => 'غير مصرح'], 403);
        }
        // المحاسب لا يحذف سجلات الرواتب
        if ($expense->type === 'salary' && $user->role === 'accountant') {
            return response()->json(['message' => 'حذف الرواتب للمدير فقط'], 403);
        }

        $expense->delete();
        return response()->json(['status' => 'success', 'message' => 'تم الحذف']);
    }

    /**
     * POST /salaries/pay
     * body: { month: YYYY-MM, user_ids?: [], office_id? (للسوبر) }
     * ينشئ سجل مصروف (type=salary) لكل موظف راتبه > 0 ولم يُصرف له هذا الشهر.
     */
    public function paySalaries(Request $request)
    {
        $actor = Auth::user();

        $v = $request->validate([
            'month'      => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'user_ids'   => 'nullable|array',
            'user_ids.*' => 'integer|exists:users,id',
            'office_id'  => 'nullable|exists:offices,id',
        ]);

        $users = User::whereIn('role', ['admin', 'cashier', 'accountant'])
            ->whereNotNull('office_id')
            ->where('is_active', 1)
            ->where(fn ($q) => $q->where('salary_usd', '>', 0)->orWhere('salary_syp', '>', 0));

        if ($actor->role === 'super_admin') {
            if (!empty($v['office_id'])) $users->where('office_id', $v['office_id']);
        } else {
            $users->where('office_id', $actor->office_id);
            if ($actor->role === 'admin') {
                $users->whereIn('role', ['cashier', 'accountant']);
            }
        }
        if (!empty($v['user_ids'])) $users->whereIn('id', $v['user_ids']);

        $paid = 0; $skipped = 0;

        DB::transaction(function () use ($users, $v, $actor, &$paid, &$skipped) {
            foreach ($users->get() as $u) {
                $exists = Expense::where('user_id', $u->id)
                    ->where('month', $v['month'])->where('type', 'salary')->exists();
                if ($exists) { $skipped++; continue; }

                Expense::create([
                    'office_id'    => $u->office_id,
                    'type'         => 'salary',
                    'category'     => 'salary',
                    'title'        => 'راتب ' . $u->name,
                    'amount_usd'   => $u->salary_usd,
                    'amount_syp'   => $u->salary_syp,
                    'user_id'      => $u->id,
                    'expense_date' => $v['month'] . '-' . now()->format('d') > $v['month'] . '-28'
                                        ? $v['month'] . '-28' : $v['month'] . '-' . now()->format('d'),
                    'month'        => $v['month'],
                    'created_by'   => $actor->id,
                ]);
                $paid++;
            }
        });

        return response()->json([
            'status'  => 'success',
            'message' => "تم صرف {$paid} راتب" . ($skipped ? " (تخطّي {$skipped} مصروف مسبقاً)" : ''),
            'paid'    => $paid,
            'skipped' => $skipped,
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