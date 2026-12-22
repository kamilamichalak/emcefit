<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gift_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_schedule_id')->unique()->constrained('class_schedule')->cascadeOnDelete();
            $table->unsignedSmallInteger('total');
            $table->timestamps();
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->foreignId('gift_offer_id')->nullable()->after('entries_remaining')->constrained('gift_offers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('gift_offer_id');
        });
        Schema::dropIfExists('gift_offers');
    }
};
