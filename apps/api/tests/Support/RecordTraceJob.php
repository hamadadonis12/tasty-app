<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Tracing\Trace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** A queued job that notes the trace it runs under, for TracingTest. */
final class RecordTraceJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        Cache::put('trace-seen-by-job', ['request_id' => Trace::requestId(), 'headers' => Trace::headers()]);
        Log::info('job ran');
    }
}
