<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * 修正申請された休憩を保存するテーブルを作成する。
     */
    public function up(): void
    {
        Schema::create('proposal_breaks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')
                ->constrained('applications')
                ->cascadeOnDelete();
            $table->time('break_in');
            $table->time('break_out');
            $table->timestamps();
        });
    }

    /**
     * 申請された休憩テーブルを削除する。
     */
    public function down(): void
    {
        Schema::dropIfExists('proposal_breaks');
    }
};
