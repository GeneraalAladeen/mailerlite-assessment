<?php

namespace Tests\Feature;

use App\Jobs\SyncOrdersJob;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SyncOrdersCommandTest extends TestCase
{
    public function test_command_dispatches_sync_orders_job(): void
    {
        Queue::fake();

        $this->artisan('orders:sync');

        Queue::assertPushed(SyncOrdersJob::class);
    }

    public function test_command_dispatches_exactly_one_job(): void
    {
        Queue::fake();

        $this->artisan('orders:sync');

        Queue::assertPushed(SyncOrdersJob::class, 1);
    }

    public function test_command_outputs_success_message(): void
    {
        Queue::fake();

        $this->artisan('orders:sync')
            ->expectsOutput('Order sync job dispatched successfully.')
            ->assertExitCode(0);
    }

    public function test_command_exits_with_success_code(): void
    {
        Queue::fake();

        $this->artisan('orders:sync')->assertSuccessful();
    }
}
