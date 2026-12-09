<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dn_reports', function (Blueprint $table) {
            $table->string('signed_pic')->nullable()->after('signed_at');
            $table->foreignId('received_by_client_by')->nullable()->after('returned_at')->constrained('users')->nullOnDelete();
            $table->dateTime('received_by_client_at')->nullable()->after('received_by_client_by');
            $table->string('received_by_client_pic')->nullable()->after('received_by_client_at');
            $table->enum('status', ['released', 'handed_to_movers', 'signed', 'returned', 'received_by_client'])
                ->default('released')->change();
        });
    }

    public function down(): void
    {
        Schema::table('dn_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('received_by_client_by');
            $table->dropColumn(['signed_pic', 'received_by_client_at', 'received_by_client_pic']);
            $table->enum('status', ['released', 'handed_to_movers', 'signed', 'returned'])
                ->default('released')->change();
        });
    }
};
