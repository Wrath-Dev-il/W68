<?php

namespace Tests\Feature;

use App\Jobs\SyncShopeeProductInventory;
use App\Models\OnlineProduct;
use App\Models\ProductLedger;
use App\Services\OnlineReportProductLedgerSyncService;
use App\Services\ProductStockSyncService;
use App\Services\ShopeePriceSyncService;
use App\Services\ShopeeService;
use App\Services\ShopeeStockSyncService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeeStockSyncTest extends TestCase
{
    /** @var array<int> */
    private array $createdProductIds = [];

    /** @var array<int> */
    private array $createdOnlineProductIds = [];

    /** @var array<int> */
    private array $createdLedgerIds = [];

    /** @var array<string, mixed>|null */
    private ?array $originalCredentialRow = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        ShopeeStockSyncService::resetRuntimeState();

        // Snapshot any real DB credential row so Http::fake() token tests never overwrite it.
        $existingCred = DB::connection('system')->table('shopee_credentials')->first();
        if ($existingCred) {
            $this->originalCredentialRow = (array) $existingCred;
            DB::connection('system')
                ->table('shopee_credentials')
                ->where('id', $existingCred->id)
                ->update([
                    'access_token' => 'test-access-token',
                    'refresh_token' => 'test-refresh-token',
                    'access_token_expires_at' => now()->addHours(3),
                    'refresh_token_expires_at' => now()->addDays(20),
                    'authorization_expires_at' => now()->addDays(300),
                    'reauthorization_required' => 0,
                    'last_error' => null,
                ]);
        }

        Config::set('app.url', 'http://localhost');
        app('url')->forceRootUrl('http://localhost');
        Config::set('services.shopee.auto_stock_sync', true);
        Config::set('services.shopee.partner_id', '2000001');
        Config::set('services.shopee.partner_key', 'test-partner-key');
        Config::set('services.shopee.shop_id', $this->originalCredentialRow['shop_id'] ?? '382736743');
        Config::set('services.shopee.access_token', 'test-access-token');

        Cache::forget('shopee-stock-sync');
        Cache::forget('shopee-inventory-reconciliation');
        Cache::forget('shopee_sync_status:v1');
    }

    protected function tearDown(): void
    {
        File::clearResolvedInstances();
        Cache::forget('shopee_sync_status:v1');
        $statusFile = storage_path('app/shopee-price-sync-status.json');
        if (is_file($statusFile)) {
            @unlink($statusFile);
        }
        if ($this->originalCredentialRow !== null && isset($this->originalCredentialRow['id'])) {
            try {
                $restore = $this->originalCredentialRow;
                $id = $restore['id'];
                unset($restore['id']);
                DB::connection('system')->table('shopee_credentials')->where('id', $id)->update($restore);
            } catch (\Throwable $ignored) {
            }
        }

        ShopeeStockSyncService::resetRuntimeState();

        foreach (['sales', 'purchase', 'ledger', 'masterlist', 'system'] as $conn) {
            try {
                while (DB::connection($conn)->transactionLevel() > 0) {
                    DB::connection($conn)->rollBack();
                }
            } catch (\Throwable $ignored) {
            }
        }

        if ($this->createdLedgerIds !== []) {
            try {
                DB::connection('ledger')
                    ->table('product_ledgers')
                    ->whereIn('id', $this->createdLedgerIds)
                    ->delete();
            } catch (\Throwable $ignored) {
            }
        }

        if ($this->createdProductIds !== []) {
            try {
                DB::connection('ledger')
                    ->table('product_ledgers')
                    ->whereIn('product_id', $this->createdProductIds)
                    ->delete();
            } catch (\Throwable $ignored) {
            }

            try {
                DB::connection('masterlist')
                    ->table('online_products')
                    ->whereIn('product_id', $this->createdProductIds)
                    ->delete();
            } catch (\Throwable $ignored) {
            }

            try {
                DB::connection('masterlist')
                    ->table('products')
                    ->whereIn('id', $this->createdProductIds)
                    ->delete();
            } catch (\Throwable $ignored) {
            }
        }

        if ($this->createdOnlineProductIds !== []) {
            try {
                DB::connection('masterlist')
                    ->table('online_products')
                    ->whereIn('id', $this->createdOnlineProductIds)
                    ->delete();
            } catch (\Throwable $ignored) {
            }
        }

        Cache::forget('shopee-stock-sync');
        Cache::forget('shopee-inventory-reconciliation');

        parent::tearDown();
    }

    private function createSyntheticProduct(int $initialOnHand = 10, string $suffix = ''): int
    {
        $code = 'TEST-SHP-' . uniqid('', true) . ($suffix !== '' ? '-' . $suffix : '');
        $productId = (int) DB::connection('masterlist')->table('products')->insertGetId([
            'product_code' => $code,
            'part_number' => 'PART-' . substr(md5($code), 0, 8),
            'category' => 'TEST',
            'description' => 'Shopee Stock Sync Test Item ' . $code,
            'unit' => 'PCS',
            'date_added' => now()->toDateString(),
            'on_hand' => $initialOnHand,
            'selling_price' => 100.00,
            'price_online' => 110.00,
            'cost' => 50.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createdProductIds[] = $productId;

        return $productId;
    }

    private function linkSyntheticOnlineProduct(?int $productId, int $shopeeItemId, string $sku = ''): int
    {
        $onlineId = (int) DB::connection('masterlist')->table('online_products')->insertGetId([
            'product_id' => $productId,
            'product_code' => 'SHOPEE-' . $shopeeItemId,
            'name' => 'Test Shopee Item ' . $shopeeItemId,
            'description' => 'Test description',
            'sku' => $sku !== '' ? $sku : ('SKU-' . $shopeeItemId),
            'price' => 110.00,
            'category' => 'TEST',
            'image_url' => '',
            'is_converted' => $productId !== null ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createdOnlineProductIds[] = $onlineId;

        return $onlineId;
    }

    private function makeSessionUser(int $accountType, string $userId): object
    {
        return (object) [
            'login_ID' => 9000 + $accountType,
            'account_type' => $accountType,
            'User_ID' => $userId,
            'User_First_Name' => 'Test',
            'User_Last_Name' => 'User' . $accountType,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $itemBaseById
     * @param array<int, array<int, array<string, mixed>>> $modelsByItemId
     * @param callable|null $updateResponder
     */
    private function fakeShopeeEndpoints(
        array $itemBaseById = [],
        array $modelsByItemId = [],
        ?callable $updateResponder = null
    ): void {
        Http::fake(function (HttpRequest $request) use ($itemBaseById, $modelsByItemId, $updateResponder) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);

            if (str_contains($path, '/api/v2/product/get_item_base_info')) {
                $rawQuery = (string) parse_url($url, PHP_URL_QUERY);
                $ids = [];
                if (preg_match_all('/(?:^|&)item_id_list(?:%5B%5D|\[\])?=([^&]+)/i', $rawQuery, $matches)) {
                    foreach ($matches[1] as $rawVal) {
                        foreach (explode(',', urldecode($rawVal)) as $piece) {
                            $id = (int) trim($piece);
                            if ($id > 0) {
                                $ids[] = $id;
                            }
                        }
                    }
                }
                $ids = array_values(array_unique($ids));
                $list = [];
                foreach ($ids as $id) {
                    $list[] = $itemBaseById[$id] ?? [
                        'item_id' => $id,
                        'item_name' => 'Shopee Item ' . $id,
                        'has_model' => false,
                        'stock_info_v2' => [
                            'seller_stock' => [
                                ['location_id' => '', 'stock' => 999999],
                            ],
                        ],
                    ];
                }

                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => ['item_list' => $list],
                ], 200);
            }

            if (str_contains($path, '/api/v2/product/get_model_list')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $itemId = (int) ($query['item_id'] ?? 0);

                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'model' => $modelsByItemId[$itemId] ?? [],
                    ],
                ], 200);
            }

            if (str_contains($path, '/api/v2/product/update_stock')) {
                if ($updateResponder !== null) {
                    return $updateResponder($request);
                }

                $payload = $request->data();
                $itemId = (int) ($payload['item_id'] ?? 0);
                $modelId = (int) ($payload['stock_list'][0]['model_id'] ?? 0);

                // Mirror real Shopee API: variation items require a non-zero model_id.
                if ($modelId === 0 && !empty($modelsByItemId[$itemId])) {
                    return Http::response([
                        'error' => 'error_param',
                        'message' => 'model_id is required when item has variations',
                    ], 200);
                }

                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'success_list' => [
                            [
                                'item_id' => $itemId,
                                'model_id' => $modelId,
                            ],
                        ],
                        'failure_list' => [],
                    ],
                ], 200);
            }

            return Http::response(['error' => '', 'response' => []], 200);
        });
    }

    public function test_shopee_service_error_propagation_model_list_and_location_payload(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_contains($path, '/api/v2/product/get_item_base_info')) {
                return Http::response([
                    'error' => 'error_auth',
                    'message' => 'Invalid access_token',
                ], 403);
            }

            if (str_contains($path, '/api/v2/product/get_model_list')) {
                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'model' => [
                            [
                                'model_id' => 555,
                                'model_sku' => 'VAR-SKU-555',
                                'stock_info_v2' => [
                                    'seller_stock' => [
                                        ['location_id' => 'WH-1', 'stock' => 4],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($path, '/api/v2/product/update_stock')) {
                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'success_list' => [['model_id' => 555, 'stock' => 17]],
                        'failure_list' => [],
                    ],
                ], 200);
            }

            return Http::response([], 200);
        });

        $service = new ShopeeService();

        $bulkResult = $service->getProductsByItemIds([9901001]);
        $this->assertFalse($bulkResult['success']);
        $this->assertStringContainsString('error_auth', (string) ($bulkResult['error'] ?? ''));

        $modelsResult = $service->getModelList(9901001);
        $this->assertTrue($modelsResult['success']);
        $this->assertSame(555, (int) $modelsResult['models'][0]['model_id']);

        $updateResult = $service->updateItemStock(9901001, 17, 555, 'WH-1');
        $this->assertTrue($updateResult['success']);

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 9901001
                && (int) ($data['stock_list'][0]['model_id'] ?? 0) === 555
                && ($data['stock_list'][0]['seller_stock'][0]['location_id'] ?? null) === 'WH-1'
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 17;
        });
    }

    public function test_product_ledger_observer_created_updated_deleted_syncs_all_linked_listings_without_queueing(): void
    {
        $this->fakeShopeeEndpoints();

        $productId = $this->createSyntheticProduct(0);
        $this->linkSyntheticOnlineProduct($productId, 991000001, 'TEST-MULTI-A');
        $this->linkSyntheticOnlineProduct($productId, 991000002, 'TEST-MULTI-B');

        $initialQueuedJobs = DB::connection('system')
            ->table('jobs')
            ->where('queue', 'shopee-stock')
            ->count();

        $firstLedger = ProductLedger::create([
            'product_id' => $productId,
            'transaction_type' => 'Purchase Order',
            'date' => '2026-12-10',
            'transaction_number' => 'TEST-PO-1',
            'reference_number' => 'TEST-REF-1',
            'entity_name' => 'Test Supplier',
            'quantity_in' => 25,
            'quantity_out' => 0,
            'balance_stock' => 25,
            'oum' => 'PCS',
            'price' => 0,
            'cost' => 50,
            'remarks' => 'Test create',
        ]);
        $this->createdLedgerIds[] = (int) $firstLedger->id;

        $secondLedger = ProductLedger::create([
            'product_id' => $productId,
            'transaction_type' => 'Sales Order',
            'date' => '2026-12-11',
            'transaction_number' => 'TEST-SO-1',
            'reference_number' => 'TEST-INV-1',
            'entity_name' => 'Test Customer',
            'quantity_in' => 0,
            'quantity_out' => 7,
            'balance_stock' => 18,
            'oum' => 'PCS',
            'price' => 100,
            'cost' => 50,
            'remarks' => 'Test second create',
        ]);
        $this->createdLedgerIds[] = (int) $secondLedger->id;

        // Observer::updated() pushes the updated balance to Shopee.
        $secondLedger->balance_stock = 16;
        $secondLedger->quantity_out = 9;
        $secondLedger->save();

        // Observer::deleted() reverts Shopee stock back to the remaining ledger balance (25).
        $secondLedger->delete();

        $finalQueuedJobs = DB::connection('system')
            ->table('jobs')
            ->where('queue', 'shopee-stock')
            ->count();

        $this->assertSame($initialQueuedJobs, $finalQueuedJobs, 'Live stock pushes should not pile up unworked shopee-stock queue rows.');

        $updateCalls = [];
        Http::assertSent(function (HttpRequest $request) use (&$updateCalls) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();
            $updateCalls[] = [
                'item_id' => (int) ($data['item_id'] ?? 0),
                'stock' => (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1),
            ];

            return true;
        });

        $pushedForFirst = array_values(array_map(
            fn ($c) => $c['stock'],
            array_filter($updateCalls, fn ($c) => $c['item_id'] === 991000001)
        ));
        $pushedForSecond = array_values(array_map(
            fn ($c) => $c['stock'],
            array_filter($updateCalls, fn ($c) => $c['item_id'] === 991000002)
        ));

        $this->assertSame([25, 18, 16, 25], $pushedForFirst);
        $this->assertSame([25, 18, 16, 25], $pushedForSecond);
        $this->assertSame(25, (int) DB::connection('masterlist')->table('products')->where('id', $productId)->value('on_hand'));
    }

    public function test_variation_item_resolves_model_id_via_api_and_location_id_without_shopee_model_id_column(): void
    {
        $this->fakeShopeeEndpoints(
            [
                992000001 => [
                    'item_id' => 992000001,
                    'has_model' => true,
                    'stock_info_v2' => [
                        'seller_stock' => [
                            ['location_id' => 'LOC-BASE', 'stock' => 2],
                        ],
                    ],
                ],
                992000002 => [
                    'item_id' => 992000002,
                    'has_model' => true,
                    'stock_info_v2' => [
                        'seller_stock' => [
                            ['location_id' => 'LOC-SINGLE', 'stock' => 1],
                        ],
                    ],
                ],
            ],
            [
                992000001 => [
                    [
                        'model_id' => 111001,
                        'model_sku' => 'TEST-VAR-SKU-A',
                        'stock_info_v2' => ['seller_stock' => [['location_id' => 'LOC-VAR-1', 'stock' => 3]]],
                    ],
                    [
                        'model_id' => 222002,
                        'model_sku' => 'TEST-VAR-SKU-B',
                        'stock_info_v2' => ['seller_stock' => [['location_id' => 'LOC-VAR-2', 'stock' => 5]]],
                    ],
                ],
                992000002 => [
                    [
                        'model_id' => 333003,
                        'model_sku' => 'ONLY-MODEL-SKU',
                        'stock_info_v2' => ['seller_stock' => [['location_id' => 'LOC-VAR-3', 'stock' => 1]]],
                    ],
                ],
            ]
        );

        $multiModelProductId = $this->createSyntheticProduct(14, 'VAR-B');
        $this->linkSyntheticOnlineProduct($multiModelProductId, 992000001, 'TEST-VAR-SKU-B');

        $singleModelProductId = $this->createSyntheticProduct(9, 'VAR-ONE');
        $this->linkSyntheticOnlineProduct($singleModelProductId, 992000002, 'DIFFERENT-LOCAL-SKU');

        $result = ShopeeStockSyncService::syncProducts([$multiModelProductId, $singleModelProductId], 'test_variation', true);

        $this->assertTrue($result['success']);
        $this->assertSame(2, (int) ($result['pushed'] ?? 0));

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 992000001
                && (int) ($data['stock_list'][0]['model_id'] ?? 0) === 222002
                && ($data['stock_list'][0]['seller_stock'][0]['location_id'] ?? null) === 'LOC-VAR-2'
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 14;
        });

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 992000002
                && (int) ($data['stock_list'][0]['model_id'] ?? 0) === 333003
                && ($data['stock_list'][0]['seller_stock'][0]['location_id'] ?? null) === 'LOC-VAR-3'
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 9;
        });
    }

    public function test_open_transaction_defers_push_until_commit_and_handles_shopee_failure_gracefully(): void
    {
        $this->fakeShopeeEndpoints();

        $productId = $this->createSyntheticProduct(10, 'TX');
        $this->linkSyntheticOnlineProduct($productId, 993000001, 'TEST-TX-SKU');

        $ledgerId = DB::connection('ledger')->table('product_ledgers')->insertGetId([
            'product_id' => $productId,
            'transaction_type' => 'Purchase Order',
            'date' => '2026-12-10',
            'transaction_number' => 'TEST-TX-PO',
            'reference_number' => 'TEST-TX-REF',
            'entity_name' => 'Test Supplier',
            'quantity_in' => 31,
            'quantity_out' => 0,
            'balance_stock' => 31,
            'oum' => 'PCS',
            'price' => 0,
            'cost' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdLedgerIds[] = (int) $ledgerId;

        DB::connection('ledger')->beginTransaction();
        DB::connection('masterlist')->beginTransaction();

        DB::connection('masterlist')->table('products')->where('id', $productId)->update(['on_hand' => 31]);
        ShopeeStockSyncService::queueProducts([$productId], 'tx_deferred_test');

        Http::assertNothingSent();

        DB::connection('ledger')->commit();
        DB::connection('masterlist')->commit();

        ShopeeStockSyncService::flushQueuedSyncs();

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 993000001
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 31;
        });

        // Now force Shopee HTTP 500 error and confirm local ERP stock sync completes cleanly without throwing.
        Http::fake([
            '*' => Http::response(['error' => 'error_server', 'message' => 'Simulated Shopee outage'], 500),
        ]);

        $ledgerId2 = DB::connection('ledger')->table('product_ledgers')->insertGetId([
            'product_id' => $productId,
            'transaction_type' => 'Purchase Order',
            'date' => '2026-12-11',
            'transaction_number' => 'TEST-TX-PO-2',
            'reference_number' => 'TEST-TX-REF-2',
            'entity_name' => 'Test Supplier',
            'quantity_in' => 9,
            'quantity_out' => 0,
            'balance_stock' => 40,
            'oum' => 'PCS',
            'price' => 0,
            'cost' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdLedgerIds[] = (int) $ledgerId2;

        $synced = ProductStockSyncService::syncProduct($productId);
        $this->assertSame(40, $synced);
        $this->assertSame(40, (int) DB::connection('masterlist')->table('products')->where('id', $productId)->value('on_hand'));

        // Queue fallback job handle() marks job failed gracefully without throwing unhandled errors if needed, and succeeds when Shopee responds 200.
        $this->fakeShopeeEndpoints();
        (new SyncShopeeProductInventory($productId))->handle();

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 993000001
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 40;
        });
    }

    public function test_online_report_heal_balance_pushes_repaired_stock_to_shopee(): void
    {
        $this->fakeShopeeEndpoints();

        $productId = $this->createSyntheticProduct(99, 'HEAL');
        $this->linkSyntheticOnlineProduct($productId, 994000001, 'TEST-HEAL-SKU');

        // Insert out-of-order ledger rows: higher ID has earlier date, causing broken chain balance on latest row.
        $laterDateId = DB::connection('ledger')->table('product_ledgers')->insertGetId([
            'product_id' => $productId,
            'transaction_type' => 'Online Order',
            'source_type' => 'online_report',
            'date' => '2026-12-12',
            'transaction_number' => 'TEST-ONL-1',
            'reference_number' => 'TEST-ONL-REF',
            'entity_name' => 'Shopee Buyer',
            'quantity_in' => 0,
            'quantity_out' => 5,
            'balance_stock' => 15, // stale wrong balance before backdated PO insertion
            'oum' => 'PCS',
            'price' => 100,
            'cost' => 50,
            'created_at' => '2026-12-12 10:00:00',
            'updated_at' => '2026-12-12 10:00:00',
        ]);
        $this->createdLedgerIds[] = (int) $laterDateId;

        $earlierBackdatedId = DB::connection('ledger')->table('product_ledgers')->insertGetId([
            'product_id' => $productId,
            'transaction_type' => 'Purchase Order',
            'source_type' => 'purchase_order',
            'date' => '2026-12-10',
            'transaction_number' => 'TEST-PO-BACK',
            'reference_number' => 'TEST-PO-BACK',
            'entity_name' => 'Test Supplier',
            'quantity_in' => 50,
            'quantity_out' => 0,
            'balance_stock' => 50,
            'oum' => 'PCS',
            'price' => 0,
            'cost' => 50,
            'created_at' => '2026-12-13 09:00:00',
            'updated_at' => '2026-12-13 09:00:00',
        ]);
        $this->createdLedgerIds[] = (int) $earlierBackdatedId;

        $repaired = OnlineReportProductLedgerSyncService::healOutOfOrderProductBalance($productId);

        $this->assertSame(45, $repaired);
        $this->assertSame(45, (int) DB::connection('masterlist')->table('products')->where('id', $productId)->value('on_hand'));

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 994000001
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 45;
        });
    }

    public function test_admin_regular_special_views_confirm_convert_inv_adjust_and_manual_sync(): void
    {
        $this->fakeShopeeEndpoints();

        // 1. All 3 roles render Online Product Configuration (2 = Regular, 3 = Special).
        foreach ([
            [1, 'TEST_ADMIN', 'http://localhost/admin/masterlist/online-product-config'],
            [3, 'TEST_SPECIAL', 'http://localhost/special/master-list/online-product-config'],
            [2, 'TEST_REGULAR', 'http://localhost/regular/master-list/online-product-config'],
        ] as [$type, $uid, $url]) {
            $resp = $this->withSession(['user' => $this->makeSessionUser($type, $uid)])->get($url);
            $resp->assertStatus(200);
            $resp->assertSee('btn-sync-shopee-stock-now', false);
            $resp->assertSee('syncShopeeStockNow()', false);
        }

        // 2. Confirm-convert via Admin links unlinked OnlineProduct & pushes on_hand (23) after commit.
        $convertProductId = $this->createSyntheticProduct(23, 'CONV');
        $onlineId = $this->linkSyntheticOnlineProduct(null, 995000001, 'TEST-CONV-SKU');
        $ledgerConvId = DB::connection('ledger')->table('product_ledgers')->insertGetId([
            'product_id' => $convertProductId,
            'transaction_type' => 'Purchase Order',
            'date' => '2026-12-10',
            'transaction_number' => 'TEST-CONV-PO',
            'reference_number' => 'TEST-CONV-REF',
            'entity_name' => 'Supplier',
            'quantity_in' => 23,
            'quantity_out' => 0,
            'balance_stock' => 23,
            'oum' => 'PCS',
            'price' => 0,
            'cost' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdLedgerIds[] = (int) $ledgerConvId;

        $convertResponse = $this->withSession(['user' => $this->makeSessionUser(1, 'TEST_ADMIN')])
            ->postJson('http://localhost/admin/masterlist/online-product-config/confirm-convert', [
                'product_id' => $convertProductId,
                'online_product_id' => $onlineId,
            ]);

        $convertResponse->assertStatus(200)->assertJson([
            'success' => true,
            'message' => 'Products linked and On Hand pushed to Shopee.',
        ]);

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 995000001
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 23;
        });

        // 3. Inventory Adjustment Save & Edit across Admin, Regular, and Special users push to Shopee.
        $adjProductId = $this->createSyntheticProduct(10, 'ADJ');
        $this->linkSyntheticOnlineProduct($adjProductId, 995000002, 'TEST-ADJ-SKU');

        $roleAdjustCases = [
            [1, 'TEST_ADMIN', 'http://localhost' . route('admin.inv-adjust.save', [], false), fn (int $id) => 'http://localhost' . route('admin.inv-adjust.adjusted.update', ['id' => $id], false), 30, 32],
            [2, 'TEST_REGULAR', 'http://localhost' . route('regular.inv-adjust.save', [], false), fn (int $id) => 'http://localhost' . route('regular.inv-adjust.adjusted.update', ['id' => $id], false), 44, 46],
            [3, 'TEST_SPECIAL', 'http://localhost' . route('special.inv-adjust.save', [], false), fn (int $id) => 'http://localhost' . route('special.inv-adjust.adjusted.update', ['id' => $id], false), 58, 60],
        ];

        foreach ($roleAdjustCases as [$type, $uid, $saveUrl, $updateUrlBuilder, $savedQty, $editedQty]) {
            $saveResp = $this->withSession(['user' => $this->makeSessionUser($type, $uid)])
                ->postJson($saveUrl, [
                    'product_id' => $adjProductId,
                    'actual_qty' => $savedQty,
                    'unit' => 'PCS',
                ]);

            $saveResp->assertStatus(200)->assertJson([
                'success' => true,
                'on_hand' => $savedQty,
            ]);
            $adjustmentId = (int) $saveResp->json('adjustment_id');
            $this->assertGreaterThan(0, $adjustmentId);
            $this->createdLedgerIds[] = $adjustmentId;

            Http::assertSent(function (HttpRequest $request) use ($savedQty) {
                if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                    return false;
                }
                $data = $request->data();

                return (int) ($data['item_id'] ?? 0) === 995000002
                    && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === $savedQty;
            });

            $updateResp = $this->withSession(['user' => $this->makeSessionUser($type, $uid)])
                ->patchJson($updateUrlBuilder($adjustmentId), [
                    'adjusted_qty' => $editedQty,
                    'unit' => 'PCS',
                ]);

            $updateResp->assertStatus(200)->assertJson([
                'success' => true,
                'adjusted_qty' => $editedQty,
            ]);

            Http::assertSent(function (HttpRequest $request) use ($editedQty) {
                if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                    return false;
                }
                $data = $request->data();

                return (int) ($data['item_id'] ?? 0) === 995000002
                    && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === $editedQty;
            });
        }

        // Delete the final adjustment via Special role -> recalculates ledger balance and auto-pushes Shopee.
        $lastAdjId = end($this->createdLedgerIds);
        $deleteAdjResp = $this->withSession(['user' => $this->makeSessionUser(3, 'TEST_SPECIAL')])
            ->deleteJson('http://localhost' . route('special.inv-adjust.adjusted.delete', ['id' => $lastAdjId], false));

        $deleteAdjResp->assertStatus(200)->assertJson([
            'success' => true,
        ]);
        $recalculatedAfterDelete = (int) $deleteAdjResp->json('balance_stock');

        Http::assertSent(function (HttpRequest $request) use ($recalculatedAfterDelete) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 995000002
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === $recalculatedAfterDelete;
        });

        // Restoring junk items via Regular role auto-pushes the restored stock to Shopee.
        $expectedAfterRestore = $recalculatedAfterDelete + 5;
        $restoreResp = $this->withSession(['user' => $this->makeSessionUser(2, 'TEST_REGULAR')])
            ->postJson('http://localhost' . route('regular.sales-junk.restore', [], false), [
                'product_id' => $adjProductId,
                'junk_qty' => 5,
            ]);

        $restoreResp->assertStatus(200)->assertJson([
            'success' => true,
            'new_balance' => $expectedAfterRestore,
        ]);

        Http::assertSent(function (HttpRequest $request) use ($expectedAfterRestore) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 995000002
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === $expectedAfterRestore;
        });

        // 4. Manual Sync endpoint works for Regular & Special too without stopping at 100 items or touching missing shopee_model_id.
        $specialSyncResp = $this->withSession(['user' => $this->makeSessionUser(3, 'TEST_SPECIAL')])
            ->postJson('http://localhost/special/master-list/online-product-config/shopee-sync-auto');

        $specialSyncResp->assertStatus(200)->assertJsonPath('ran', true);
        $checked = (int) $specialSyncResp->json('status.summary.linked_items_checked', 0);
        $updated = (int) $specialSyncResp->json('status.summary.updated_shopee_items', 0);
        $pending = (int) $specialSyncResp->json('status.summary.pending_items', -1);

        $this->assertGreaterThan(100, $checked, 'Shopee auto sync must process all linked items, not cap at 100.');
        $this->assertGreaterThan(100, $updated, 'All out-of-sync Shopee items should be updated without a 100-item cap.');
        $this->assertSame(0, $pending);
    }

    public function test_artisan_shopee_sync_inventory_reconciliation_command_runs_synchronously(): void
    {
        $this->fakeShopeeEndpoints();

        $productId = $this->createSyntheticProduct(19, 'CLI');
        $this->linkSyntheticOnlineProduct($productId, 996000001, 'TEST-CLI-SKU');
        $ledgerId = DB::connection('ledger')->table('product_ledgers')->insertGetId([
            'product_id' => $productId,
            'transaction_type' => 'Purchase Order',
            'date' => '2026-12-10',
            'transaction_number' => 'TEST-CLI-PO',
            'reference_number' => 'TEST-CLI-REF',
            'entity_name' => 'Test Supplier',
            'quantity_in' => 19,
            'quantity_out' => 0,
            'balance_stock' => 19,
            'oum' => 'PCS',
            'price' => 0,
            'cost' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdLedgerIds[] = (int) $ledgerId;

        $initialQueuedJobs = DB::connection('system')->table('jobs')->where('queue', 'shopee-stock')->count();

        $exitCode = Artisan::call('shopee:sync-inventory-reconciliation');
        $this->assertSame(0, $exitCode);

        $finalQueuedJobs = DB::connection('system')->table('jobs')->where('queue', 'shopee-stock')->count();
        $this->assertSame($initialQueuedJobs, $finalQueuedJobs);

        Http::assertSent(function (HttpRequest $request) {
            if (!str_contains($request->url(), '/api/v2/product/update_stock')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['item_id'] ?? 0) === 996000001
                && (int) ($data['stock_list'][0]['seller_stock'][0]['stock'] ?? -1) === 19;
        });
    }

    public function test_transient_error_internal_retries_and_poisoned_batch_isolates_bad_item(): void
    {
        $poisonedItemId = 997000099;
        $healthyProductId = $this->createSyntheticProduct(27, 'HEALTHY');
        $this->linkSyntheticOnlineProduct($healthyProductId, 997000001, 'TEST-HEALTHY-SKU');
        $poisonedProductId = $this->createSyntheticProduct(12, 'POISON');
        $this->linkSyntheticOnlineProduct($poisonedProductId, $poisonedItemId, 'TEST-POISON-SKU');

        foreach ([[$healthyProductId, 27], [$poisonedProductId, 12]] as [$pid, $qty]) {
            $lid = DB::connection('ledger')->table('product_ledgers')->insertGetId([
                'product_id' => $pid,
                'transaction_type' => 'Purchase Order',
                'date' => '2026-12-10',
                'transaction_number' => 'TEST-PO-' . $pid,
                'reference_number' => 'TEST-REF-' . $pid,
                'entity_name' => 'Supplier',
                'quantity_in' => $qty,
                'quantity_out' => 0,
                'balance_stock' => $qty,
                'oum' => 'PCS',
                'price' => 0,
                'cost' => 50,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->createdLedgerIds[] = (int) $lid;
        }

        $updateAttemptCount = 0;

        Http::fake(function (HttpRequest $request) use ($poisonedItemId, &$updateAttemptCount) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);

            if (str_contains($path, '/api/v2/product/get_item_base_info')) {
                $rawQuery = (string) parse_url($url, PHP_URL_QUERY);
                $ids = [];
                if (preg_match_all('/(?:^|&)item_id_list(?:%5B%5D|\[\])?=([^&]+)/i', $rawQuery, $matches)) {
                    foreach ($matches[1] as $rawVal) {
                        foreach (explode(',', urldecode($rawVal)) as $piece) {
                            $id = (int) trim($piece);
                            if ($id > 0) {
                                $ids[] = $id;
                            }
                        }
                    }
                }
                $ids = array_values(array_unique($ids));

                if (in_array($poisonedItemId, $ids, true)) {
                    return Http::response([
                        'error' => 'product.error_internal',
                        'message' => 'system busy,please try again leater',
                    ], 200);
                }

                $list = [];
                foreach ($ids as $id) {
                    $list[] = [
                        'item_id' => $id,
                        'item_name' => 'Shopee Item ' . $id,
                        'has_model' => false,
                        'stock_info_v2' => [
                            'seller_stock' => [['location_id' => '', 'stock' => 999999]],
                        ],
                    ];
                }

                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => ['item_list' => $list],
                ], 200);
            }

            if (str_contains($path, '/api/v2/product/update_stock')) {
                $payload = $request->data();
                $itemId = (int) ($payload['item_id'] ?? 0);

                // First push to 997000001 transiently fails with error_internal, then retry succeeds!
                if ($itemId === 997000001 && $updateAttemptCount === 0) {
                    $updateAttemptCount++;

                    return Http::response([
                        'error' => 'product.error_internal',
                        'message' => 'system busy,please try again leater',
                    ], 200);
                }

                if ($itemId === $poisonedItemId) {
                    return Http::response([
                        'error' => 'product.error_internal',
                        'message' => 'system busy,please try again leater',
                    ], 200);
                }

                $updateAttemptCount++;

                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'success_list' => [['item_id' => $itemId, 'model_id' => 0]],
                        'failure_list' => [],
                    ],
                ], 200);
            }

            return Http::response(['error' => '', 'response' => []], 200);
        });

        // 1. Transient retry recovers single-item push without failing.
        $singlePush = ShopeeStockSyncService::syncProducts([$healthyProductId], 'retry_test', true);
        $this->assertTrue($singlePush['success']);
        $this->assertSame(1, $singlePush['pushed']);

        // 2. Full reconciliation isolates poisoned item 997000099 instead of throwing RuntimeException.
        $status = ShopeeStockSyncService::reconcileAllLinkedProducts(null, 0);
        $this->assertFalse($status['success']);
        $this->assertGreaterThan(100, (int) ($status['summary']['updated_shopee_items'] ?? 0));
        $this->assertCount(1, $status['summary']['errors'] ?? []);
        $this->assertStringContainsString('SHOPEE-' . $poisonedItemId, (string) ($status['summary']['errors'][0] ?? ''));
    }

    public function test_store_status_permission_denied_falls_back_to_cache_without_failing(): void
    {
        File::partialMock()
            ->shouldReceive('isDirectory')->andReturn(true)
            ->shouldReceive('exists')->andReturn(true)
            ->shouldReceive('isReadable')->andReturn(false)
            ->shouldReceive('isWritable')->andReturn(true)
            ->shouldReceive('put')->andThrow(new \ErrorException('file_put_contents(/app/storage/app/shopee-price-sync-status.json): Failed to open stream: Permission denied'));

        $svc = app(ShopeePriceSyncService::class);
        $expectedFinishedAt = now('Asia/Manila')->addSeconds(5)->toDateTimeString();

        $svc->storeStatus([
            'success' => true,
            'message' => 'checked 304, updated 12, in sync 292',
            'summary' => [
                'linked_items_checked' => 304,
                'updated_shopee_items' => 12,
                'in_sync_items' => 292,
                'pending_items' => 0,
                'errors' => [],
            ],
            'mode' => 'stock',
            'finished_at' => $expectedFinishedAt,
            'timezone' => 'Asia/Manila',
        ], 'fallback');

        $latest = $svc->latestStatus();
        $this->assertTrue((bool) ($latest['success'] ?? false));
        $this->assertSame('checked 304, updated 12, in sync 292', $latest['message'] ?? null);
        $this->assertSame($expectedFinishedAt, $latest['finished_at'] ?? null);
    }

    public function test_update_item_stock_flags_failure_list_and_retries_transient_item_errors(): void
    {
        $productId = $this->createSyntheticProduct(42, 'FAIL-LIST');
        $this->linkSyntheticOnlineProduct($productId, 998100001, 'SKU-FAIL-LIST');

        $attempt = 0;
        Http::fake(function (HttpRequest $request) use (&$attempt) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (!str_contains($path, '/api/v2/product/update_stock')) {
                return Http::response(['error' => '', 'response' => []], 200);
            }

            $attempt++;
            if ($attempt === 1) {
                // HTTP 200 with empty top-level error, transient failure_list item error -> should retry once and succeed.
                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'success_list' => [],
                        'failure_list' => [
                            [
                                'model_id' => 0,
                                'failed_code' => 'product.error_internal',
                                'failed_reason' => 'system busy,please try again leater',
                            ],
                        ],
                    ],
                ], 200);
            }

            if ($attempt === 2) {
                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'success_list' => [['model_id' => 0]],
                        'failure_list' => [],
                    ],
                ], 200);
            }

            // Subsequent attempt returns permanent business failure inside failure_list.
            return Http::response([
                'error' => '',
                'message' => '',
                'response' => [
                    'success_list' => [],
                    'failure_list' => [
                        [
                            'model_id' => 0,
                            'failed_code' => 'product.error_busi',
                            'failed_reason' => 'stock cannot be less than reserved stock',
                        ],
                    ],
                ],
            ], 200);
        });

        /** @var ShopeeService $service */
        $service = app(ShopeeService::class);
        $recovered = $service->updateItemStock(998100001, 42);
        $this->assertTrue($recovered['success'] ?? false);
        $this->assertSame(2, $attempt);

        $syncResult = ShopeeStockSyncService::syncProducts([$productId], 'failure_list_test', true);
        $this->assertFalse($syncResult['success']);
        $this->assertSame(0, $syncResult['pushed']);
        $this->assertCount(1, $syncResult['errors']);
        $this->assertStringContainsString('product.error_busi', (string) ($syncResult['errors'][0] ?? ''));
        $this->assertStringContainsString('reserved stock', (string) ($syncResult['errors'][0] ?? ''));
    }

    public function test_reconciliation_command_search_force_and_mismatch_diagnostics(): void
    {
        $productId = $this->createSyntheticProduct(10954, 'LEAFDIAG');
        DB::connection('masterlist')
            ->table('products')
            ->where('id', $productId)
            ->update([
                'description' => 'LeafSpringDiagNeedle998 Assembly',
            ]);
        $this->linkSyntheticOnlineProduct($productId, 998000001, 'SKU-LEAF-DIAG-998');

        $ledgerId = (int) DB::connection('ledger')->table('product_ledgers')->insertGetId([
            'product_id' => $productId,
            'transaction_type' => 'Purchase Order',
            'date' => '2026-12-10',
            'transaction_number' => 'TEST-LEAF-001',
            'reference_number' => 'TEST-REF-LEAF',
            'entity_name' => 'Supplier',
            'quantity_in' => 10627,
            'quantity_out' => 0,
            'balance_stock' => 10627,
            'oum' => 'PCS',
            'price' => 0,
            'cost' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdLedgerIds[] = $ledgerId;

        $pushedPayloads = [];
        $this->fakeShopeeEndpoints(
            [
                998000001 => [
                    'item_id' => 998000001,
                    'item_name' => 'LeafSpringDiagNeedle998 Shopee',
                    'has_model' => false,
                    'stock_info_v2' => [
                        'seller_stock' => [
                            ['location_id' => '', 'stock' => 10627],
                        ],
                        'summary_info' => [
                            'total_available_stock' => 10627,
                        ],
                    ],
                ],
            ],
            [],
            function (HttpRequest $request) use (&$pushedPayloads) {
                $pushedPayloads[] = $request->data();

                return Http::response([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'success_list' => [['item_id' => 998000001, 'model_id' => 0]],
                        'failure_list' => [],
                    ],
                ], 200);
            }
        );

        // 1. Filtered non-force inspection detects IN_SYNC on ledger_bal vs live_stock AND flags on_hand != ledger_bal.
        $exitCode = Artisan::call('shopee:sync-inventory-reconciliation', [
            '--search' => 'LeafSpringDiagNeedle998',
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertCount(0, $pushedPayloads);
        $this->assertStringContainsString('[IN_SYNC]', $output);
        $this->assertStringContainsString('products.on_hand=10954', $output);
        $this->assertStringContainsString('ledger_bal=10627', $output);
        $this->assertStringContainsString('SHOPEE-998000001 live_stock=10627', $output);
        $this->assertStringContainsString('Checked: 1, Updated: 0, In sync: 1, Errors: 0', $output);
        $this->assertStringContainsString('products.on_hand != ledger balance_stock', $output);
        // Filtered diagnostics must not clobber the cached full-reconciliation status.
        $latestAfterFiltered = app(ShopeePriceSyncService::class)->latestStatus();
        $this->assertArrayHasKey('success', $latestAfterFiltered);
        $this->assertNull($latestAfterFiltered['success']);
        $this->assertArrayHasKey('finished_at', $latestAfterFiltered);
        $this->assertNull($latestAfterFiltered['finished_at']);

        // 2. --force pushes authoritative stock even when live Shopee stock matches.
        $forceExitCode = Artisan::call('shopee:sync-inventory-reconciliation', [
            '--search' => 'LeafSpringDiagNeedle998',
            '--force' => true,
        ]);
        $forceOutput = Artisan::output();

        $this->assertSame(0, $forceExitCode);
        $this->assertCount(1, $pushedPayloads);
        $this->assertSame(998000001, (int) ($pushedPayloads[0]['item_id'] ?? 0));
        $this->assertSame(10627, (int) ($pushedPayloads[0]['stock_list'][0]['seller_stock'][0]['stock'] ?? -1));
        $this->assertStringContainsString('[UPDATED]', $forceOutput);
        $this->assertStringContainsString('Checked: 1, Updated: 1, In sync: 0, Errors: 0', $forceOutput);
    }
}
