<?php

namespace App\Console\Commands;

use App\Models\Quote;
use App\Services\QuoteService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireQuotes extends Command
{
    protected $signature = 'quotes:expire';

    protected $description = 'Geçerlilik tarihi geçen ve yanıt bekleyen teklifleri süresi doldu olarak işaretler';

    public function handle(QuoteService $service): int
    {
        $today = now('Europe/Istanbul')->toDateString();
        $eligible = Quote::query()
            ->where('status', Quote::STATUS_SENT)
            ->whereDate('valid_until', '<', $today);

        (clone $eligible)->select('id')->chunkById(100, function ($quotes) use ($eligible, $service) {
            foreach ($quotes as $quote) {
                DB::transaction(function () use ($quote, $eligible, $service) {
                    $current = (clone $eligible)->whereKey($quote->id)->lockForUpdate()->first();
                    if ($current) {
                        $service->transition($current, Quote::STATUS_EXPIRED);
                    }
                });
            }
        });

        return self::SUCCESS;
    }
}
