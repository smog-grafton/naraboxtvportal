<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

class DatabaseUnavailableResponseTest extends TestCase
{
    public function test_api_database_connection_failure_returns_a_retryable_service_response(): void
    {
        Route::get('/api/database-unavailable-test', function (): void {
            throw new QueryException('mysql', 'select 1', [], new PDOException('Operation not permitted', 2002));
        });

        $this->getJson('/api/database-unavailable-test')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'DATABASE_UNAVAILABLE')
            ->assertJsonPath('retryable', true)
            ->assertHeader('Retry-After', '5');
    }
}
