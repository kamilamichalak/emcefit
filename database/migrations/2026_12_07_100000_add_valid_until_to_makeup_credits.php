<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('makeup_credits', function (Blueprint $table) {
            // odrobienie za zajęcia odwołane przez studio (od stycznia 2027): ważne do tej daty,
            // także w kolejnym miesiącu; puste = stara zasada (miesiąc zajęć)
            $table->date('valid_until')->nullable()->after('expires_end_of_month');
        });
    }

    public function down(): void
    {
        Schema::table('makeup_credits', function (Blueprint $table) {
            $table->dropColumn('valid_until');
        });
    }
};
