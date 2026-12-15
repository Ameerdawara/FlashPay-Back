<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExtraBoxBalance extends Model
{
    protected $fillable = ['extra_box_id', 'currency', 'amount'];

    protected $casts = [
        'amount' => 'float',
    ];

    public function box()
    {
        return $this->belongsTo(ExtraBox::class, 'extra_box_id');
    }
}
