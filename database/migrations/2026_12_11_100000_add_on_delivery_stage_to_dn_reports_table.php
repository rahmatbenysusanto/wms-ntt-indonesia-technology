<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dn_reports', function (Blueprint $table) {
            $table->foreignId('on_delivery_by')->nullable()->after('handed_to_movers_pic')->constrained('users')->nullOnDelete();
            $table->dateTime('on_delivery_at')->nullable()->after('on_delivery_by');
            $table->string('on_delivery_pic')->nullable()->after('on_delivery_at');
            $table->enum('status', ['released', 'handed_to_movers', 'on_delivery', 'signed', 'returned', 'received_by_client'])
                ->default('released')->change();
        });
    }

    public function down(): void
    {
        Schema::table('dn_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('on_delivery_by');
            $table->dropColumn(['on_delivery_at', 'on_delivery_pic']);
            $table->enum('status', ['released', 'handed_to_movers', 'signed', 'returned', 'received_by_client'])
                ->default('released')->change();
        });
    }
};
