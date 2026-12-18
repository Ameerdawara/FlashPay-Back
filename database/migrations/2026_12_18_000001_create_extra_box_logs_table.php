<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extra_box_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extra_box_id')->constrained('extra_boxes')->cascadeOnDelete();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('action_type', 20);            // on = عليه | for = له | settle = تسديد
            $table->string('currency', 20);
            $table->decimal('amount', 18, 4);
            $table->decimal('balance_after', 18, 4)->default(0); // رصيد الصندوق بهذه العملة بعد العملية
            $table->string('note', 500)->nullable();
            $table->string('safe_effect', 255)->nullable();      // أثر العملية على الخزنة المرتبطة
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->timestamps();

            $table->index(['extra_box_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extra_box_logs');
    }
};
