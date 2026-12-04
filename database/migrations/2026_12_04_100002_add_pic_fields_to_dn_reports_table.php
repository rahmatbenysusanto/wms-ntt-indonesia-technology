<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dn_reports', function (Blueprint $table) {
            $table->string('handed_to_movers_pic')->nullable()->after('handed_to_movers_at');
            $table->string('received_by_name')->nullable()->after('returned_at');
        });
    }

    public function down(): void
    {
        Schema::table('dn_reports', function (Blueprint $table) {
            $table->dropColumn(['handed_to_movers_pic', 'received_by_name']);
        });
    }
};
