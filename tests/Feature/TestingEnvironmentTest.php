<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TestingEnvironmentTest extends TestCase
{
    /**
     * テスト専用の環境とデータベースを使用していることを確認する。
     */
    public function test_it_uses_the_testing_database(): void
    {
        $this->assertSame('testing', app()->environment());

        $connection = config('database.default');

        $this->assertSame('mysql', $connection);

        $this->assertSame(
            'testing',
            config("database.connections.{$connection}.database")
        );

        $database = DB::connection($connection)
            ->selectOne('SELECT DATABASE() AS database_name');

        $this->assertSame('testing', $database->database_name);
    }
}
