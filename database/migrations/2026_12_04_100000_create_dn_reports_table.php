<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dn_reports', function (Blueprint $table) {
            $table->id();
            $table->string('no_sttb')->nullable();
            $table->string('no_bp')->nullable();
            $table->string('no_dn')->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customer')->onDelete('set null');
            $table->string('city')->nullable();
            $table->enum('status', ['released', 'handed_to_movers', 'signed', 'returned'])->default('released');
            $table->foreignId('released_by')->nullable()->constrained('users')->onDelete('set null');
            $table->dateTime('released_at')->nullable();
            $table->foreignId('handed_to_movers_by')->nullable()->constrained('users')->onDelete('set null');
            $table->dateTime('handed_to_movers_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->dateTime('signed_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->onDelete('set null');
            $table->dateTime('returned_at')->nullable();
            $table->string('scan_file')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->constrained('users')->onDelete('cascade');
            $table->foreignId('updated_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();
            $table->index('status');
            $table->index('customer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dn_reports');
    }
};
