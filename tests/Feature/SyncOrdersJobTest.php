<?php

namespace Tests\Feature;

use App\Jobs\ProcessOrdersChunkJob;
use App\Jobs\SyncOrdersJob;
use App\Models\SyncProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SyncOrdersJobTest extends TestCase
{
    use RefreshDatabase;

    private string $apiUrl = 'https://api.test/orders';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.orders_api.base_url' => $this->apiUrl]);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function sampleOrder(string $orderId = 'order-1', string $id = '1'): array
    {
        return [
            'createdAt' => 1756892447,
            'currency'  => 'USD',
            'items'     => [
                ['sku' => 'sku-1', 'name' => 'Item A', 'price' => '10.00', 'quantity' => '1'],
            ],
            'customer'  => [
                'name'  => 'Jane Doe',
                'email' => 'jane@example.com',
                'city'  => 'New York',
                'phone' => '555-0100',
            ],
            'orderId' => $orderId,
            'id'      => $id,
        ];
    }

    private function fakeTwoPages(): void
    {
        Http::fake([
            $this->apiUrl . '*' => Http::sequence()
                ->push([$this->sampleOrder('order-1', '1'), $this->sampleOrder('order-2', '2')], 200)
                ->push([$this->sampleOrder('order-3', '3')], 200)
                ->push([], 200), // empty page stops pagination
        ]);
    }

    private function fakeSinglePage(): void
    {
        Http::fake([
            $this->apiUrl . '*' => Http::sequence()
                ->push([$this->sampleOrder('order-1', '1')], 200)
                ->push([], 200),
        ]);
    }

    private function fakeEmptyApi(): void
    {
        Http::fake([
            $this->apiUrl . '*' => Http::response([], 200),
        ]);
    }

    // -------------------------------------------------------------------------
    // Pagination & chunk dispatch
    // -------------------------------------------------------------------------

    public function test_dispatches_one_chunk_job_per_page(): void
    {
        Queue::fake();
        $this->fakeTwoPages();

        (new SyncOrdersJob())->handle();

        Queue::assertPushed(ProcessOrdersChunkJob::class, 2);
    }

    public function test_chunk_jobs_carry_correct_page_numbers(): void
    {
        Queue::fake();
        $this->fakeTwoPages();

        (new SyncOrdersJob())->handle();

        Queue::assertPushed(ProcessOrdersChunkJob::class, function (ProcessOrdersChunkJob $job) {
            return $job->pageNumber === 1;
        });
        Queue::assertPushed(ProcessOrdersChunkJob::class, function (ProcessOrdersChunkJob $job) {
            return $job->pageNumber === 2;
        });
    }

    public function test_chunk_jobs_carry_fetched_page_data(): void
    {
        Queue::fake();
        $this->fakeSinglePage();

        (new SyncOrdersJob())->handle();

        Queue::assertPushed(ProcessOrdersChunkJob::class, function (ProcessOrdersChunkJob $job) {
            return count($job->pageData) === 1
                && $job->pageData[0]['orderId'] === 'order-1';
        });
    }

    // -------------------------------------------------------------------------
    // SyncProgress creation
    // -------------------------------------------------------------------------

    public function test_creates_sync_progress_record(): void
    {
        Queue::fake();
        $this->fakeTwoPages();

        (new SyncOrdersJob())->handle();

        $this->assertDatabaseCount('sync_progress', 1);
    }

    public function test_sync_progress_has_running_status(): void
    {
        Queue::fake();
        $this->fakeSinglePage();

        (new SyncOrdersJob())->handle();

        $this->assertDatabaseHas('sync_progress', ['status' => 'running']);
    }

    public function test_sync_progress_total_records_equals_sum_of_all_pages(): void
    {
        Queue::fake();
        $this->fakeTwoPages(); // page 1 = 2 orders, page 2 = 1 order

        (new SyncOrdersJob())->handle();

        $this->assertDatabaseHas('sync_progress', ['total_records' => 3]);
    }

    public function test_sync_progress_total_pages_is_correct(): void
    {
        Queue::fake();
        $this->fakeTwoPages();

        (new SyncOrdersJob())->handle();

        $this->assertDatabaseHas('sync_progress', ['total_pages' => 2]);
    }

    public function test_sync_progress_started_at_is_set(): void
    {
        Queue::fake();
        $this->fakeSinglePage();

        (new SyncOrdersJob())->handle();

        $this->assertNotNull(SyncProgress::first()->started_at);
    }

    public function test_chunk_jobs_reference_the_created_sync_progress(): void
    {
        Queue::fake();
        $this->fakeSinglePage();

        (new SyncOrdersJob())->handle();

        $progressId = SyncProgress::first()->id;

        Queue::assertPushed(ProcessOrdersChunkJob::class, function (ProcessOrdersChunkJob $job) use ($progressId) {
            return $job->syncProgressId === $progressId;
        });
    }

    // -------------------------------------------------------------------------
    // Empty API — no orders
    // -------------------------------------------------------------------------

    public function test_does_not_create_sync_progress_when_api_returns_no_orders(): void
    {
        Queue::fake();
        $this->fakeEmptyApi();

        (new SyncOrdersJob())->handle();

        $this->assertDatabaseCount('sync_progress', 0);
    }

    public function test_does_not_dispatch_chunk_jobs_when_api_returns_no_orders(): void
    {
        Queue::fake();
        $this->fakeEmptyApi();

        (new SyncOrdersJob())->handle();

        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // HTTP errors
    // -------------------------------------------------------------------------

    public function test_throws_exception_on_api_http_error(): void
    {
        Queue::fake();
        Http::fake([
            $this->apiUrl . '*' => Http::response([], 500),
        ]);

        $this->expectException(\Illuminate\Http\Client\RequestException::class);

        (new SyncOrdersJob())->handle();
    }

    // -------------------------------------------------------------------------
    // Job configuration
    // -------------------------------------------------------------------------

    public function test_job_has_three_tries(): void
    {
        $job = new SyncOrdersJob();

        $this->assertSame(3, $job->tries);
    }

    public function test_job_has_sixty_second_backoff(): void
    {
        $job = new SyncOrdersJob();

        $this->assertSame(60, $job->backoff);
    }

    // -------------------------------------------------------------------------
    // failed()
    // -------------------------------------------------------------------------

    public function test_failed_logs_error_message(): void
    {
        Log::spy();

        $job = new SyncOrdersJob();
        $job->failed(new \Exception('API is down'));

        Log::shouldHaveReceived('error')
            ->once()
            ->with('SyncOrdersJob permanently failed.', \Mockery::on(fn ($ctx) => $ctx['error'] === 'API is down'));
    }
}
