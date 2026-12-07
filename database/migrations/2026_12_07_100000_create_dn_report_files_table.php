<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dn_report_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dn_report_id')->constrained('dn_reports')->cascadeOnDelete();
            $table->string('no_dn')->nullable();
            $table->string('scan_file')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Existing single scan becomes the first row of the new table.
        DB::table('dn_reports')
            ->whereNotNull('scan_file')
            ->get()
            ->each(function ($report) {
                DB::table('dn_report_files')->insert([
                    'dn_report_id' => $report->id,
                    'no_dn' => $report->no_dn,
                    'scan_file' => $report->scan_file,
                    'created_by' => $report->created_by,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('dn_report_files');
    }
};
