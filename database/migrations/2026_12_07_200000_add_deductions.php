<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Odliczenia za zajęcia odwołane przez studio (od 2027, ustalone z Majką 7.12.2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_schedule', function (Blueprint $table) {
            // święto — za odwołanie tylko odrobienie, nigdy odliczenie
            $table->boolean('holiday')->default(false)->after('cancellation_reason');
        });

        Schema::table('makeup_credits', function (Blueprint $table) {
            // kwota odliczenia, jeśli to odwołanie się do niego kwalifikuje (mniej niż 4 pełne tygodnie)
            $table->decimal('deduction_amount', 8, 2)->nullable()->after('valid_until');
            // kiedy odrobienie zamieniono na odliczenie (klik klientki albo po 30 dniach)
            $table->timestamp('deducted_at')->nullable()->after('deduction_amount');
            // karnet, w którym odliczenie odjęto od ceny
            $table->foreignId('deduction_membership_id')->nullable()->after('deducted_at')->constrained('memberships')->nullOnDelete();
            // studio oddało pieniądze (klientka się nie zapisała)
            $table->timestamp('refunded_at')->nullable()->after('deduction_membership_id');
        });
    }

    public function down(): void
    {
        Schema::table('makeup_credits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deduction_membership_id');
            $table->dropColumn(['deduction_amount', 'deducted_at', 'refunded_at']);
        });

        Schema::table('class_schedule', function (Blueprint $table) {
            $table->dropColumn('holiday');
        });
    }
};
