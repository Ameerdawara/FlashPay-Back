<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('salary_usd', 15, 2)->default(0);
            $table->decimal('salary_syp', 18, 2)->default(0);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('office_id')->constrained('offices')->cascadeOnDelete();
            $table->string('type', 10)->default('other');      // salary | other
            $table->string('category', 30)->default('other');
            $table->string('title');
            $table->decimal('amount_usd', 15, 2)->default(0);
            $table->decimal('amount_syp', 18, 2)->default(0);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // الموظف (للرواتب)
            $table->date('expense_date');
            $table->string('month', 7)->index();               // YYYY-MM
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'month', 'type']);      // راتب واحد للموظف في الشهر
            $table->index(['office_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['salary_usd', 'salary_syp']);
        });
    }
};