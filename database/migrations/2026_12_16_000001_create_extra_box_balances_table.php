<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extra_box_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extra_box_id')->constrained('extra_boxes')->cascadeOnDelete();
            $table->string('currency', 20);
            $table->decimal('amount', 18, 4)->default(0);
            $table->timestamps();

            // صف واحد لكل (صندوق + عملة)
            $table->unique(['extra_box_id', 'currency']);
        });

        // نقل أرصدة الصناديق الحالية (عملة واحدة) إلى الجدول الجديد
        // الأعمدة القديمة (amount, currency) في extra_boxes تبقى كما هي ولا تُستخدم بعد الآن
        foreach (DB::table('extra_boxes')->get() as $box) {
            DB::table('extra_box_balances')->insert([
                'extra_box_id' => $box->id,
                'currency'     => $box->currency ?: 'USD',
                'amount'       => $box->amount ?? 0,
                'created_at'   => now(),
                'updated_at'   => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('extra_box_balances');
    }
};
