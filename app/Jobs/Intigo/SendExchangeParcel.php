<?php

namespace App\Jobs\Intigo;

use App\Models\Complaint;
use App\Services\Exchanges\ExchangeService;
use App\Services\Intigo\ExchangeSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Books the exchange parcel once the seller marked it prepared, off their
 * request. Only a refusal that certainly created nothing (rate limit) is tried
 * again: Intigo gives exchange parcels no client reference, so an unanswered
 * call is never re-sent ("needs_check": the admin looks and pastes the nid).
 * Every final failure alerts the admins; the exchange stays "preparing".
 */
class SendExchangeParcel implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;

    public $timeout = 90;

    public function __construct(public int $complaintId)
    {
        $this->afterCommit();
    }

    /** From a web request: never waits for Intigo, never throws. */
    public static function dispatchSafely(int $complaintId): void
    {
        try {
            if (config('queue.default') === 'sync' && !app()->runningInConsole()) {
                self::dispatchAfterResponse($complaintId);
            } else {
                self::dispatch($complaintId);
            }
        } catch (\Throwable $e) {
            Log::error("[Intigo] could not queue exchange {$complaintId}: " . $e->getMessage());
            if ($c = Complaint::find($complaintId)) {
                app(ExchangeSender::class)->giveUp($c, 'The send could not be queued: ' . mb_substr($e->getMessage(), 0, 200));
            }
        }
    }

    public function handle(ExchangeSender $sender): void
    {
        $c = Complaint::find($this->complaintId);
        if (!$c || $c->status !== Complaint::STATUS_EXCHANGE_PREPARING) {
            return;
        }
        $result = $sender->book($c, null);

        if ($result['result'] === 'manual') {
            app(ExchangeService::class)->admin($c, 'book_by_hand');
            return;
        }
        if ($result['result'] !== 'retry') {
            return;
        }
        if ($this->attempts() >= $this->tries) {
            $sender->giveUp($c, "Gave up after {$this->attempts()} attempts: {$result['message']}");
            return;
        }
        $backoff = config('intigo.send.backoff', [60, 300, 900]);
        $this->release($backoff[min($this->attempts() - 1, count($backoff) - 1)] ?? 300);
    }

    public function failed(\Throwable $e): void
    {
        if ($c = Complaint::find($this->complaintId)) {
            app(ExchangeSender::class)->giveUp($c, 'Send job failed: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }
}
