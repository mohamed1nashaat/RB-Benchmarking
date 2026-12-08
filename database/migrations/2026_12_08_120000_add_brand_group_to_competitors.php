<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** null = main competitor (report cards); 'own' = one of the client's own brands; 'peer' and 'destination' get their own report section. */
    public function up(): void
    {
        Schema::table('competitors', function (Blueprint $table) {
            $table->string('brand_group', 20)->nullable()->after('aliases');
        });
    }

    public function down(): void
    {
        Schema::table('competitors', function (Blueprint $table) {
            $table->dropColumn('brand_group');
        });
    }
};
