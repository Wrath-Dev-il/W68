<?php

namespace Tests\Feature;

use App\Models\Login;
use App\Services\ShopeeStockSyncService;
use App\Support\SalesReturnAmountCalculator;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SalesReturnEditableSubtotalTest extends TestCase
{
    /** @var array<int> */
    private array $createdProductIds = [];

    /** @var array<int> */
    private array $createdSalesOrderIds = [];

    /** @var array<string> */
    private array $createdInvoiceNumbers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Config::set('app.url', 'http://localhost');
        app('url')->forceRootUrl('http://localhost');
        Config::set('services.shopee.auto_stock_sync', false);
        ShopeeStockSyncService::resetRuntimeState();
        Http::fake();
    }

    protected function tearDown(): void
    {
        if ($this->createdInvoiceNumbers !== []) {
            try {
                $returnIds = DB::connection('sales')
                    ->table('sales_returns')
                    ->whereIn('invoice_no', $this->createdInvoiceNumbers)
                    ->pluck('id')
                    ->all();

                if ($returnIds !== []) {
                    DB::connection('ledger')
                        ->table('audit_trails')
                        ->where('module', 'sales_return')
                        ->whereIn('source_id', $returnIds)
                        ->delete();

                    DB::connection('sales')
                        ->table('sales_return_items')
                        ->whereIn('sales_return_id', $returnIds)
                        ->delete();

                    DB::connection('sales')
                        ->table('sales_returns')
                        ->whereIn('id', $returnIds)
                        ->delete();
                }
            } catch (\Throwable $ignored) {
            }
        }

        if ($this->createdSalesOrderIds !== []) {
            try {
                DB::connection('sales')
                    ->table('sales_order_items')
                    ->whereIn('sales_order_id', $this->createdSalesOrderIds)
                    ->delete();
            } catch (\Throwable $ignored) {
            }

            try {
                DB::connection('sales')
                    ->table('sales_orders')
                    ->whereIn('id', $this->createdSalesOrderIds)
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
                    ->table('products')
                    ->whereIn('id', $this->createdProductIds)
                    ->delete();
            } catch (\Throwable $ignored) {
            }
        }

        parent::tearDown();
    }

    private function makeSessionUser(int $accountType, string $userId): Login
    {
        $user = new Login([
            'account_type' => $accountType,
            'User_ID' => $userId,
            'User_First_Name' => 'Test',
            'User_Last_Name' => 'User' . $accountType,
        ]);
        $user->login_ID = 9300 + $accountType;

        return $user;
    }

    /**
     * @return array{productId:int,productCode:string,salesOrderId:int,invoiceNo:string,customerId:int}
     */
    private function seedProductAndInvoice(): array
    {
        $suffix = strtoupper(substr(md5((string) microtime(true) . random_int(100, 999)), 0, 8));
        $productCode = 'TEST-SR-SUB-' . $suffix;
        $invoiceNo = 'INV-SRSUB-' . $suffix;
        $orderNo = 'SO-SRSUB-' . $suffix;
        $customerId = (int) (DB::connection('masterlist')->table('customers')->value('id') ?? 1);

        $productId = (int) DB::connection('masterlist')->table('products')->insertGetId([
            'product_code' => $productCode,
            'part_number' => 'PN-' . $suffix,
            'category' => 'TEST-SR',
            'description' => 'Sales Return Editable Subtotal Test ' . $suffix,
            'unit' => 'PCS',
            'date_added' => now()->toDateString(),
            'on_hand' => 20,
            'selling_price' => 500.00,
            'price_online' => 550.00,
            'cost' => 250.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdProductIds[] = $productId;

        $salesOrderId = (int) DB::connection('sales')->table('sales_orders')->insertGetId([
            'order_number' => $orderNo,
            'customer_id' => $customerId,
            'customer_name' => 'Test Return Customer ' . $suffix,
            'invoice_numbers' => $invoiceNo,
            'order_type' => 'NONE',
            'total_amount' => 1000.00,
            'status' => 'Completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdSalesOrderIds[] = $salesOrderId;
        $this->createdInvoiceNumbers[] = $invoiceNo;

        DB::connection('sales')->table('sales_order_items')->insert([
            'sales_order_id' => $salesOrderId,
            'product_id' => $productId,
            'product_code' => $productCode,
            'description' => 'Sales Return Editable Subtotal Test ' . $suffix,
            'quantity' => 4,
            'oum' => 'PCS',
            'unit_price' => 500.00,
            'discount' => 10.00,
            'additional_discount' => 5.00,
            'subtotal' => 1800.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'productId' => $productId,
            'productCode' => $productCode,
            'salesOrderId' => $salesOrderId,
            'invoiceNo' => $invoiceNo,
            'customerId' => $customerId,
        ];
    }

    public function test_calculator_computes_edited_subtotal_and_falls_back_to_qty_times_price(): void
    {
        $edited = SalesReturnAmountCalculator::calculateLine([
            'qty' => 2,
            'good_items' => 1,
            'unit_price' => 500,
            'discount' => 10,
            'gross_subtotal' => 800,
        ], 5);

        $this->assertSame(800.00, $edited['gross_subtotal']);
        $this->assertSame(720.00, $edited['after_item_discount']);
        $this->assertSame(684.00, $edited['return_amount']);

        $zeroEdited = SalesReturnAmountCalculator::calculateLine([
            'qty' => 2,
            'good_items' => 0,
            'unit_price' => 500,
            'discount' => 0,
            'gross_subtotal' => 0,
        ], 0);
        $this->assertSame(0.00, $zeroEdited['gross_subtotal']);
        $this->assertSame(0.00, $zeroEdited['return_amount']);

        $fallback = SalesReturnAmountCalculator::calculateLine([
            'qty' => 2,
            'good_items' => 2,
            'unit_price' => 500,
            'discount' => 10,
        ], 0);
        $this->assertSame(1000.00, $fallback['gross_subtotal']);
        $this->assertSame(900.00, $fallback['return_amount']);
    }

    public function test_admin_regular_and_special_sales_return_views_render_editable_subtotal_columns_and_synced_js(): void
    {
        foreach ([
            [1, 'admin_user', 'http://localhost/admin/sales/sales-return'],
            [2, 'regular_user', 'http://localhost/regular/sales/sales-return'],
            [3, 'special_user', 'http://localhost/special/sales/sales-return'],
        ] as [$roleType, $roleId, $url]) {
            $html = $this->withSession(['user' => $this->makeSessionUser($roleType, $roleId)])
                ->get($url)
                ->assertStatus(200)
                ->getContent();

            $this->assertStringContainsString('id="edit-total-subtotal"', $html);
            $this->assertStringContainsString('id="edit-total-amount"', $html);
            $this->assertStringContainsString('id="btn-save-edit-return"', $html);
            $this->assertStringContainsString('<th class="p-4 text-center">Disc %</th>', $html);
            $this->assertStringContainsString('<th class="p-4 text-right">Subtotal</th>', $html);
            $this->assertStringContainsString('<th class="p-4 text-right">Return Amount</th>', $html);
        }

        foreach ([public_path('js/Sales-Return.js'), resource_path('js/Sales-Return.js')] as $jsPath) {
            $js = file_get_contents($jsPath);
            $this->assertIsString($js);
            $this->assertStringContainsString('item-subtotal-input', $js);
            $this->assertStringContainsString('edit-item-subtotal-input', $js);
            $this->assertStringContainsString('updateReturnSubtotal', $js);
            $this->assertStringContainsString('updateEditReturnSubtotal', $js);
            $this->assertStringContainsString('computeReturnLineAmounts', $js);
        }
    }

    public function test_finalize_and_edit_sales_return_persist_edited_subtotal_across_all_roles(): void
    {
        foreach ([
            [1, 'admin_user', '/admin/sales/sales-return'],
            [2, 'regular_user', '/regular/sales/sales-return'],
            [3, 'special_user', '/regular/sales/sales-return'],
        ] as [$roleType, $roleId, $routePrefix]) {
            $seed = $this->seedProductAndInvoice();
            $session = ['user' => $this->makeSessionUser($roleType, $roleId)];

            // 1. Process (Finalize) Sales Return with manually edited Subtotal = 850.00 (instead of 2 * 500 = 1000.00),
            // 10% item discount => 765.00, 5% additional discount => 726.75.
            $this->withSession($session)
                ->postJson('http://localhost' . $routePrefix . '/finalize', [
                    'returns' => [
                        [
                            'invoice_no' => $seed['invoiceNo'],
                            'customer_id' => $seed['customerId'],
                            'customer_name' => 'Test Return Customer',
                            'total_items' => 2,
                            'additional_discount' => 5,
                            'subtotal' => 765.00,
                            'total_amount' => 726.75,
                            'remarks' => 'Edited subtotal on finalize',
                            'items' => [
                                [
                                    'product_id' => $seed['productId'],
                                    'product_code' => $seed['productCode'],
                                    'part_number' => 'PN-TEST',
                                    'description' => 'Sales Return Editable Subtotal Test',
                                    'application' => '',
                                    'qty' => 2,
                                    'good_items' => 1,
                                    'remarks' => 'Custom subtotal line',
                                    'unit_price' => 500.00,
                                    'discount' => 10.00,
                                    'gross_subtotal' => 850.00,
                                    'amount' => 726.75,
                                    'additional_discount' => 5,
                                ],
                            ],
                        ],
                    ],
                ])
                ->assertStatus(200)
                ->assertJsonPath('success', true);

            $header = DB::connection('sales')->table('sales_returns')
                ->where('invoice_no', $seed['invoiceNo'])
                ->first();
            $this->assertNotNull($header);
            $this->assertSame(765.00, (float) $header->subtotal);
            $this->assertSame(726.75, (float) $header->total_amount);
            $this->assertSame(5.00, (float) $header->additional_discount_percent);
            $this->assertSame(38.25, (float) $header->additional_discount_amount);

            $itemRow = DB::connection('sales')->table('sales_return_items')
                ->where('sales_return_id', $header->id)
                ->first();
            $this->assertNotNull($itemRow);
            $this->assertSame(850.00, (float) $itemRow->subtotal);
            $this->assertSame(726.75, (float) $itemRow->return_amount);

            // 2. Edit-data returns the persisted edited subtotal and additional_discount_percent.
            $editRes = $this->withSession($session)
                ->getJson('http://localhost' . $routePrefix . '/edit-data/' . $header->id)
                ->assertStatus(200)
                ->assertJsonPath('success', true);
            $this->assertSame(850.00, (float) ($editRes->json('existing_items.0.subtotal') ?? -1));
            $this->assertSame(5.00, (float) ($editRes->json('header.additional_discount_percent') ?? -1));

            // 3. Edit Sales Return updates Subtotal to 1120.00 with 10% item discount => 1008.00, 5% addl disc => 957.60.
            $this->withSession($session)
                ->postJson('http://localhost' . $routePrefix . '/update/' . $header->id, [
                    'remarks' => 'Updated edited subtotal',
                    'items' => [
                        [
                            'selected' => true,
                            'product_id' => $seed['productId'],
                            'product_code' => $seed['productCode'],
                            'description' => 'Sales Return Editable Subtotal Test',
                            'qty' => 2,
                            'good_items' => 2,
                            'remarks' => 'Updated custom subtotal',
                            'unit_price' => 500.00,
                            'discount' => 10.00,
                            'gross_subtotal' => 1120.00,
                            'amount' => 957.60,
                        ],
                    ],
                ])
                ->assertStatus(200)
                ->assertJsonPath('success', true);

            $updatedHeader = DB::connection('sales')->table('sales_returns')->where('id', $header->id)->first();
            $updatedItem = DB::connection('sales')->table('sales_return_items')->where('sales_return_id', $header->id)->first();
            $this->assertSame(1008.00, (float) $updatedHeader->subtotal);
            $this->assertSame(957.60, (float) $updatedHeader->total_amount);
            $this->assertSame(50.40, (float) $updatedHeader->additional_discount_amount);
            $this->assertSame(1120.00, (float) $updatedItem->subtotal);
            $this->assertSame(957.60, (float) $updatedItem->return_amount);

            // 4. History-detail returns updated subtotal & return_amount for View & Print.
            $detailRes = $this->withSession($session)
                ->getJson('http://localhost' . $routePrefix . '/history-detail/' . $header->id)
                ->assertStatus(200)
                ->assertJsonPath('success', true);
            $this->assertSame(1120.00, (float) ($detailRes->json('items.0.subtotal') ?? -1));
            $this->assertSame(957.60, (float) ($detailRes->json('items.0.return_amount') ?? -1));

            // 5. Explicitly editing Subtotal to 0.00 must persist 0.00 (not snap back to qty * unit_price).
            $this->withSession($session)
                ->postJson('http://localhost' . $routePrefix . '/update/' . $header->id, [
                    'remarks' => 'Zero subtotal override',
                    'items' => [
                        [
                            'selected' => true,
                            'product_id' => $seed['productId'],
                            'product_code' => $seed['productCode'],
                            'description' => 'Sales Return Editable Subtotal Test',
                            'qty' => 2,
                            'good_items' => 1,
                            'remarks' => 'Zeroed subtotal',
                            'unit_price' => 500.00,
                            'discount' => 0.00,
                            'gross_subtotal' => 0.00,
                            'amount' => 0.00,
                        ],
                    ],
                ])
                ->assertStatus(200)
                ->assertJsonPath('success', true);

            $zeroItem = DB::connection('sales')->table('sales_return_items')->where('sales_return_id', $header->id)->first();
            $zeroHeader = DB::connection('sales')->table('sales_returns')->where('id', $header->id)->first();
            $this->assertSame(0.00, (float) $zeroItem->subtotal);
            $this->assertSame(0.00, (float) $zeroItem->return_amount);
            $this->assertSame(0.00, (float) $zeroHeader->subtotal);
            $this->assertSame(0.00, (float) $zeroHeader->total_amount);
        }
    }
}
