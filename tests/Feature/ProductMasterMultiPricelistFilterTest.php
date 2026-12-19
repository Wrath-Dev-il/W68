<?php

namespace Tests\Feature;

use App\Exports\ProductPriceListExport;
use App\Models\Login;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductMasterMultiPricelistFilterTest extends TestCase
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
                    ->table('product_price_codes')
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
        $user->login_ID = 9200 + $accountType;

        return $user;
    }

    private function createSelectedProduct(
        string $code,
        ?string $pricelistCode = null,
        ?string $pricelistCode2 = null,
        ?string $childPriceCode = null
    ): int {
        $id = (int) DB::connection('masterlist')->table('products')->insertGetId([
            'product_code' => $code,
            'part_number' => 'PN-' . substr(md5($code), 0, 8),
            'category' => 'MULTIPL-BRAND',
            'description' => 'Multi Pricelist Filter Test ' . $code,
            'unit' => 'PCS',
            'date_added' => now()->toDateString(),
            'on_hand' => 10,
            'selling_price' => 125.00,
            'price_online' => 135.00,
            'cost' => 60.00,
            'pricelist_code' => $pricelistCode,
            'pricelist_code2' => $pricelistCode2,
            'is_selected_for_report' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createdProductIds[] = $id;

        if ($childPriceCode !== null && $childPriceCode !== '') {
            DB::connection('masterlist')->table('product_price_codes')->insert([
                'product_id' => $id,
                'price_code' => $childPriceCode,
                'selling_price' => 125.00,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $id;
    }

    public function test_admin_and_regular_product_master_render_multi_pricelist_filter_controls_and_synced_assets(): void
    {
        foreach ([
            [1, 'admin_user', 'http://localhost/admin/masterlist/product'],
            [2, 'regular_user', 'http://localhost/regular/master-list/product-master'],
        ] as [$roleType, $roleId, $url]) {
            $html = $this->withSession(['user' => $this->makeSessionUser($roleType, $roleId)])
                ->get($url)
                ->assertStatus(200)
                ->getContent();

            $this->assertStringContainsString('id="report-filter-pricelist-code-combobox"', $html);
            $this->assertStringContainsString('id="report-filter-pricelist-code-toggle"', $html);
            $this->assertStringContainsString('id="report-filter-pricelist-selected-tags"', $html);
        }

        $publicJs = file_get_contents(public_path('js/product_master_list.js'));
        $resourcesJs = file_get_contents(resource_path('js/product_master_list.js'));
        $this->assertIsString($publicJs);
        $this->assertSame($publicJs, $resourcesJs);
        $this->assertStringContainsString('report-filter-pricelist-checkbox', $publicJs);
        $this->assertStringContainsString("params.append('pricelist_codes[]', code)", $publicJs);
        $this->assertStringContainsString('toggleVisibleReportPricelistOptions', $publicJs);

        $publicCss = file_get_contents(public_path('css/product_master_list.css'));
        $resourcesCss = file_get_contents(resource_path('css/product_master_list.css'));
        $this->assertIsString($publicCss);
        $this->assertSame($publicCss, $resourcesCss);
        $this->assertStringContainsString('.report-filter-option-checkbox', $publicCss);
    }

    public function test_multiple_pricelist_codes_filter_catalog_pricelist_and_export_for_admin_and_regular(): void
    {
        $suffix = strtoupper(substr(md5((string) microtime(true)), 0, 6));
        $plA = 'PL-MULTI-A-' . $suffix;
        $plB = 'PL-MULTI-B-' . $suffix;
        $plC = 'PL-MULTI-C-' . $suffix;
        $plAExtra = $plA . '0'; // Must NOT match when exact checkbox $plA is checked.
        $plExcluded = 'PL-EXCLUDED-' . $suffix;

        $codeA = 'TEST-MPL-A-' . $suffix;
        $codeB = 'TEST-MPL-B-' . $suffix;
        $codeC = 'TEST-MPL-C-' . $suffix;
        $codeAExtra = 'TEST-MPL-A0-' . $suffix;
        $codeExcluded = 'TEST-MPL-EX-' . $suffix;

        $this->createSelectedProduct($codeA, $plA, null, null);
        $this->createSelectedProduct($codeB, null, $plB, null);
        $this->createSelectedProduct($codeC, null, null, $plC);
        $this->createSelectedProduct($codeAExtra, $plAExtra, null, null);
        $this->createSelectedProduct($codeExcluded, $plExcluded, null, null);

        $queryString = http_build_query([
            'pricelist_codes' => [$plA, $plB, $plC],
        ]);

        foreach ([
            [1, 'admin_user', '/admin/masterlist/product'],
            [2, 'regular_user', '/regular/master-list/product-master'],
        ] as [$roleType, $roleId, $prefix]) {
            $session = ['user' => $this->makeSessionUser($roleType, $roleId)];

            // 1. selected-filters returns all candidate pricelist codes.
            $filtersRes = $this->withSession($session)
                ->getJson('http://localhost' . $prefix . '/selected-filters')
                ->assertStatus(200)
                ->assertJsonPath('success', true);
            $codes = $filtersRes->json('filters.pricelist_codes') ?? [];
            $this->assertContains($plA, $codes);
            $this->assertContains($plB, $codes);
            $this->assertContains($plC, $codes);

            // 2. Price List Catalog filters by multiple selected pricelist_codes[].
            $catalogHtml = $this->withSession($session)
                ->get('http://localhost' . $prefix . '/catalog?' . $queryString)
                ->assertStatus(200)
                ->getContent();
            $this->assertStringContainsString($codeA, $catalogHtml);
            $this->assertStringContainsString($codeB, $catalogHtml);
            $this->assertStringContainsString($codeC, $catalogHtml);
            $this->assertStringNotContainsString($codeAExtra, $catalogHtml);
            $this->assertStringNotContainsString($codeExcluded, $catalogHtml);

            // 3. Price List Content filters by multiple selected pricelist_codes[] and preserves export query.
            $priceListHtml = $this->withSession($session)
                ->get('http://localhost' . $prefix . '/price-list?' . $queryString)
                ->assertStatus(200)
                ->getContent();
            $this->assertStringContainsString($codeA, $priceListHtml);
            $this->assertStringContainsString($codeB, $priceListHtml);
            $this->assertStringContainsString($codeC, $priceListHtml);
            $this->assertStringNotContainsString($codeAExtra, $priceListHtml);
            $this->assertStringNotContainsString($codeExcluded, $priceListHtml);
            $this->assertStringContainsString('pricelist_codes', $priceListHtml);

            // 4. Legacy single-term LIKE fallback still matches substring searches (e.g. $plA matches $plAExtra too).
            $legacyHtml = $this->withSession($session)
                ->get('http://localhost' . $prefix . '/price-list?' . http_build_query(['pricelist_code' => $plA]))
                ->assertStatus(200)
                ->getContent();
            $this->assertStringContainsString($codeA, $legacyHtml);
            $this->assertStringContainsString($codeAExtra, $legacyHtml);
            $this->assertStringNotContainsString($codeB, $legacyHtml);

            // 5. Excel export endpoint responds cleanly for both roles with multiple pricelist_codes[].
            $this->withSession($session)
                ->get('http://localhost' . $prefix . '/price-list/export-excel?' . $queryString)
                ->assertStatus(200);
        }

        // 6. Export collection contains strictly the 3 checked pricelist codes.
        $exportRows = (new ProductPriceListExport([
            'pricelist_codes' => [$plA, $plB, $plC],
        ]))->collection();
        $productCodesInExport = $exportRows->pluck(0)->all();
        $this->assertContains($codeA, $productCodesInExport);
        $this->assertContains($codeB, $productCodesInExport);
        $this->assertContains($codeC, $productCodesInExport);
        $this->assertNotContains($codeAExtra, $productCodesInExport);
        $this->assertNotContains($codeExcluded, $productCodesInExport);
    }
}
