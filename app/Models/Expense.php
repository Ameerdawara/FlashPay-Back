<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    protected $fillable = [
        'office_id', 'type', 'category', 'title', 'amount_usd', 'amount_syp',
        'user_id', 'expense_date', 'month', 'notes', 'deducted', 'created_by',
    ];

    protected $casts = [
        'amount_usd'   => 'float',
        'amount_syp'   => 'float',
        'deducted'     => 'boolean',
        'expense_date' => 'date:Y-m-d',
    ];

    public function office()   { return $this->belongsTo(Office::class); }
    public function employee() { return $this->belongsTo(User::class, 'user_id'); }
    public function creator()  { return $this->belongsTo(User::class, 'created_by'); }
}
