<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Warianty zajęć (np. TBC: małe piłki, hantle…) — Majka ustala je na konkretny dzień (Kamila 8.12.2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_variants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->boolean('hidden')->default(false);
            $table->timestamps();
        });

        Schema::table('class_types', function (Blueprint $table) {
            // tylko typy z wariantami pokazują wybór wariantu w Harmonogramie
            $table->boolean('has_variants')->default(false)->after('default_capacity');
        });

        Schema::table('class_schedule', function (Blueprint $table) {
            $table->foreignId('class_variant_id')->nullable()->after('cancellation_reason')->constrained('class_variants')->nullOnDelete();
        });

        // start: TBC i TBC Max + lista z plakatu „TBC — grafik zajęć, grudzień”
        DB::table('class_types')->where('name', 'like', 'TBC%')->update(['has_variants' => true]);
        $now = now();
        foreach (['Małe piłki', 'Duże piłki', 'Obwód', 'Ciężar ciała', 'Mini bandy', 'Power bandy', 'Hantle', 'Krzesła'] as $name) {
            DB::table('class_variants')->insert(['name' => $name, 'hidden' => false, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::table('class_schedule', fn (Blueprint $table) => $table->dropConstrainedForeignId('class_variant_id'));
        Schema::table('class_types', fn (Blueprint $table) => $table->dropColumn('has_variants'));
        Schema::dropIfExists('class_variants');
    }
};
