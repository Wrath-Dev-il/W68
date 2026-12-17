<?php

namespace App\Jobs;

use App\Services\ProductStockSyncService;
use App\Services\ShopeeStockSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncShopeeProductInventory implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;
    public $tries = 3;
    public int $productId;

    private int $maxConvergenceIterations = 3;

    public function __construct(int $productId)
    {
        $this->productId = $productId;
        $this->onQueue('shopee-stock');
    }

    public function middleware(): array
    {
        return [
            new WithoutOverlapping('shopee-stock-' . $this->productId, 3, 180),
        ];
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(): void
    {
        Log::info('[SHOPEE STOCK SYNC] Queued job started', ['product_id' => $this->productId]);

        if (!ShopeeStockSyncService::isAutoSyncEnabled()) {
            Log::info('[SHOPEE STOCK SYNC] Job skipped because automatic stock sync is disabled.', [
                'product_id' => $this->productId,
            ]);
            return;
        }

        ProductStockSyncService::syncProduct($this->productId);

        $result = ShopeeStockSyncService::syncProducts([$this->productId], 'queued_job', true);
        if (!($result['success'] ?? false)) {
            $firstFailure = $result['failures'][0]['error'] ?? ($result['error'] ?? 'Unknown Shopee stock sync error.');
            $this->fail(new \Exception('Shopee stock sync failed: ' . $firstFailure));
        }
    }
}
