<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SalaryController extends Controller
{
    /**
     * PUT /users/{id}/salary   (super_admin, admin)
     * body: { salary_usd?, salary_syp? }
     */
    public function update(Request $request, $id)
    {
        $actor  = Auth::user();
        $target = User::findOrFail($id);

        $validated = $request->validate([
            'salary_usd' => 'nullable|numeric|min:0',
            'salary_syp' => 'nullable|numeric|min:0',
        ]);

        if ($actor->role === 'super_admin') {
            $allowed = ['admin', 'cashier', 'accountant'];
            if (!in_array($target->role, $allowed)) {
                return response()->json(['message' => 'لا يمكن تحديد راتب لهذا الدور'], 422);
            }
        } else { // admin
            if (!in_array($target->role, ['cashier', 'accountant'])
                || !$actor->office_id
                || $target->office_id !== $actor->office_id) {
                return response()->json(['message' => 'يمكنك تحديد رواتب الكاشير والمحاسب في مكتبك فقط'], 403);
            }
        }

        $target->forceFill([
            'salary_usd' => (float) ($validated['salary_usd'] ?? 0),
            'salary_syp' => (float) ($validated['salary_syp'] ?? 0),
        ])->save();

        return response()->json([
            'status'  => 'success',
            'message' => 'تم تحديث الراتب بنجاح',
            'data'    => [
                'id'         => $target->id,
                'salary_usd' => (float) $target->salary_usd,
                'salary_syp' => (float) $target->salary_syp,
            ],
        ]);
    }
}