<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * 休憩情報を保存するテーブルを作成する。
     */
    public function up(): void
    {
        Schema::create('breaks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attendance_record_id')
                ->constrained('attendance_records')
                ->cascadeOnDelete();
            $table->time('break_in');
            $table->time('break_out')->nullable();
            $table->timestamps();
        });
    }

    /**
     * 休憩テーブルを削除する。
     */
    public function down(): void
    {
        Schema::dropIfExists('breaks');
    }
};