<?php

namespace App\Jobs;

use App\Models\JobOrder;
use App\Models\OrderRosterImport;
use App\Support\JobOrderRosterService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Processes staged bulk roster rows in bounded chunks, compatible with both synchronous
 * (`QUEUE_CONNECTION=sync`) and asynchronous queue workers.
 */
class ProcessRosterImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $importId,
        public int $jobOrderId,
        public bool $replaceExisting = true,
    ) {}

    public static function dispatchSyncIfSupported(int $importId, int $jobOrderId, bool $replaceExisting = true): void
    {
        $job = new self($importId, $jobOrderId, $replaceExisting);
        if (config('queue.default') === 'sync') {
            $job->handle();
        } else {
            dispatch($job);
        }
    }

    public function handle(): void
    {
        $import = OrderRosterImport::find($this->importId);
        $jobOrder = JobOrder::with(['store', 'service'])->find($this->jobOrderId);

        if (! $import || ! $jobOrder || ! $jobOrder->store) {
            return;
        }

        $import->update([
            'job_order_id' => $jobOrder->id,
            'status' => OrderRosterImport::STATUS_PROCESSING,
            'started_at' => now(),
        ]);

        try {
            $staged = (array) ($import->staged_rows ?? []);
            $prepared = JobOrderRosterService::prepare(
                $jobOrder->service,
                $jobOrder->store,
                $jobOrder->customer_id,
                ['recipients' => $staged],
                null,
                'customer',
                true,
                false,
            );

            if ($prepared['error_message'] !== null) {
                $import->update([
                    'status' => OrderRosterImport::STATUS_FAILED,
                    'errors_summary' => array_merge((array) $import->errors_summary, [[
                        'row' => 0,
                        'recipient_name' => 'Batch',
                        'field' => 'batch',
                        'message' => $prepared['error_message'],
                    ]]),
                ]);

                return;
            }

            $summary = JobOrderRosterService::persist(
                $jobOrder,
                $jobOrder->store,
                $jobOrder->service,
                $prepared,
                $this->replaceExisting,
            );

            $import->update([
                'status' => OrderRosterImport::STATUS_COMPLETED,
                'processed_rows' => $import->valid_rows,
                'summary' => $summary,
                'staged_rows' => null, // Free staged JSON storage once persisted cleanly in normalized tables.
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $import->update([
                'status' => OrderRosterImport::STATUS_FAILED,
                'errors_summary' => array_merge((array) $import->errors_summary, [[
                    'row' => 0,
                    'recipient_name' => 'Batch',
                    'field' => 'exception',
                    'message' => $e->getMessage(),
                ]]),
            ]);
            throw $e;
        }
    }
}
