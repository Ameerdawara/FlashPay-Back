<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // يسمح بالقيمتين الجديدتين deposit / withdraw بجانب buy / sell
    // (آمن سواء كان العمود enum أو varchar؛ البيانات القديمة لا تتأثر)
    public function up(): void
    {
        DB::statement("ALTER TABLE electronic_safe_logs MODIFY action_type VARCHAR(20) NOT NULL");
    }

    public function down(): void
    {
        // لا نعيده enum حتى لا نفقد صفوف deposit/withdraw
    }
};
