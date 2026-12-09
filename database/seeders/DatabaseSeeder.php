<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * 必要なダミーデータを順番に登録する。
     */
    public function run(): void
    {
        $this->call([
            UserSeeder::class,
            AttendanceRecordSeeder::class,
            ApplicationSeeder::class,
        ]);
    }
}
