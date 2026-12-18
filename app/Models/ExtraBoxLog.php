<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExtraBoxLog extends Model
{
    protected $fillable = [
        'extra_box_id', 'office_id', 'action_type', 'currency', 'amount',
        'balance_after', 'note', 'safe_effect', 'performed_by',
    ];

    protected $casts = [
        'amount'        => 'float',
        'balance_after' => 'float',
    ];

    public function box()
    {
        return $this->belongsTo(ExtraBox::class, 'extra_box_id');
    }
}
