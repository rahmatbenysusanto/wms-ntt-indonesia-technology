<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['Packing List', 'Storage Inventory'] as $name) {
            if (!DB::table('menu')->where('name', $name)->exists()) {
                DB::table('menu')->insert([
                    'name' => $name,
                    'type' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // Packing List used to be gated by the Order List menu; keep existing access.
        $orderList = DB::table('menu')->where('name', 'Order List')->value('id');
        $packingList = DB::table('menu')->where('name', 'Packing List')->value('id');

        if ($orderList && $packingList) {
            DB::table('user_has_menu')
                ->where('menu_id', $orderList)
                ->pluck('user_id')
                ->each(fn ($userId) => DB::table('user_has_menu')->insertOrIgnore([
                    'user_id' => $userId,
                    'menu_id' => $packingList,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
        }
    }

    public function down(): void
    {
        DB::table('menu')->whereIn('name', ['Packing List', 'Storage Inventory'])->delete();
    }
};
