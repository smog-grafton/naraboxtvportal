<?php

namespace Tests\Feature;

use App\Jobs\SendTemplatedEmailJob;
use App\Models\EmailTemplate;
use App\Services\CommunicationService;
use App\Services\EmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CommunicationQueueRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_transactional_email_is_logged_and_dispatched_to_its_dedicated_queue(): void
    {
        Queue::fake();
        EmailTemplate::create([
            'name' => 'welcome',
            'subject' => 'Welcome {{user_name}}',
            'body' => 'Hello {{user_name}}',
            'variables' => ['user_name' => 'Name'],
            'is_active' => true,
        ]);

        $log = app(CommunicationService::class)->queueTemplatedEmail(
            to: 'creator@example.test',
            templateName: 'welcome',
            data: ['user_name' => 'Creator'],
        );

        $this->assertSame('pending', $log->status);
        $this->assertDatabaseHas('communication_logs', [
            'id' => $log->id,
            'recipient' => 'creator@example.test',
            'template_name' => 'welcome',
        ]);
        Queue::assertPushed(SendTemplatedEmailJob::class, function (SendTemplatedEmailJob $job) use ($log): bool {
            return $job->logId === $log->id
                && $job->queue === config('queue.priorities.communications')
                && $job->connection === config('queue.priorities.connections.communications');
        });
    }

    public function test_a_synchronous_template_failure_is_recorded_in_the_delivery_ledger(): void
    {
        $this->assertFalse(EmailService::send('creator@example.test', 'missing_template'));

        $this->assertDatabaseHas('communication_logs', [
            'recipient' => 'creator@example.test',
            'template_name' => 'missing_template',
            'status' => 'failed',
        ]);
    }
}
