<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductMasterCatalogCheckboxReadOnlyTest extends TestCase
{
    /** @var array<int> */
    private array $createdProductIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Config::set('app.url', 'http://localhost');
        app('url')->forceRootUrl('http://localhost');
    }

    protected function tearDown(): void
    {
        if ($this->createdProductIds !== []) {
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

    private function makeSessionUser(int $accountType, string $userId): object
    {
        return (object) [
            'login_ID' => 9100 + $accountType,
            'account_type' => $accountType,
            'User_ID' => $userId,
            'User_First_Name' => 'Test',
            'User_Last_Name' => 'User' . $accountType,
        ];
    }

    private function createSyntheticProduct(bool $inCatalog, string $suffix): int
    {
        $code = 'TEST-CAT-' . uniqid('', true) . '-' . $suffix;
        $id = (int) DB::connection('masterlist')->table('products')->insertGetId([
            'product_code' => $code,
            'part_number' => 'PN-' . substr(md5($code), 0, 8),
            'category' => 'TEST',
            'description' => 'Catalog Checkbox View Test ' . $code,
            'unit' => 'PCS',
            'date_added' => now()->toDateString(),
            'on_hand' => 15,
            'selling_price' => 100.00,
            'price_online' => 110.00,
            'cost' => 50.00,
            'is_selected_for_report' => $inCatalog ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createdProductIds[] = $id;

        return $id;
    }

    public function test_special_user_product_master_renders_visible_view_only_catalog_checkbox_column(): void
    {
        $specialHtml = $this->withSession(['user' => $this->makeSessionUser(3, 'special_user')])
            ->get('http://localhost/special/master-list/product-master')
            ->assertStatus(200)
            ->getContent();

        $this->assertStringNotContainsString('.checkbox-col { display: none !important; }', $specialHtml);
        $this->assertStringNotContainsString('#product-tbody td:first-child { display: none !important; }', $specialHtml);
        $this->assertStringContainsString('window.productMasterCheckboxReadOnly = true;', $specialHtml);
        $this->assertStringContainsString('title="Catalog status (view only)">Catalog</th>', $specialHtml);
        $this->assertStringNotContainsString('id="select-all-checkbox"', $specialHtml);
        $this->assertStringContainsString('Catalog by Pricelist Code (View Only)', $specialHtml);

        // Admin and Regular must retain interactive catalog selection.
        foreach ([
            [1, 'admin_user', 'http://localhost/admin/masterlist/product'],
            [2, 'regular_user', 'http://localhost/regular/master-list/product-master'],
        ] as [$roleType, $roleId, $url]) {
            $html = $this->withSession(['user' => $this->makeSessionUser($roleType, $roleId)])
                ->get($url)
                ->assertStatus(200)
                ->getContent();

            $this->assertStringNotContainsString('window.productMasterCheckboxReadOnly = true;', $html);
            $this->assertStringContainsString('id="select-all-checkbox"', $html);
        }
    }

    public function test_special_user_receives_catalog_flag_and_cannot_mutate_selection(): void
    {
        $inCatalogId = $this->createSyntheticProduct(true, 'IN');
        $notInCatalogId = $this->createSyntheticProduct(false, 'OUT');

        $inCode = (string) DB::connection('masterlist')->table('products')->where('id', $inCatalogId)->value('product_code');
        $outCode = (string) DB::connection('masterlist')->table('products')->where('id', $notInCatalogId)->value('product_code');

        $specialSession = ['user' => $this->makeSessionUser(3, 'special_user')];

        // 1. Special data endpoint returns persisted catalog state for viewing.
        $resIn = $this->withSession($specialSession)
            ->getJson('http://localhost/special/master-list/product-master/data?search[productCode]=' . urlencode($inCode))
            ->assertStatus(200);
        $itemsIn = $resIn->json('pagination.data') ?? [];
        $this->assertCount(1, $itemsIn);
        $this->assertTrue((bool) ($itemsIn[0]['is_selected_for_report'] ?? false));

        $resOut = $this->withSession($specialSession)
            ->getJson('http://localhost/special/master-list/product-master/data?search[productCode]=' . urlencode($outCode))
            ->assertStatus(200);
        $itemsOut = $resOut->json('pagination.data') ?? [];
        $this->assertCount(1, $itemsOut);
        $this->assertFalse((bool) ($itemsOut[0]['is_selected_for_report'] ?? true));

        // 2. Special User cannot mutate catalog selection via special OR admin endpoint.
        $this->withSession($specialSession)
            ->postJson('http://localhost/special/master-list/product-master/select', [
                'id' => $inCatalogId,
                'is_selected' => false,
            ])
            ->assertStatus(403);

        $this->withSession($specialSession)
            ->postJson('http://localhost/admin/masterlist/product/select', [
                'id' => $notInCatalogId,
                'is_selected' => true,
            ])
            ->assertStatus(403);

        $this->assertSame(1, (int) DB::connection('masterlist')->table('products')->where('id', $inCatalogId)->value('is_selected_for_report'));
        $this->assertSame(0, (int) DB::connection('masterlist')->table('products')->where('id', $notInCatalogId)->value('is_selected_for_report'));

        // 3. Admin and Regular retain full ability to toggle selection.
        $this->withSession(['user' => $this->makeSessionUser(1, 'admin_user')])
            ->postJson('http://localhost/admin/masterlist/product/select', [
                'id' => $notInCatalogId,
                'is_selected' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertSame(1, (int) DB::connection('masterlist')->table('products')->where('id', $notInCatalogId)->value('is_selected_for_report'));

        $this->withSession(['user' => $this->makeSessionUser(2, 'regular_user')])
            ->postJson('http://localhost/regular/master-list/product-master/select', [
                'id' => $notInCatalogId,
                'is_selected' => false,
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertSame(0, (int) DB::connection('masterlist')->table('products')->where('id', $notInCatalogId)->value('is_selected_for_report'));
    }

    public function test_product_master_js_enforces_read_only_checkbox_mode_consistently(): void
    {
        $publicJs = file_get_contents(public_path('js/product_master_list.js'));
        $resourcesJs = file_get_contents(resource_path('js/product_master_list.js'));

        $this->assertIsString($publicJs);
        $this->assertIsString($resourcesJs);
        $this->assertSame($publicJs, $resourcesJs);
        $this->assertStringContainsString('window.productMasterCheckboxReadOnly', $publicJs);
        $this->assertStringContainsString('catalog-readonly-checkbox', $publicJs);
    }
}
