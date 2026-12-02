<?php

namespace App\Services;

use App\Models\Image3dProduct;
use App\Models\InventoryAdjustment;
use App\Models\InventoryCostLayer;
use App\Models\NormalImageProduct;
use App\Models\Product;
use App\Models\ProductStockMovement;
use App\Models\Size;
use App\Models\SizeColor;
use App\Models\SubCategoryProduct;
use App\Models\ViewImageProduct;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * منطق مشترك: إنشاء/تعديل منتج (نموذج الاختبار + API).
 */
class ProductFormService
{
    public function __construct(
        private readonly StoreManageItemService $storeManageItemService,
        private readonly ProductTagService $productTagService,
        private readonly ProductStockService $productStockService,
        private readonly InventoryCostingService $inventoryCostingService,
    ) {}

    /**
     * قواعد التحقق نفس صفحة الاختبار.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validateForm(Request $request, bool $forEdit): array
    {
        $purchaseCreate = ! $forEdit
            && $request->boolean('purchase_context')
            && ! $this->wantsStoreSync($request);

        $rules = [
            'nameAr' => ['required', 'string', 'max:500'],
            'nameEng' => ['nullable', 'string', 'max:500'],
            'nameAbree' => ['nullable', 'string', 'max:500'],
            'descriptionAr' => ['required', 'string'],
            'descriptionEng' => ['nullable', 'string'],
            'descriptionAbree' => ['nullable', 'string'],
            'manufactureYear' => ['nullable', 'integer', 'min:0', 'max:2100'],
            'discount' => ['required', 'numeric', 'min:0'],
            'normailPrice' => ['required', 'numeric', 'min:0'],
            'wholesalePrice' => ['nullable', 'numeric', 'min:0'],
            'rate' => ['nullable', 'numeric', 'min:0'],
            'isShow' => ['nullable', 'boolean'],
            'isNewItem' => ['nullable', 'boolean'],
            'isMoreSales' => ['nullable', 'boolean'],
            'model' => ['nullable', 'string', 'max:255'],
            'min_stock' => ['required', 'numeric', 'min:0'],
            'is_sold_with_paper' => ['required', 'in:0,1'],
            'min_sale_price' => ['nullable', 'numeric', 'min:0'],
            'rotation_date' => ['nullable', 'numeric', 'min:0'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'opening_stock' => ['nullable', 'boolean'],
            'opening_quantity' => ['nullable', 'integer', 'min:1'],
            'opening_unit_cost' => ['nullable', 'numeric', 'min:0'],
            'opening_currency' => ['nullable', 'string', 'max:10'],
            'opening_notes' => ['nullable', 'string', 'max:1000'],
            'category_id' => [$purchaseCreate ? 'nullable' : 'required', 'integer', 'exists:categories,id'],
            'sub_categories' => ['nullable', 'array'],
            'sub_categories.*' => ['integer', 'exists:sub_categories,id'],
            'sizes' => ['nullable', 'array'],
            'sizes.*.id' => ['nullable', 'integer', 'exists:sizes,id'],
            'sizes.*.size' => ['nullable', 'string', 'max:50'],
            'sizes.*.color_sizes' => ['nullable', 'array'],
            'sizes.*.color_sizes.*.id' => ['nullable', 'integer', 'exists:size_colors,id'],
            'sizes.*.color_sizes.*.colorAr' => ['nullable', 'string', 'max:100'],
            'sizes.*.color_sizes.*.colorEn' => ['nullable', 'string', 'max:100'],
            'sizes.*.color_sizes.*.colorAbbr' => ['nullable', 'string', 'max:100'],
            'sizes.*.color_sizes.*.normailPrice' => ['nullable', 'numeric', 'min:0'],
            'sizes.*.color_sizes.*.opening_quantity' => ['nullable', 'integer', 'min:0'],
            'sizes.*.color_sizes.*.opening_unit_cost' => ['nullable', 'numeric', 'min:0'],
            'sizes.*.color_sizes.*.opening_currency' => ['nullable', 'string', 'max:10'],
            'sizes.*.color_sizes.*.opening_notes' => ['nullable', 'string', 'max:1000'],
            'sizes.*.color_sizes.*.image' => ['nullable', 'image', 'max:10240'],
            'sizes.*.color_sizes.*.delete_image' => ['nullable', 'boolean'],
            'video' => ['nullable', 'file', 'mimes:mp4,mov,avi,webm', 'max:51200'],
            'normal_images.*' => ['nullable', 'image', 'max:10240'],
            'three_d_images.*' => ['nullable', 'image', 'max:10240'],
            'view_images.*' => ['nullable', 'image', 'max:10240'],
            'save_scope' => ['required', 'in:full,local_only'],
            'delete_normal_image_ids' => ['nullable', 'array'],
            'delete_normal_image_ids.*' => ['integer'],
            'delete_view_image_ids' => ['nullable', 'array'],
            'delete_view_image_ids.*' => ['integer'],
            'delete_three_d_image_ids' => ['nullable', 'array'],
            'delete_three_d_image_ids.*' => ['integer'],
            'delete_video' => ['nullable', 'boolean'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'exists:product_tags,id'],
            'store_section_id' => ['nullable', 'integer', 'exists:store_sections,id'],
        ];

        if ($forEdit) {
            $rules['product_id'] = ['required', 'exists:products,id'];
        }

        return $request->validate($rules);
    }

    public function wantsStoreSync(Request $request): bool
    {
        return config('platform.mode') !== 'platform' && $request->input('save_scope', 'full') === 'full';
    }

    /**
     * @param  callable|null  $step  function (string $message, array $context = []): void
     * @return array<string, mixed>
     */
    public function create(Request $request, ?callable $step = null): array
    {
        $validated = $this->validateForm($request, false);
        $trace = $this->makeTracer($step);

        $nameAr = $validated['nameAr'];
        $nameEng = ! empty($validated['nameEng'] ?? null) ? $validated['nameEng'] : $nameAr;
        $nameAbree = ! empty($validated['nameAbree'] ?? null) ? $validated['nameAbree'] : $nameAr;

        $insert = [
            'category_id' => isset($validated['category_id']) ? (int) $validated['category_id'] : null,
            'nameAr' => $nameAr,
            'nameEng' => $nameEng,
            'nameAbree' => $nameAbree,
            'descriptionAr' => $validated['descriptionAr'],
            'descriptionEng' => $validated['descriptionEng'] ?? $validated['descriptionAr'],
            'descriptionAbree' => $validated['descriptionAbree'] ?? $validated['descriptionAr'],
            'min_stock' => $validated['min_stock'],
            'normailPrice' => $validated['normailPrice'],
            'wholesalePrice' => $validated['wholesalePrice'] ?? 0,
            'discount' => $validated['discount'],
            'is_sold_with_paper' => (int) $validated['is_sold_with_paper'],
            'manufactureYear' => $validated['manufactureYear'] ?? 0,
            'rate' => $validated['rate'] ?? 4,
            'isShow' => $request->boolean('isShow'),
            'isNewItem' => $request->boolean('isNewItem'),
            'isMoreSales' => $request->boolean('isMoreSales'),
            'model' => $validated['model'] ?? '',
            'stock' => 0,
            'userIdAdd' => $request->user()?->id,
            'dateAdd' => now(),
        ];

        if ($request->filled('min_sale_price')) {
            $insert['min_sale_price'] = $validated['min_sale_price'];
        }
        if ($request->filled('rotation_date')) {
            $insert['rotation_date'] = $validated['rotation_date'];
        }
        if ($request->filled('price')) {
            $insert['price'] = $validated['price'];
        }
        $this->applyStoreLocationToPayload($insert, $request);

        $virtual = new Product($insert);
        $virtual->id = 0;

        $subIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->input('sub_categories', [])),
            fn (int $id) => $id > 0
        )));
        $virtual->setRelation('subCategories', collect($subIds)->map(
            fn (int $sid) => new SubCategoryProduct([
                'product_id' => 0,
                'sub_category_id' => $sid,
            ])
        ));

        $this->attachUnsavedSizesFromRequest($virtual, $request);

        $localOnly = ! $this->wantsStoreSync($request);
        $trace('طلب إنشاء منتج', ['save_scope' => $validated['save_scope'], 'local_only' => $localOnly]);

        if ($localOnly) {
            $newId = (int) ((config('platform.mode') === 'platform' ? Product::withTrashed() : Product::query())->max('id') ?? 0) + 1;
            if (Product::query()->where('id', $newId)->exists()) {
                return [
                    'success' => false,
                    'reason' => 'id_conflict',
                    'message' => 'تعارض في رقم المنتج، أعد المحاولة.',
                ];
            }

            Product::query()->create(array_merge($insert, ['id' => $newId]));
            $this->recordProductLifecycleMovement(
                Product::query()->findOrFail($newId),
                ProductStockMovement::TYPE_PRODUCT_CREATE,
                'تم إنشاء المنتج',
                $request->user()?->id,
                'product_create',
            );
            $trace('تم إنشاء المنتج محلياً (بدون متجر)', ['product_id' => $newId]);

            foreach ($subIds as $sid) {
                SubCategoryProduct::create([
                    'product_id' => $newId,
                    'sub_category_id' => $sid,
                ]);
            }
            $sizesInput = array_values(array_filter(
                $request->input('sizes', []),
                fn ($r) => is_array($r) && (! empty($r['size']) || ! empty($r['id']))
            ));
            $this->replaceSizesFromTestForm($sizesInput, $newId);
            $this->applySizeColorImagesFromRequest($request, $newId, $sizesInput);
            $this->productStockService->afterVariantsSaved(Product::with('sizes.colorSizes')->findOrFail($newId));
            $this->createOpeningStock($request, Product::with('sizes.colorSizes')->findOrFail($newId), $sizesInput);
            $trace('مقاسات/ألوان محلية', ['count' => count($sizesInput)]);

            $this->syncProductTagsFromRequest($request, $newId);

            $product = Product::with(['subCategories', 'sizes.colorSizes'])->findOrFail($newId);

            $mediaRes = $this->storeManageItemService->saveUploadedMediaToLaravelOnly($request, $product, $step);
            $trace('وسائط محلية (صور/فيديو)', $mediaRes);

            $result = ['ok' => true, 'skipped' => true, 'local_only' => true];
            if (empty($mediaRes['ok'])) {
                $result['ok'] = false;
                $result['media_error'] = $mediaRes['error'] ?? 'فشل حفظ الملفات';
            }
            if (config('platform.mode') === 'platform') {
                $result = app(\App\Services\Platform\ProductCatalog::class)->sync($product->fresh(), $request->user(), $request,
                    $request->input('save_scope') === 'full');
            }

            return [
                'success' => true,
                'product' => $product->fresh([
                    'subCategories',
                    'sizes.colorSizes',
                    'normalImages',
                    'viewImages',
                    'image3d',
                ]),
                'sync_result' => $result,
            ];
        }

        $result = $this->storeManageItemService->syncNewProductToStore($virtual, $trace, $request);
        $trace('نتيجة ManageItem (إنشاء)', $result);

        if (empty($result['ok'])) {
            return [
                'success' => false,
                'sync_result' => $result,
                'reason' => 'store_sync_failed',
            ];
        }

        if (! empty($result['skipped'])) {
            $newId = (int) (Product::query()->max('id') ?? 0) + 1;
            $trace('مزامنة المتجر متخطاة — تخصيص محلي', ['allocated_id' => $newId]);
        } else {
            $newId = (int) ($result['store_new_id'] ?? 0);
        }

        if ($newId <= 0) {
            return [
                'success' => false,
                'sync_result' => array_merge($result, [
                    'ok' => false,
                    'error' => 'لم يُستخرج رقم المنتج من المتجر.',
                ]),
                'reason' => 'no_store_id',
            ];
        }

        if (Product::query()->where('id', $newId)->exists()) {
            return [
                'success' => false,
                'reason' => 'local_duplicate',
                'message' => 'المنتج #'.$newId.' موجود مسبقاً محلياً.',
                'new_id' => $newId,
            ];
        }

        Product::query()->create(array_merge($insert, ['id' => $newId]));
        $this->recordProductLifecycleMovement(
            Product::query()->findOrFail($newId),
            ProductStockMovement::TYPE_PRODUCT_CREATE,
            'تم إنشاء المنتج',
            $request->user()?->id,
            'product_create',
        );
        $trace('تم إنشاء المنتج محلياً', ['product_id' => $newId]);

        foreach ($subIds as $sid) {
            SubCategoryProduct::create([
                'product_id' => $newId,
                'sub_category_id' => $sid,
            ]);
        }
        $trace('فئات فرعية', ['ids' => $subIds]);

        $sizesInput = array_values(array_filter(
            $request->input('sizes', []),
            fn ($r) => is_array($r) && (! empty($r['size']) || ! empty($r['id']))
        ));
        $this->replaceSizesFromTestForm($sizesInput, $newId);
        $this->applySizeColorImagesFromRequest($request, $newId, $sizesInput);
        $this->productStockService->afterVariantsSaved(Product::with('sizes.colorSizes')->findOrFail($newId));
        $this->createOpeningStock($request, Product::with('sizes.colorSizes')->findOrFail($newId), $sizesInput);
        $trace('تم حفظ المقاسات/الألوان محلياً', ['count' => count($sizesInput)]);

        $this->syncProductTagsFromRequest($request, $newId);

        $product = Product::with(['subCategories', 'sizes.colorSizes'])->findOrFail($newId);

        $imgResult = $this->storeManageItemService->pushStandaloneImagesToStore($product, $trace, $request);
        $trace('رفع الصور (AddImgToItem)', $imgResult);

        $mergedResult = $result;
        if (empty($imgResult['ok'] ?? true) && empty($imgResult['skipped'] ?? false)) {
            $mergedResult = array_merge($result, ['image_error' => $imgResult['error'] ?? 'فشل رفع الصور']);
        }

        return [
            'success' => true,
            'product' => $product->fresh(['subCategories', 'sizes.colorSizes']),
            'sync_result' => $mergedResult,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function update(Request $request, ?callable $step = null): array
    {
        $validated = $this->validateForm($request, true);
        $trace = $this->makeTracer($step);

        $trace('طلب التعديل', [
            'product_id' => $validated['product_id'],
            'save_scope' => $validated['save_scope'],
            'local_only' => ! $this->wantsStoreSync($request),
        ]);

        $product = Product::findOrFail($validated['product_id']);

        $nameAr = $validated['nameAr'];
        $nameEng = ! empty($validated['nameEng'] ?? null) ? $validated['nameEng'] : $nameAr;
        $nameAbree = ! empty($validated['nameAbree'] ?? null) ? $validated['nameAbree'] : $nameAr;

        $update = [
            'category_id' => (int) $validated['category_id'],
            'nameAr' => $nameAr,
            'nameEng' => $nameEng,
            'nameAbree' => $nameAbree,
            'descriptionAr' => $validated['descriptionAr'],
            'descriptionEng' => $validated['descriptionEng'] ?? $validated['descriptionAr'],
            'descriptionAbree' => $validated['descriptionAbree'] ?? $validated['descriptionAr'],
            'min_stock' => $validated['min_stock'],
            'normailPrice' => $validated['normailPrice'],
            'wholesalePrice' => $validated['wholesalePrice'] ?? 0,
            'discount' => $validated['discount'],
            'is_sold_with_paper' => (int) $validated['is_sold_with_paper'],
            'manufactureYear' => $validated['manufactureYear'] ?? 0,
            'rate' => $validated['rate'] ?? 4,
            'isShow' => $request->boolean('isShow'),
            'isNewItem' => $request->boolean('isNewItem'),
            'isMoreSales' => $request->boolean('isMoreSales'),
            'model' => $validated['model'] ?? '',
            'userIdUpdate' => $request->user()?->id,
            'dateUpdate' => now(),
        ];

        if ($request->filled('min_sale_price')) {
            $update['min_sale_price'] = $validated['min_sale_price'];
        }
        if ($request->filled('rotation_date')) {
            $update['rotation_date'] = $validated['rotation_date'];
        }
        if ($request->filled('price')) {
            $update['price'] = $validated['price'];
        }
        $this->applyStoreLocationToPayload($update, $request);
        $masterChanges = $this->describeProductChanges($product, $update);

        $product->update($update);
        $trace('تم تحديث المنتج محلياً', ['product_id' => $product->id]);

        $mainCatId = (int) $validated['category_id'];
        $pruned = SubCategoryProduct::deleteForProductOutsideMain((int) $product->id, $mainCatId);
        if ($pruned > 0) {
            $trace('إزالة فئات فرعية لا تطابق الفئة الرئيسية للمنتج', ['deleted' => $pruned, 'main_category_id' => $mainCatId]);
        }

        if ($request->has('sub_categories')) {
            $subIds = array_values(array_unique(array_filter(
                array_map('intval', (array) $request->input('sub_categories', [])),
                fn (int $id) => $id > 0
            )));
            if ($subIds !== []) {
                SubCategoryProduct::where('product_id', $product->id)->delete();
                foreach ($subIds as $sid) {
                    SubCategoryProduct::create([
                        'product_id' => $product->id,
                        'sub_category_id' => $sid,
                    ]);
                }
                $trace('فئات فرعية', ['ids' => $subIds]);
            }
        }

        $sizesInput = array_values(array_filter(
            $request->input('sizes', []),
            fn ($r) => is_array($r) && (! empty($r['size']) || ! empty($r['id']))
        ));
        $this->replaceSizesFromTestForm($sizesInput, $product->id);
        $this->applySizeColorImagesFromRequest($request, (int) $product->id, $sizesInput);
        $this->productStockService->afterVariantsSaved(Product::with('sizes.colorSizes')->findOrFail($product->id));
        $trace('تم تحديث المقاسات/الألوان محلياً', ['count' => count($sizesInput)]);

        $this->syncProductTagsFromRequest($request, (int) $product->id);

        $product = Product::with(['subCategories', 'sizes.colorSizes'])->findOrFail($product->id);

        $this->applyMediaDeletions($request, $product, $trace);

        $product = Product::with(['subCategories', 'sizes.colorSizes'])->findOrFail($product->id);

        if ($this->wantsStoreSync($request)) {
            $result = $this->storeManageItemService->syncProductEditToStore($product, $trace, $request);
            $trace('انتهاء المزامنة', $result);
        } else {
            $trace('تخطي المتجر — حفظ Laravel فقط');
            $mediaRes = $this->storeManageItemService->saveUploadedMediaToLaravelOnly($request, $product, $trace);
            $trace('وسائط محلية', $mediaRes);
            $result = ['ok' => (bool) ($mediaRes['ok'] ?? true), 'skipped' => true, 'local_only' => true];
            if (empty($mediaRes['ok'])) {
                $result['media_error'] = $mediaRes['error'] ?? 'فشل حفظ الملفات';
            }
        }

        $this->recordProductLifecycleMovement(
            $product->fresh(),
            ProductStockMovement::TYPE_PRODUCT_UPDATE,
            $masterChanges === []
                ? 'تم تعديل خيارات أو متغيرات أو وسائط المنتج'
                : 'تم تعديل المنتج: '.implode(' | ', $masterChanges),
            $request->user()?->id,
            'product_full_edit',
        );
        if (config('platform.mode') === 'platform') {
            $result = app(\App\Services\Platform\ProductCatalog::class)->sync($product->fresh(), $request->user(), $request,
                $request->input('save_scope') === 'full');
        }

        return [
            'success' => true,
            'product' => $product->fresh([
                'subCategories',
                'sizes.colorSizes',
                'normalImages',
                'viewImages',
                'image3d',
            ]),
            'sync_result' => $result,
        ];
    }

    /**
     * حذف صور/فيديو مسجّلة مسبقاً أثناء التعديل (Laravel دائماً؛ المتجر عند save_scope=full).
     *
     * @param  callable(string, array): void  $trace
     */
    private function applyMediaDeletions(Request $request, Product $product, callable $trace): void
    {
        $wantsSync = $this->wantsStoreSync($request);

        foreach ((array) $request->input('delete_normal_image_ids', []) as $rawId) {
            $id = (int) $rawId;
            if ($id <= 0) {
                continue;
            }
            $model = NormalImageProduct::query()
                ->where('itemId', $product->id)
                ->where('id', $id)
                ->first();
            if ($model === null) {
                continue;
            }
            if ($wantsSync) {
                $remote = $this->storeManageItemService->deleteImageFromStore((int) $product->id, $model->id, 'normal');
                if (! ($remote['ok'] ?? false)) {
                    throw ValidationException::withMessages([
                        'delete_normal_image_ids' => [$remote['error'] ?? 'فشل حذف الصورة من المتجر'],
                    ]);
                }
            }
            $this->deletePublicDiskFileFromProductUrl($model->imageUrl);
            $model->delete();
            $trace('حذف صورة عادية', ['id' => $id]);
        }

        foreach ((array) $request->input('delete_view_image_ids', []) as $rawId) {
            $id = (int) $rawId;
            if ($id <= 0) {
                continue;
            }
            $model = ViewImageProduct::query()
                ->where('itemId', $product->id)
                ->where('id', $id)
                ->first();
            if ($model === null) {
                continue;
            }
            if ($wantsSync) {
                $remote = $this->storeManageItemService->deleteImageFromStore((int) $product->id, $model->id, 'view');
                if (! ($remote['ok'] ?? false)) {
                    throw ValidationException::withMessages([
                        'delete_view_image_ids' => [$remote['error'] ?? 'فشل حذف الصورة من المتجر'],
                    ]);
                }
            }
            $this->deletePublicDiskFileFromProductUrl($model->imageUrl);
            $model->delete();
            $trace('حذف صورة عرض', ['id' => $id]);
        }

        foreach ((array) $request->input('delete_three_d_image_ids', []) as $rawId) {
            $id = (int) $rawId;
            if ($id <= 0) {
                continue;
            }
            $model = Image3dProduct::query()
                ->where('itemId', $product->id)
                ->where('id', $id)
                ->first();
            if ($model === null) {
                continue;
            }
            if ($wantsSync) {
                $remote = $this->storeManageItemService->deleteImageFromStore((int) $product->id, $model->id, 'three_d');
                if (! ($remote['ok'] ?? false)) {
                    throw ValidationException::withMessages([
                        'delete_three_d_image_ids' => [$remote['error'] ?? 'فشل حذف الصورة من المتجر'],
                    ]);
                }
            }
            $this->deletePublicDiskFileFromProductUrl($model->imageUrl);
            $model->delete();
            $trace('حذف صورة ثلاثية الأبعاد', ['id' => $id]);
        }

        if ($request->boolean('delete_video')) {
            $url = $product->videoUrl;
            if (is_string($url) && $url !== '') {
                $this->deletePublicDiskFileFromProductUrl($url);
                $product->update(['videoUrl' => null]);
                $trace('حذف فيديو المنتج', []);
            }
        }
    }

    private function deletePublicDiskFileFromProductUrl(?string $imageUrl): void
    {
        if (config('platform.mode') === 'platform') {
            // Shared, content-addressed or imported assets are retained until
            // reference-aware retention; deleting a product relation is enough.
            return;
        }
        if ($imageUrl === null || $imageUrl === '') {
            return;
        }

        $path = ltrim((string) $imageUrl, '/');
        if (str_contains($path, '://')) {
            $parsed = parse_url($path, PHP_URL_PATH);
            if (! is_string($parsed) || $parsed === '') {
                return;
            }
            $path = ltrim($parsed, '/');
        }
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }
        if ($path === '') {
            return;
        }

        Storage::disk('public')->delete($path);
    }

    /**
     * @return callable(string, array): void
     */
    private function syncProductTagsFromRequest(Request $request, int $productId): void
    {
        $this->productTagService->syncTagsForProduct($productId, (array) $request->input('tag_ids', []));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyStoreLocationToPayload(array &$payload, Request $request): void
    {
        if ($request->has('store_section_id')) {
            $sectionId = $request->input('store_section_id');
            $payload['store_section_id'] = ($sectionId === null || $sectionId === '')
                ? null
                : (int) $sectionId;
        }
    }

    private function makeTracer(?callable $step): callable
    {
        return function (string $message, array $context = []) use ($step): void {
            Log::info('[product-form] '.$message, $context);
            if ($step !== null) {
                $step($message, $context);
            }
        };
    }

    /**
     * @param  array<string, mixed>  $updates
     * @return array<int, string>
     */
    private function describeProductChanges(Product $product, array $updates): array
    {
        $labels = [
            'category_id' => 'الفئة',
            'nameAr' => 'الاسم العربي',
            'nameEng' => 'الاسم الإنجليزي',
            'nameAbree' => 'الاسم العبري',
            'descriptionAr' => 'الوصف العربي',
            'descriptionEng' => 'الوصف الإنجليزي',
            'descriptionAbree' => 'الوصف العبري',
            'min_stock' => 'حد التنبيه',
            'normailPrice' => 'سعر المفرق',
            'wholesalePrice' => 'سعر الجملة',
            'price' => 'السعر',
            'min_sale_price' => 'أقل سعر بيع',
            'discount' => 'الخصم',
            'is_sold_with_paper' => 'البيع مع ورقة',
            'manufactureYear' => 'سنة الصنع',
            'rate' => 'التقييم',
            'isShow' => 'الظهور',
            'isNewItem' => 'منتج جديد',
            'isMoreSales' => 'الأكثر مبيعاً',
            'model' => 'الموديل',
            'rotation_date' => 'رقم الدوران',
            'store_section_id' => 'موقع التخزين',
        ];

        $changes = [];
        foreach ($labels as $field => $label) {
            if (! array_key_exists($field, $updates)) {
                continue;
            }
            $old = $product->getAttribute($field);
            $new = $updates[$field];
            if ((string) ($old ?? '') === (string) ($new ?? '')) {
                continue;
            }
            $changes[] = sprintf('%s: %s ← %s', $label, $old ?? '—', $new ?? '—');
        }

        return $changes;
    }

    private function recordProductLifecycleMovement(
        Product $product,
        string $type,
        string $note,
        ?int $userId,
        string $referenceType,
    ): void {
        if (! Schema::hasTable('product_stock_movements')) {
            return;
        }

        ProductStockMovement::query()->create([
            'product_id' => $product->id,
            'type' => $type,
            'quantity' => 0,
            'stock_before' => (int) ($product->stock ?? 0),
            'stock_after' => (int) ($product->stock ?? 0),
            'reference_type' => $referenceType,
            'reference_id' => $product->id,
            'note' => mb_substr($note, 0, 500),
            'created_by' => $userId,
        ]);
    }

    private function attachUnsavedSizesFromRequest(Product $product, Request $request): void
    {
        $sizesInput = array_values(array_filter(
            $request->input('sizes', []),
            fn ($r) => is_array($r) && (! empty($r['size']) || ! empty($r['id']))
        ));

        if ($sizesInput === []) {
            $product->setRelation('sizes', collect());

            return;
        }

        $sizes = collect();
        foreach ($sizesInput as $sizeData) {
            if (! is_array($sizeData)) {
                continue;
            }

            $size = new Size([
                'size' => $sizeData['size'] ?? '',
                'itemId' => 0,
                'discount' => 0,
                'description' => '',
            ]);
            $size->id = 0;

            $colors = collect();
            foreach ($sizeData['color_sizes'] ?? [] as $colorData) {
                if (! is_array($colorData)) {
                    continue;
                }
                $color = new SizeColor([
                    'colorAr' => $colorData['colorAr'] ?? '',
                    'colorEn' => $colorData['colorEn'] ?? '',
                    'colorAbbr' => $colorData['colorAbbr'] ?? '',
                    'normailPrice' => $colorData['normailPrice'] ?? 0,
                    'wholesalePrice' => 0,
                    'discount' => 0,
                    'stock' => 0,
                    'sizeId' => 0,
                ]);
                $color->id = 0;
                $colors->push($color);
            }

            $size->setRelation('colorSizes', $colors);
            $sizes->push($size);
        }

        $product->setRelation('sizes', $sizes);
    }

    /**
     * @param  array<int, mixed>  $newSizes
     * @param  int|string  $productId
     */
    private function replaceSizesFromTestForm(array $newSizes, $productId): void
    {
        if ($newSizes === []) {
            $this->assertVariantsCanBeDeleted(
                SizeColor::query()->whereIn('sizeId', Size::query()->where('itemId', $productId)->select('id'))->pluck('id')->all()
            );
            Size::where('itemId', $productId)->delete();

            return;
        }

        $existingSizeIds = Size::where('itemId', $productId)->pluck('id')->toArray();
        $newSizeIds = collect($newSizes)->pluck('id')->filter()->map(fn ($id) => (int) $id)->toArray();
        $sizesToDelete = array_diff($existingSizeIds, $newSizeIds);

        if (! empty($sizesToDelete)) {
            $this->assertVariantsCanBeDeleted(
                SizeColor::query()->whereIn('sizeId', $sizesToDelete)->pluck('id')->all()
            );
            Size::whereIn('id', $sizesToDelete)->delete();
        }

        foreach ($newSizes as $sizeData) {
            if (! is_array($sizeData)) {
                continue;
            }

            if (! empty($sizeData['id']) && in_array((int) $sizeData['id'], $existingSizeIds, true)) {
                $size = Size::find($sizeData['id']);
                if ($size) {
                    $size->update([
                        'size' => $sizeData['size'] ?? $size->size,
                        'itemId' => $productId,
                    ]);
                } else {
                    continue;
                }
            } else {
                $size = Size::create([
                    'size' => $sizeData['size'] ?? '',
                    'itemId' => $productId,
                ]);
                // Size::$incrementing = false — Eloquent won't fetch lastInsertId automatically.
                // Retrieve it explicitly so colorSizes can reference the correct sizeId.
                if (empty($size->id)) {
                    $size->id = \DB::getPdo()->lastInsertId();
                }
            }

            $existingColorIds = $size->colorSizes()->pluck('id')->toArray();
            $newColors = $sizeData['color_sizes'] ?? [];
            $newColorIds = collect($newColors)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
            $colorsToDelete = array_diff($existingColorIds, $newColorIds);

            if (! empty($colorsToDelete)) {
                $this->assertVariantsCanBeDeleted($colorsToDelete);
                SizeColor::whereIn('id', $colorsToDelete)->delete();
            }

            foreach ($newColors as $colorData) {
                if (! is_array($colorData)) {
                    continue;
                }
                if (! empty($colorData['id']) && in_array((int) $colorData['id'], $existingColorIds, true)) {
                    $color = SizeColor::find($colorData['id']);
                    if ($color) {
                        $color->update([
                            'colorAr' => $colorData['colorAr'] ?? $color->colorAr,
                            'colorEn' => $colorData['colorEn'] ?? $color->colorEn,
                            'colorAbbr' => $colorData['colorAbbr'] ?? $color->colorAbbr,
                            'normailPrice' => $colorData['normailPrice'] ?? $color->normailPrice,
                            'wholesalePrice' => $colorData['wholesalePrice'] ?? $color->wholesalePrice,
                            'discount' => $colorData['discount'] ?? $color->discount,
                            'image_url' => $colorData['image_url'] ?? $color->image_url,
                        ]);
                    }
                } else {
                    SizeColor::create([
                        'sizeId' => $size->id,
                        'colorAr' => $colorData['colorAr'] ?? '',
                        'colorEn' => $colorData['colorEn'] ?? '',
                        'colorAbbr' => $colorData['colorAbbr'] ?? '',
                        'normailPrice' => $colorData['normailPrice'] ?? 0,
                        'wholesalePrice' => $colorData['wholesalePrice'] ?? 0,
                        'discount' => $colorData['discount'] ?? 0,
                        'stock' => 0,
                    ]);
                }
            }
        }
    }

    /**
     * Product creation is master-data only unless opening stock is explicitly
     * requested. Every opening quantity enters through the costing engine.
     *
     * @param array<int, mixed> $sizesInput
     */
    private function createOpeningStock(Request $request, Product $product, array $sizesInput): void
    {
        if (! $request->boolean('opening_stock')) {
            return;
        }

        $currency = trim((string) $request->input('opening_currency', 'NIS')) ?: 'NIS';
        $notes = $request->input('opening_notes');
        $userId = $request->user()?->id;

        if (! $this->productStockService->productHasVariants($product)) {
            $quantity = (int) $request->input('opening_quantity', 0);
            $unitCost = $request->input('opening_unit_cost');
            if ($quantity <= 0 || $unitCost === null || (float) $unitCost < 0) {
                throw ValidationException::withMessages([
                    'opening_quantity' => ['كمية وتكلفة مخزون الافتتاح مطلوبتان عند تفعيل مخزون الافتتاح.'],
                ]);
            }

            $this->inventoryCostingService->addOwnedStock(
                product: $product,
                quantity: $quantity,
                unitCost: (float) $unitCost,
                currency: $currency,
                sourceType: 'opening_stock',
                sourceId: (int) $product->id,
                userId: $userId,
                note: $notes,
                movementType: ProductStockMovement::TYPE_OPENING_STOCK,
                reason: 'opening_stock',
                idempotencyKey: 'opening-stock:product:'.$product->id.':main',
            );

            return;
        }

        $created = 0;
        foreach ($sizesInput as $sizeData) {
            if (! is_array($sizeData)) {
                continue;
            }
            $size = $product->sizes->first(fn (Size $row) =>
                (! empty($sizeData['id']) && (int) $row->id === (int) $sizeData['id'])
                || trim((string) $row->size) === trim((string) ($sizeData['size'] ?? ''))
            );
            if (! $size) {
                continue;
            }
            foreach ((array) ($sizeData['color_sizes'] ?? []) as $colorData) {
                if (! is_array($colorData)) {
                    continue;
                }
                $quantity = (int) ($colorData['opening_quantity'] ?? 0);
                if ($quantity <= 0) {
                    continue;
                }
                if (! array_key_exists('opening_unit_cost', $colorData) || (float) $colorData['opening_unit_cost'] < 0) {
                    throw ValidationException::withMessages([
                        'sizes' => ['تكلفة الافتتاح مطلوبة لكل متغير لديه كمية افتتاح.'],
                    ]);
                }
                $variant = $size->colorSizes->first(fn (SizeColor $row) =>
                    (! empty($colorData['id']) && (int) $row->id === (int) $colorData['id'])
                    || trim((string) $row->colorAr) === trim((string) ($colorData['colorAr'] ?? ''))
                );
                if (! $variant) {
                    continue;
                }

                $this->inventoryCostingService->addOwnedStock(
                    product: $product,
                    quantity: $quantity,
                    unitCost: (float) $colorData['opening_unit_cost'],
                    currency: trim((string) ($colorData['opening_currency'] ?? $currency)) ?: $currency,
                    sourceType: 'opening_stock',
                    sourceId: (int) $product->id,
                    sizeColorId: (int) $variant->id,
                    sizeId: (int) $size->id,
                    userId: $userId,
                    note: $colorData['opening_notes'] ?? $notes,
                    movementType: ProductStockMovement::TYPE_OPENING_STOCK,
                    reason: 'opening_stock',
                    idempotencyKey: 'opening-stock:product:'.$product->id.':variant:'.$variant->id,
                );
                $created++;
            }
        }

        if ($created === 0) {
            throw ValidationException::withMessages([
                'sizes' => ['أدخل كمية وتكلفة افتتاح لمتغير واحد على الأقل.'],
            ]);
        }
    }

    /** @param array<int, int|string> $variantIds */
    private function assertVariantsCanBeDeleted(array $variantIds): void
    {
        $ids = array_values(array_filter(array_map('intval', $variantIds)));
        if ($ids === []) {
            return;
        }

        $hasStock = SizeColor::query()->whereIn('id', $ids)->where('stock', '!=', 0)->exists();
        $hasAccountingHistory = (Schema::hasTable('inventory_cost_layers')
                && InventoryCostLayer::query()->whereIn('size_color_id', $ids)->exists())
            || (Schema::hasTable('product_stock_movements')
                && ProductStockMovement::query()->whereIn('size_color_id', $ids)->exists())
            || (Schema::hasTable('inventory_adjustments')
                && InventoryAdjustment::query()->whereIn('size_color_id', $ids)->exists());

        if ($hasStock || $hasAccountingHistory) {
            throw ValidationException::withMessages([
                'sizes' => ['لا يمكن حذف متغير لديه مخزون أو سجل محاسبي. يمكن إبقاؤه وتعديل بياناته الوصفية فقط.'],
            ]);
        }
    }

    /**
     * @param  array<int, mixed>  $sizesInput
     */
    private function applySizeColorImagesFromRequest(Request $request, int $productId, array $sizesInput): void
    {
        $sizes = Size::query()
            ->where('itemId', $productId)
            ->with('colorSizes')
            ->get();

        foreach ($sizesInput as $sizeIndex => $sizeData) {
            if (! is_array($sizeData)) {
                continue;
            }

            $sizeLabel = trim((string) ($sizeData['size'] ?? ''));
            $size = $sizes->first(function (Size $row) use ($sizeData, $sizeLabel) {
                if (! empty($sizeData['id']) && (int) $sizeData['id'] === (int) $row->id) {
                    return true;
                }

                return $sizeLabel !== '' && trim((string) $row->size) === $sizeLabel;
            });

            if (! $size instanceof Size) {
                continue;
            }

            foreach ($sizeData['color_sizes'] ?? [] as $colorIndex => $colorData) {
                if (! is_array($colorData)) {
                    continue;
                }

                $colorAr = trim((string) ($colorData['colorAr'] ?? ''));
                $color = $size->colorSizes->first(function (SizeColor $row) use ($colorData, $colorAr) {
                    if (! empty($colorData['id']) && (int) $colorData['id'] === (int) $row->id) {
                        return true;
                    }

                    return $colorAr !== '' && trim((string) $row->colorAr) === $colorAr;
                });

                if (! $color instanceof SizeColor) {
                    continue;
                }

                if ($request->boolean("sizes.$sizeIndex.color_sizes.$colorIndex.delete_image")) {
                    $color->update(['image_url' => null]);
                }

                $file = $request->file("sizes.$sizeIndex.color_sizes.$colorIndex.image");
                if ($file === null) {
                    continue;
                }

                if (config('platform.mode') === 'platform') {
                    $color->update(['image_url' => app(\App\Services\Platform\ProductMedia::class)->image($file)]);
                    continue;
                }
                $filename = app(MediaUploadService::class)->storePublic(
                    $file,
                    'SizeColorImages',
                    MediaUploadService::imageMimes(),
                );
                $color->update(['image_url' => 'SizeColorImages/'.$filename]);
            }
        }
    }
}
