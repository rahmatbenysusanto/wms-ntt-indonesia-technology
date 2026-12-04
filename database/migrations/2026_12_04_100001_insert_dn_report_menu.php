<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (!DB::table('menu')->where('name', 'DN Report')->exists()) {
            DB::table('menu')->insert([
                'name' => 'DN Report',
                'type' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menu')->where('name', 'DN Report')->delete();
    }
};
