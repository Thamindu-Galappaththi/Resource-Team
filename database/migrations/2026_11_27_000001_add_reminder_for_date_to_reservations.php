<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->date('reminder_for_date')->nullable()->after('status');
        });

        Schema::table('canteen_reservations', function (Blueprint $table) {
            $table->date('reminder_for_date')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('reminder_for_date');
        });

        Schema::table('canteen_reservations', function (Blueprint $table) {
            $table->dropColumn('reminder_for_date');
        });
    }
};
