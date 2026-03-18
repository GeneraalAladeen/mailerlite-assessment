<?php

namespace Tests\Feature;

use App\Models\SyncProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncProgressTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeProgress(array $attrs = []): SyncProgress
    {
        return SyncProgress::create(array_merge([
            'status'        => 'running',
            'total_records' => 10,
            'synced_count'  => 0,
            'total_pages'   => 1,
            'started_at'    => now(),
        ], $attrs));
    }

    // -------------------------------------------------------------------------
    // isComplete()
    // -------------------------------------------------------------------------

    public function test_is_complete_returns_false_when_synced_count_is_zero(): void
    {
        $progress = $this->makeProgress(['total_records' => 10, 'synced_count' => 0]);

        $this->assertFalse($progress->isComplete());
    }

    public function test_is_complete_returns_false_when_synced_less_than_total(): void
    {
        $progress = $this->makeProgress(['total_records' => 10, 'synced_count' => 5]);

        $this->assertFalse($progress->isComplete());
    }

    public function test_is_complete_returns_true_when_synced_equals_total(): void
    {
        $progress = $this->makeProgress(['total_records' => 10, 'synced_count' => 10]);

        $this->assertTrue($progress->isComplete());
    }

    public function test_is_complete_returns_false_when_total_records_is_zero(): void
    {
        $progress = $this->makeProgress(['total_records' => 0, 'synced_count' => 0]);

        $this->assertFalse($progress->isComplete());
    }

    // -------------------------------------------------------------------------
    // incrementSynced()
    // -------------------------------------------------------------------------

    public function test_increment_synced_increases_count_in_database(): void
    {
        $progress = $this->makeProgress(['synced_count' => 0]);

        $progress->incrementSynced(5);

        $this->assertDatabaseHas('sync_progress', [
            'id'           => $progress->id,
            'synced_count' => 5,
        ]);
    }

    public function test_increment_synced_accumulates_across_multiple_calls(): void
    {
        $progress = $this->makeProgress(['synced_count' => 0]);

        $progress->incrementSynced(3);
        $progress->incrementSynced(4);

        $this->assertDatabaseHas('sync_progress', [
            'id'           => $progress->id,
            'synced_count' => 7,
        ]);
    }

    // -------------------------------------------------------------------------
    // markCompleted()
    // -------------------------------------------------------------------------

    public function test_mark_completed_sets_status_to_completed(): void
    {
        $progress = $this->makeProgress(['status' => 'running']);

        $progress->markCompleted();

        $this->assertDatabaseHas('sync_progress', [
            'id'     => $progress->id,
            'status' => 'completed',
        ]);
    }

    public function test_mark_completed_sets_completed_at_timestamp(): void
    {
        $progress = $this->makeProgress(['status' => 'running']);

        $progress->markCompleted();

        $this->assertNotNull(
            SyncProgress::find($progress->id)->completed_at
        );
    }

    public function test_mark_completed_does_not_update_when_already_failed(): void
    {
        $progress = $this->makeProgress(['status' => 'failed']);

        $progress->markCompleted();

        // Status must remain 'failed', not change to 'completed'
        $this->assertDatabaseHas('sync_progress', [
            'id'     => $progress->id,
            'status' => 'failed',
        ]);
    }

    public function test_mark_completed_is_idempotent(): void
    {
        $progress = $this->makeProgress(['status' => 'running']);

        $progress->markCompleted();
        $progress->markCompleted(); // second call should be a no-op

        $this->assertDatabaseHas('sync_progress', [
            'id'     => $progress->id,
            'status' => 'completed',
        ]);
    }

    // -------------------------------------------------------------------------
    // markFailed()
    // -------------------------------------------------------------------------

    public function test_mark_failed_sets_status_to_failed(): void
    {
        $progress = $this->makeProgress();

        $progress->markFailed('Something went wrong');

        $this->assertDatabaseHas('sync_progress', [
            'id'     => $progress->id,
            'status' => 'failed',
        ]);
    }

    public function test_mark_failed_stores_error_message(): void
    {
        $progress = $this->makeProgress();

        $progress->markFailed('Connection timed out');

        $this->assertDatabaseHas('sync_progress', [
            'id'            => $progress->id,
            'error_message' => 'Connection timed out',
        ]);
    }
}
