<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * 勤怠の修正申請を保存するテーブルを作成する。
     */
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attendance_record_id')
                ->constrained('attendance_records')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->date('new_date');
            $table->time('new_clock_in');
            $table->time('new_clock_out');
            $table->string('comment', 255);
            $table->string('approval_status', 20)->default('承認待ち');
            $table->timestamp('application_date');
            $table->timestamps();
        });
    }

    /**
     * 修正申請テーブルを削除する。
     */
    public function down(): void
    {
        Schema::dropIfExists('applications');
    }
};
