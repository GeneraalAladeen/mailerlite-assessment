<?php

namespace Tests\Feature;

use App\Jobs\ProcessOrdersChunkJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SyncProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ProcessOrdersChunkJobTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function sampleOrder(string $orderId = 'order-abc', string $id = '1'): array
    {
        return [
            'createdAt' => 1756892447,
            'currency'  => 'USD',
            'items'     => [
                ['sku' => 'sku-1', 'name' => 'Salad', 'price' => '437.79', 'quantity' => '52611'],
                ['sku' => 'sku-2', 'name' => 'Shirt', 'price' => '270.59', 'quantity' => '906'],
            ],
            'customer' => [
                'name'  => 'Candace Cole',
                'email' => 'candace@example.com',
                'city'  => 'Springfield',
                'phone' => '555-0199',
            ],
            'orderId' => $orderId,
            'id'      => $id,
        ];
    }

    private function makeProgress(array $attrs = []): SyncProgress
    {
        return SyncProgress::create(array_merge([
            'status'        => 'running',
            'total_records' => 1,
            'synced_count'  => 0,
            'total_pages'   => 1,
            'started_at'    => now(),
        ], $attrs));
    }

    private function runJob(SyncProgress $progress, array $pageData, int $page = 1): void
    {
        (new ProcessOrdersChunkJob($progress->id, $page, $pageData))->handle(
            new \App\Mappers\OrderMapper()
        );
    }

    // -------------------------------------------------------------------------
    // Order upsert
    // -------------------------------------------------------------------------

    public function test_inserts_orders_into_database(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $this->assertDatabaseHas('orders', ['order_id' => 'order-abc']);
    }

    public function test_inserts_all_orders_in_a_chunk(): void
    {
        $progress = $this->makeProgress(['total_records' => 2]);

        $this->runJob($progress, [
            $this->sampleOrder('order-1', '1'),
            $this->sampleOrder('order-2', '2'),
        ]);

        $this->assertDatabaseCount('orders', 2);
    }

    public function test_maps_order_fields_correctly_to_database(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $this->assertDatabaseHas('orders', [
            'order_id'       => 'order-abc',
            'currency'       => 'USD',
            'customer_name'  => 'Candace Cole',
            'customer_email' => 'candace@example.com',
            'customer_city'  => 'Springfield',
            'customer_phone' => '555-0199',
        ]);
    }

    public function test_updates_existing_order_on_duplicate_order_id(): void
    {
        $progress = $this->makeProgress(['total_records' => 2]);

        $original = $this->sampleOrder('order-abc');
        $updated  = array_merge($original, ['currency' => 'EUR']);

        $this->runJob($progress, [$original]);
        $this->runJob($progress, [$updated]);

        $this->assertDatabaseHas('orders', ['order_id' => 'order-abc', 'currency' => 'EUR']);
        $this->assertDatabaseCount('orders', 1); // no duplicate row
    }

    public function test_upsert_does_not_overwrite_created_at(): void
    {
        $progress = $this->makeProgress(['total_records' => 2]);

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);
        $createdAt = Order::where('order_id', 'order-abc')->value('created_at');

        // Wait a moment so updated_at would differ if re-synced
        sleep(1);

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $this->assertSame(
            $createdAt->toDateTimeString(),
            Order::where('order_id', 'order-abc')->value('created_at')->toDateTimeString()
        );
    }

    // -------------------------------------------------------------------------
    // OrderItem upsert
    // -------------------------------------------------------------------------

    public function test_inserts_order_items_into_database(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $this->assertDatabaseCount('order_items', 2);
    }

    public function test_items_are_linked_to_their_order_via_order_id(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $this->assertDatabaseHas('order_items', ['order_id' => 'order-abc', 'sku' => 'sku-1']);
        $this->assertDatabaseHas('order_items', ['order_id' => 'order-abc', 'sku' => 'sku-2']);
    }

    public function test_maps_item_fields_correctly_to_database(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $this->assertDatabaseHas('order_items', [
            'order_id' => 'order-abc',
            'sku'      => 'sku-1',
            'name'     => 'Salad',
            'quantity' => 52611,
        ]);
    }

    public function test_updates_existing_item_on_duplicate_order_id_and_sku(): void
    {
        $progress = $this->makeProgress(['total_records' => 2]);

        $original = $this->sampleOrder('order-abc');
        $updated  = $this->sampleOrder('order-abc');
        $updated['items'][0]['price'] = '999.99';

        $this->runJob($progress, [$original]);
        $this->runJob($progress, [$updated]);

        $this->assertDatabaseHas('order_items', [
            'order_id' => 'order-abc',
            'sku'      => 'sku-1',
            'price'    => 999.99,
        ]);
        // No duplicate row — still 2 items total (same order, 2 skus)
        $this->assertDatabaseCount('order_items', 2);
    }

    public function test_handles_orders_with_no_items(): void
    {
        $progress = $this->makeProgress();
        $raw      = $this->sampleOrder();
        $raw['items'] = [];

        $this->runJob($progress, [$raw]);

        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('orders', 1); // order still inserted
    }

    public function test_inserts_items_from_multiple_orders_in_a_chunk(): void
    {
        // order-1 has 2 items, order-2 has 2 items → 4 total
        $progress = $this->makeProgress(['total_records' => 2]);

        $this->runJob($progress, [
            $this->sampleOrder('order-1', '1'),
            $this->sampleOrder('order-2', '2'),
        ]);

        $this->assertDatabaseCount('order_items', 4);
    }

    // -------------------------------------------------------------------------
    // SyncProgress updates
    // -------------------------------------------------------------------------

    public function test_increments_synced_count_after_processing(): void
    {
        $progress = $this->makeProgress(['total_records' => 3]);

        $this->runJob($progress, [
            $this->sampleOrder('order-1', '1'),
            $this->sampleOrder('order-2', '2'),
        ]);

        $this->assertDatabaseHas('sync_progress', [
            'id'           => $progress->id,
            'synced_count' => 2,
        ]);
    }

    public function test_marks_progress_completed_when_last_chunk_finishes(): void
    {
        $progress = $this->makeProgress(['total_records' => 1]);

        $this->runJob($progress, [$this->sampleOrder()]);

        $this->assertDatabaseHas('sync_progress', [
            'id'     => $progress->id,
            'status' => 'completed',
        ]);
    }

    public function test_does_not_mark_completed_when_more_chunks_are_pending(): void
    {
        // 2 records total, this chunk only handles 1
        $progress = $this->makeProgress(['total_records' => 2, 'synced_count' => 0]);

        $this->runJob($progress, [$this->sampleOrder('order-1')]);

        $this->assertDatabaseHas('sync_progress', [
            'id'     => $progress->id,
            'status' => 'running',
        ]);
    }

    public function test_completed_at_is_set_when_sync_finishes(): void
    {
        $progress = $this->makeProgress(['total_records' => 1]);

        $this->runJob($progress, [$this->sampleOrder()]);

        $this->assertNotNull(SyncProgress::find($progress->id)->completed_at);
    }

    public function test_silently_skips_when_sync_progress_is_missing(): void
    {
        // Using a non-existent sync progress ID should not throw
        $job = new ProcessOrdersChunkJob(99999, 1, [$this->sampleOrder()]);
        $job->handle(new \App\Mappers\OrderMapper());

        // Orders are still upserted even if SyncProgress is gone
        $this->assertDatabaseHas('orders', ['order_id' => 'order-abc']);
    }

    // -------------------------------------------------------------------------
    // Empty page data
    // -------------------------------------------------------------------------

    public function test_skips_processing_when_page_data_is_empty(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, []);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('sync_progress', ['id' => $progress->id, 'synced_count' => 0]);
    }

    // -------------------------------------------------------------------------
    // Job configuration
    // -------------------------------------------------------------------------

    public function test_job_has_five_tries(): void
    {
        $job = new ProcessOrdersChunkJob(1, 1, []);

        $this->assertSame(5, $job->tries);
    }

    public function test_backoff_returns_exponential_delays(): void
    {
        $job = new ProcessOrdersChunkJob(1, 1, []);

        $this->assertSame([10, 30, 60, 120, 300], $job->backoff());
    }

    public function test_unique_id_is_scoped_to_session_and_page(): void
    {
        $job = new ProcessOrdersChunkJob(42, 3, []);

        $this->assertSame('sync-42-page-3', $job->uniqueId());
    }

    public function test_unique_id_differs_across_sessions(): void
    {
        $jobA = new ProcessOrdersChunkJob(1, 1, []);
        $jobB = new ProcessOrdersChunkJob(2, 1, []);

        $this->assertNotSame($jobA->uniqueId(), $jobB->uniqueId());
    }

    public function test_unique_id_differs_across_pages(): void
    {
        $jobA = new ProcessOrdersChunkJob(1, 1, []);
        $jobB = new ProcessOrdersChunkJob(1, 2, []);

        $this->assertNotSame($jobA->uniqueId(), $jobB->uniqueId());
    }

    public function test_unique_for_is_set_to_600_seconds(): void
    {
        $job = new ProcessOrdersChunkJob(1, 1, []);

        $this->assertSame(600, $job->uniqueFor);
    }

    // -------------------------------------------------------------------------
    // failed()
    // -------------------------------------------------------------------------

    public function test_failed_marks_sync_progress_as_failed(): void
    {
        $progress = $this->makeProgress();

        $job = new ProcessOrdersChunkJob($progress->id, 1, []);
        $job->failed(new \Exception('Upsert blew up'));

        $this->assertDatabaseHas('sync_progress', [
            'id'     => $progress->id,
            'status' => 'failed',
        ]);
    }

    public function test_failed_stores_page_number_in_error_message(): void
    {
        $progress = $this->makeProgress();

        $job = new ProcessOrdersChunkJob($progress->id, 7, []);
        $job->failed(new \Exception('Timeout'));

        $record = SyncProgress::find($progress->id);
        $this->assertStringContainsString('Page 7', $record->error_message);
        $this->assertStringContainsString('Timeout',  $record->error_message);
    }

    public function test_failed_logs_error(): void
    {
        Log::spy();
        $progress = $this->makeProgress();

        $job = new ProcessOrdersChunkJob($progress->id, 2, []);
        $job->failed(new \Exception('Something bad'));

        Log::shouldHaveReceived('error')
            ->once()
            ->with(
                'ProcessOrdersChunkJob permanently failed.',
                \Mockery::on(fn ($ctx) =>
                    $ctx['sync_progress_id'] === $progress->id &&
                    $ctx['page_number']      === 2             &&
                    $ctx['error']            === 'Something bad'
                )
            );
    }

    public function test_failed_does_not_throw_when_sync_progress_is_missing(): void
    {
        Log::spy();

        $job = new ProcessOrdersChunkJob(99999, 1, []);
        $job->failed(new \Exception('Gone'));

        // If we get here without an exception, the test passes
        $this->expectNotToPerformAssertions();
    }

    // -------------------------------------------------------------------------
    // Relation integrity
    // -------------------------------------------------------------------------

    public function test_order_model_has_items_relation(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $order = Order::with('items')->where('order_id', 'order-abc')->first();
        $this->assertCount(2, $order->items);
    }

    public function test_order_item_belongs_to_order(): void
    {
        $progress = $this->makeProgress();

        $this->runJob($progress, [$this->sampleOrder('order-abc')]);

        $item = OrderItem::where('order_id', 'order-abc')->first();
        $this->assertNotNull($item->order);
        $this->assertSame('order-abc', $item->order->order_id);
    }
}
