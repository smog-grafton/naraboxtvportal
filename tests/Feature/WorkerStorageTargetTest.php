<?php

namespace Tests\Feature;

use App\Models\ManagedStorageTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkerStorageTargetTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_authenticated_worker_can_load_a_managed_target(): void
    {
        config(['services.worker_api_token' => 'worker-test-token']);
        ManagedStorageTarget::query()->create([
            'key' => 'future_r2',
            'label' => 'Future R2 archive',
            'provider' => 'cloudflare_r2',
            'endpoint' => 'https://account.r2.cloudflarestorage.com',
            'region' => 'auto',
            'bucket' => 'archive',
            'public_url' => 'https://archive.example.test',
            'access_key' => 'test-key',
            'secret_key' => 'test-secret',
        ]);

        $this->getJson('/api/v1/worker/storage-targets/future_r2')
            ->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer worker-test-token')
            ->getJson('/api/v1/worker/storage-targets/future_r2')
            ->assertOk()
            ->assertJsonPath('target.key', 'future_r2')
            ->assertJsonStructure(['target' => ['access_key_id', 'secret_access_key']]);

        $this->withHeader('Authorization', 'Bearer worker-test-token')
            ->getJson('/api/v1/worker/storage-targets')
            ->assertOk()
            ->assertJsonPath('targets.0.key', 'future_r2');
    }
}
