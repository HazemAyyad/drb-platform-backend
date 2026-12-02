<?php

namespace Tests\Feature\Phase9;

use App\Models\Product;
use App\Models\User;
use App\Services\InventoryCostingService;
use App\Services\Platform\StockExportFiles;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class InventoryWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $imageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageRoot = 'F:/retail-platform-build-cache/product-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->imageRoot.'/files');
        config()->set('tenant_operations.backup_root', $this->imageRoot.'/backups');
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('categories')->insert(['id' => 1, 'nameAr' => 'Synthetic stock category',
                    'nameEng' => 'Synthetic stock category', 'nameAbree' => 'Synthetic stock category']);
                Product::withoutEvents(function () {
                    $product = Product::findOrFail(1);
                    $product->forceFill(['stock' => 0])->save();
                    app(InventoryCostingService::class)->addOwnedStock($product, 10, 28, 'شيكل', 'opening_stock', null);
                });
            });
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->imageRoot) && is_dir($this->imageRoot)) {
                $resolved = str_replace('\\', '/', realpath($this->imageRoot));
                if (! preg_match('~^F:/retail-platform-build-cache/product-media-tests/[a-f0-9-]{36}$~D', $resolved)
                    || is_link($this->imageRoot)) {
                    throw new \LogicException('Unsafe product-media fixture cleanup.');
                }
                File::deleteDirectory($resolved);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function productUpload(array $data, string $key, ?UploadedFile $file = null, string $path = 'create/product', array $extraFiles = [])
    {
        $this->flushHeaders();

        return $this->call('POST', '/api/'.$path, array_replace_recursive($data, $extraFiles), [],
            $file ? ['normal_images' => [$file]] : [], ['HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_STORE_ID' => $this->stores['a']->id,
                'HTTP_X_OPERATION_ID' => $key]);
    }

    private function productBody(array $replace = []): array
    {
        return array_replace(['nameAr' => 'Synthetic new product', 'descriptionAr' => 'Synthetic product details',
            'normailPrice' => 60, 'wholesalePrice' => 45, 'discount' => 0, 'min_stock' => 1, 'is_sold_with_paper' => 0,
            'category_id' => 1, 'save_scope' => 'full', 'isShow' => 1, 'opening_stock' => 1, 'opening_quantity' => 10,
            'opening_unit_cost' => 28, 'opening_currency' => 'شيكل', 'minimum_sale_quantity' => 5,
            'wholesale_enabled' => 1, 'wholesale_min_quantity' => 10, 'wholesale_eligibility' => 'everyone'], $replace);
    }

    public function test_product_creation_publishes_only_to_its_own_store_and_replays_without_duplicate_assets_or_stock(): void
    {
        Http::fake();
        config()->set('store.domain', 'https://legacy.invalid');
        config()->set('store.email', 'synthetic@example.test');
        config()->set('store.password', 'synthetic-only');
        config()->set('store.sync_on_product_edit', true);
        $key = (string) Str::uuid();
        $body = $this->productBody();
        $file = UploadedFile::fake()->image('product.png', 4, 4);
        $first = $this->productUpload($body, $key, $file)->assertOk();
        $this->assertSame('success', $first->json('status'), $first->getContent());
        $first->assertJsonPath('store_sync.published', true);
        $id = $first->json('product_id');
        $this->productUpload($body, $key, $file)->assertJsonPath('product_id', $id);
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id='.(int) $id)->fetchColumn());
        $listing = $this->anchors['a']->query('SELECT * FROM online_store_listings WHERE product_id='.(int) $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('published', $listing['status']);
        $this->assertSame(5, (int) $listing['minimum_sale_quantity']);
        $this->assertSame(10, (int) $listing['wholesale_min_quantity']);
        $catalog = $this->getStore('a', 'catalog')->assertOk();
        $row = collect($catalog->json('rows'))->firstWhere('productId', $id);
        $this->assertNotNull($row);
        $image = $row['storefrontMedia'][0]['path'];
        $this->flushHeaders();
        $this->get('/'.$image, ['X-Store-ID' => $this->stores['a']->id])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get(str_replace('store-a', 'store-b', '/'.$image), ['X-Store-ID' => $this->stores['b']->id])->assertNotFound();
        $this->assertCount(1, File::allFiles($this->imageRoot.'/files'));
        $details = $this->operation('get/product/details', ['product_id' => $id], '')->assertOk();
        $privateUrl = $details->json('product.product_normalImages.0');
        $this->assertStringContainsString('/api/platform-media/', $privateUrl);
        $this->flushHeaders();
        $this->get($privateUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
        Http::assertNothingSent();
    }

    private function operation(string $path, array $body, string $key)
    {
        $this->flushHeaders();

        return $this->postJson('/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens['a'],
            'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => $key]);
    }

    public function test_count_adjustment_and_cost_revaluation_are_replay_safe_and_tenant_local(): void
    {
        $body = ['product_id' => 1, 'actual_quantity' => 12, 'unit_cost' => 30, 'currency' => 'شيكل', 'reason' => 'Synthetic count'];
        $key = (string) Str::uuid();
        $first = $this->operation('product/stock/adjust', $body, $key)->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(340.0, (float) $first->json('inventory.inventory_value'));
        $this->operation('product/stock/adjust', $body, $key)->assertJsonPath('status', 'success');
        $this->operation('product/stock/adjust', [...$body, 'actual_quantity' => 14], $key)->assertStatus(409);
        $this->assertSame(12, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['b']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM inventory_adjustments')->fetchColumn());
        $key = (string) Str::uuid();
        $revalue = ['product_id' => 1, 'new_unit_cost' => 40, 'currency' => 'شيكل', 'reason' => 'Synthetic revaluation'];
        $first = $this->operation('product/inventory/revalue', $revalue, $key)->assertJsonPath('status', 'success');
        $this->assertSame(480.0, (float) $first->json('inventory.inventory_value'));
        $this->operation('product/inventory/revalue', $revalue, $key)->assertJsonPath('adjustment.id', $first->json('adjustment.id'));
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM inventory_adjustments')->fetchColumn());
        $this->assertSame(12, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM inventory_adjustments')->fetchColumn());
        $this->operation('product/inventory/summary', ['product_id' => 1], '')->assertJsonPath('status', 'success');
    }

    public function test_full_product_edit_replaces_its_main_image_once_and_soft_deletion_hides_the_listing(): void
    {
        Http::fake();
        $body = $this->productBody();
        $created = $this->productUpload($body, (string) Str::uuid(), UploadedFile::fake()->image('first.png', 4, 4));
        $this->assertSame('success', $created->json('status'), $created->getContent());
        $id = (int) $created->json('product_id');
        $oldImage = (int) $this->anchors['a']->query('SELECT id FROM normal_image_products WHERE itemId='.$id)->fetchColumn();
        $edit = [...$body, 'product_id' => $id, 'nameAr' => 'Synthetic edited product', 'opening_stock' => 0,
            'delete_normal_image_ids' => [$oldImage]];
        $key = (string) Str::uuid();
        $file = UploadedFile::fake()->image('replacement.png', 5, 5);
        $first = $this->productUpload($edit, $key, $file, 'update/product/full')->assertJsonPath('status', 'success')
            ->assertJsonPath('store_sync.published', true);
        $this->productUpload($edit, $key, $file, 'update/product/full')->assertJsonPath('product_id', $id);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM normal_image_products WHERE itemId='.$id)->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id='.$id)->fetchColumn());
        $this->assertSame('Synthetic edited product', $this->anchors['a']->query('SELECT nameAr FROM products WHERE id='.$id)->fetchColumn());
        $row = collect($this->getStore('a', 'catalog')->assertOk()->json('rows'))->firstWhere('productId', $id);
        $this->assertNotNull($row);
        $this->assertSame('Synthetic edited product', $row['nameAr']);
        $this->assertCount(1, $row['storefrontMedia']);
        $deleteKey = (string) Str::uuid();
        $this->operation('delete/products', ['product_ids' => [$id]], $deleteKey)->assertJsonPath('deleted', 1);
        $this->operation('delete/products', ['product_ids' => [$id]], $deleteKey)->assertJsonPath('deleted', 1);
        $this->assertNotNull($this->anchors['a']->query('SELECT deleted_at FROM products WHERE id='.$id)->fetchColumn());
        $this->assertNull(collect($this->getStore('a', 'catalog')->assertOk()->json('rows'))->firstWhere('productId', $id));
        Http::assertNothingSent();
    }

    public function test_failed_product_policy_rolls_back_rows_without_deleting_a_shared_catalog_image(): void
    {
        $file = UploadedFile::fake()->image('shared.png', 4, 4);
        $good = $this->productUpload($this->productBody(), (string) Str::uuid(), $file);
        $this->assertSame('success', $good->json('status'), $good->getContent());
        $before = array_map(fn ($row) => hash_file('sha256', $row->getPathname()), File::allFiles($this->imageRoot.'/files'));
        $failed = $this->productUpload($this->productBody(['nameAr' => 'Synthetic invalid product', 'minimum_sale_quantity' => 0]),
            (string) Str::uuid(), $file)->assertJsonPath('status', 'error');
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame($before, array_map(fn ($row) => hash_file('sha256', $row->getPathname()), File::allFiles($this->imageRoot.'/files')));
        $this->productUpload($this->productBody(['nameAr' => 'Another invalid product', 'minimum_sale_quantity' => 0]),
            (string) Str::uuid(), UploadedFile::fake()->image('new.png', 5, 5))->assertJsonPath('status', 'error');
        $this->assertCount(1, File::allFiles($this->imageRoot.'/files'));
    }

    public function test_variant_images_and_opening_costs_publish_with_their_own_product_identity(): void
    {
        Http::fake();
        $body = $this->productBody(['sizes' => [['size' => 'M', 'color_sizes' => [
            ['colorAr' => 'Synthetic blue', 'colorEn' => 'Blue', 'normailPrice' => 60, 'opening_quantity' => 6,
                'opening_unit_cost' => 28, 'opening_currency' => 'شيكل'],
            ['colorAr' => 'Synthetic red', 'colorEn' => 'Red', 'normailPrice' => 60, 'opening_quantity' => 4,
                'opening_unit_cost' => 30, 'opening_currency' => 'شيكل'],
        ]]]]);
        $files = ['sizes' => [['color_sizes' => [['image' => UploadedFile::fake()->image('blue.png', 4, 4)]]]]];
        $created = $this->productUpload($body, (string) Str::uuid(), extraFiles: $files);
        $this->assertSame('success', $created->json('status'), $created->getContent());
        $created->assertJsonPath('store_sync.published', true);
        $id = (int) $created->json('product_id');
        $this->assertSame(10, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id='.$id)->fetchColumn());
        $this->operation('product/inventory/summary', ['product_id' => $id], '')->assertJsonPath('status', 'success')
            ->assertJsonPath('inventory.has_variants', true)->assertJsonPath('inventory.inventory_value', 288);
        $row = collect($this->getStore('a', 'catalog')->assertOk()->json('rows'))->firstWhere('productId', $id);
        $this->assertNotNull($row);
        $this->assertSame('variant', $row['storefrontMedia'][0]['source_type']);
        $this->assertSame(5, (int) $row['minimum_sale_quantity']);
        Http::assertNothingSent();
    }

    public function test_a_manager_cannot_activate_owner_sales_policy_through_product_creation(): void
    {
        $this->memberships['a']->update(['role' => 'manager']);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->productUpload($this->productBody(), (string) Str::uuid(), UploadedFile::fake()->image('photo.png', 4, 4))
            ->assertForbidden()->assertJsonPath('code', 'store_owner_required');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_closeouts_combinations_and_offers_keep_stock_effects_replay_safe(): void
    {
        $key = (string) Str::uuid();
        $this->operation('add/product/to/closeouts', ['product_id' => 1], $key)->assertJsonPath('status', 'success');
        $this->operation('add/product/to/closeouts', ['product_id' => 1], $key)->assertJsonPath('status', 'success');
        $closeout = (int) $this->anchors['a']->query('SELECT id FROM closeouts LIMIT 1')->fetchColumn();
        $this->operation('archive/closeout', ['closeout_id' => $closeout], (string) Str::uuid())->assertJsonPath('status', 'success');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM closeouts')->fetchColumn());
        $created = $this->productUpload($this->productBody(['opening_stock' => 0]), (string) Str::uuid());
        $created->assertJsonPath('status', 'success');
        $main = $created->json('product_id');
        $key = (string) Str::uuid();
        $body = ['main_product_id' => $main, 'added_products' => [['product_id' => 1, 'quantity' => 2]]];
        $this->operation('add/combination', $body, $key)->assertJsonPath('status', 'success');
        $this->operation('add/combination', $body, $key)->assertJsonPath('status', 'success');
        $this->assertSame(8, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['b']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM combinations')->fetchColumn());
        $key = (string) Str::uuid();
        $offer = ['name' => 'Synthetic offer', 'price' => 90, 'package_quantity' => 3, 'items' => [['product_id' => 1, 'quantity' => 2]]];
        $first = $this->operation('offer/packages', $offer, $key)->assertJsonPath('status', 'success');
        $id = $first->json('package.id');
        $this->operation('offer/packages', $offer, $key)->assertJsonPath('package.id', $id);
        $this->operation('offer/packages/update', ['offer_package_id' => $id, 'price' => 80], (string) Str::uuid())->assertJsonPath('status', 'success');
        $this->operation('offer/packages/delete', ['offer_package_id' => $id], (string) Str::uuid())->assertJsonPath('status', 'success');
        $this->assertSame(8, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
    }

    public function test_offer_image_and_excel_export_use_owned_media(): void
    {
        $this->productUpload($this->productBody(), (string) Str::uuid(), UploadedFile::fake()->image('catalog.png', 4, 4))
            ->assertJsonPath('status', 'success');
        $this->flushHeaders();
        $first = $this->call('POST', '/api/offer/packages', ['name' => 'Synthetic offer image', 'price' => 90,
            'package_quantity' => 3, 'items' => [['product_id' => 1, 'quantity' => 2]]], [],
            ['image' => UploadedFile::fake()->image('offer.png', 4, 4)], ['HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])
            ->assertJsonPath('status', 'success');
        $url = $first->json('package.image');
        $this->assertStringContainsString('/PublicProductImages/', $url);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $export = $this->getJson('/api/products/export-csv', ['Authorization' => 'Bearer '.$this->tokens['a']])
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $xlsx = $this->imageRoot.'/result.xlsx';
        file_put_contents($xlsx, $export->getContent());
        $archive = new \ZipArchive;
        $this->assertTrue($archive->open($xlsx));
        $names = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $names[] = $archive->getNameIndex($i);
        }
        $this->assertNotEmpty(array_filter($names, fn ($name) => str_starts_with($name, 'xl/media/')));
        $archive->close();
    }

    public function test_csv_preview_is_read_only_and_import_never_overwrites_inventory_or_cost(): void
    {
        $csv = "product_id,product_name,retail_price,wholesale_price,quantity,cost_price\n1,Synthetic import,70,50,999,1\n,Synthetic new import,90,60,555,2\n";
        $upload = function (string $path, string $key) use ($csv) {
            $this->flushHeaders();

            return $this->call('POST', '/api/'.$path, [], [], ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)],
                ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_OPERATION_ID' => $key]);
        };
        $upload('products/import-csv/preview', '')->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('changes_count', 2);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $key = (string) Str::uuid();
        $upload('products/import-csv', $key)->assertJsonPath('status', 'success')->assertJsonPath('updated', 2);
        $upload('products/import-csv', $key)->assertJsonPath('updated', 2);
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=2')->fetchColumn());
        $this->assertSame(28.0, (float) $this->anchors['a']->query('SELECT unit_cost FROM inventory_cost_layers WHERE product_id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_expired_zip_budget_marks_export_failed_and_removes_partial_archive(): void
    {
        $this->productUpload($this->productBody(),(string)Str::uuid(),UploadedFile::fake()->image('slow.png',4,4))->assertJsonPath('status','success');
        $id=$this->operation('products/images-zip-exports',[],(string)Str::uuid())->assertStatus(202)->json('export.id');
        config()->set('platform_runtime.zip_budget_seconds',1);
        $pause=DB::listen(function($query){ if(str_contains($query->sql,'from "products"') && str_contains($query->sql,'order by')) usleep(1100000); });
        try { app(TenantExecution::class)->run($this->stores['a'],fn()=>app(StockExportFiles::class)->processPending()); $this->fail(); }
        catch(\RuntimeException $error){ $this->assertSame('platform_zip_budget_exceeded',$error->getMessage()); }
        $row=$this->anchors['a']->query('SELECT status,error_message FROM stock_image_exports WHERE id='.(int)$id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('failed',$row['status']);
        $this->assertStringContainsString('مجموعة منتجات أصغر',$row['error_message']);
        $this->assertSame([],glob($this->imageRoot.'/files/tenants/'.$this->stores['a']->id.'/private/stock-image-exports/*.zip'));
    }

    public function test_zip_job_only_builds_new_owned_exports_and_cannot_delete_imported_paths(): void
    {
        $this->productUpload($this->productBody(), (string) Str::uuid(), UploadedFile::fake()->image('zip.png', 4, 4))
            ->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $first = $this->operation('products/images-zip-exports', [], $key)->assertStatus(202)->assertJsonPath('status', 'success');
        $id = $first->json('export.id');
        $this->operation('products/images-zip-exports', [], $key)->assertStatus(202)->assertJsonPath('export.id', $id);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM stock_image_exports')->fetchColumn());
        app(TenantExecution::class)->run($this->stores['a'], function () {
            DB::table('stock_image_exports')->insert(['id' => 99, 'status' => 'pending', 'filters' => '{}']);
            app(StockExportFiles::class)->processPending();
        });
        $row = $this->anchors['a']->query('SELECT * FROM stock_image_exports WHERE id='.(int) $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('completed', $row['status']);
        $this->assertSame(1, (int) $row['images_added']);
        $this->assertSame('pending', $this->anchors['a']->query('SELECT status FROM stock_image_exports WHERE id=99')->fetchColumn());
        $this->assertStringStartsWith($this->imageRoot.'/files/tenants/'.$this->stores['a']->id.'/private/', str_replace('\\', '/', $row['file_path']));
        $this->flushHeaders();
        $this->get('/api/products/images-zip-exports/'.$id.'/download', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertOk();
        $this->flushHeaders();
        $this->deleteJson('/api/products/images-zip-exports/'.$id, [], ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => (string) Str::uuid()])
            ->assertJsonPath('status', 'success');
        $this->assertFileDoesNotExist($row['file_path']);
        $this->anchors['a']->exec("UPDATE stock_image_exports SET status='completed',file_path='C:/unowned.zip' WHERE id=99");
        $this->flushHeaders();
        $this->deleteJson('/api/products/images-zip-exports/99', [], ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => (string) Str::uuid()])->assertNotFound();
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM stock_image_exports')->fetchColumn());
        Http::assertNothingSent();
    }
}
