<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            // true = تم خصم المبلغ من خزنة المكتب الأساسية (السجلات القديمة تبقى false ولا يُسترجع مبلغها عند الحذف)
            $table->boolean('deducted')->default(false)->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('deducted');
        });
    }
};
