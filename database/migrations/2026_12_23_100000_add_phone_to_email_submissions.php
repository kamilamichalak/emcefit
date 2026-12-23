<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Strona „Dołącz” (23.12.2026): nowa klientka podaje też telefon — trafia do jej kartoteki. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_submissions', function (Blueprint $table) {
            $table->string('phone', 30)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('email_submissions', function (Blueprint $table) {
            $table->dropColumn('phone');
        });
    }
};
