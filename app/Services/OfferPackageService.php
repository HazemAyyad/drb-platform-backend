<?php

namespace App\Services;

use App\Models\Closeout;
use App\Models\InstantSale;
use App\Models\OfferPackage;
use App\Models\Product;
use App\Support\ApiImageUrl;
use Illuminate\Http\UploadedFile;
class OfferPackageService
{
    private const IMAGE_DIR = 'Images/OfferPackages';

    public function __construct(private readonly ProductStockService $stockService)
    {
    }

    public function imagePublicPath(?string $imagePath): string
    {
        if ($imagePath === null || $imagePath === '') {
            return 'no image';
        }

        return config('platform.mode') === 'platform' && str_starts_with($imagePath, 'tenants/')
            ? $imagePath : ApiImageUrl::normalize(self::IMAGE_DIR.'/'.$imagePath);
    }

    public function availableQuantity(OfferPackage $package): int
    {
        $package->loadMissing(['items.product']);

        if ($package->items->isEmpty()) {
            return 0;
        }

        $min = PHP_INT_MAX;

        foreach ($package->items as $item) {
            $stock = (float) ($item->product->stock ?? 0);
            $perPackage = max(1, (int) $item->quantity);
            $min = min($min, (int) floor($stock / $perPackage));
        }

        return $min === PHP_INT_MAX ? 0 : max(0, $min);
    }

    public function needsAdjustment(OfferPackage $package): bool
    {
        return $this->maxSellableQuantity($package) < 1;
    }

    /** Max complete packages sellable now (product stock vs remaining package_quantity). */
    public function maxSellableQuantity(OfferPackage $package): int
    {
        $fromStock = $this->availableQuantity($package);
        $remaining = max(0, (int) ($package->package_quantity ?? 0));

        if ($fromStock <= 0 || $remaining <= 0) {
            return 0;
        }

        return min($fromStock, $remaining);
    }

    /** Decrease live package count after an instant package sale. */
    public function decrementPackageQuantity(OfferPackage $package, int $packagesSold): void
    {
        if ($packagesSold < 1) {
            return;
        }

        $package->package_quantity = max(
            0,
            (int) ($package->package_quantity ?? 0) - $packagesSold
        );
        $package->save();
    }

    /** Restore package count when a package instant sale is cancelled. */
    public function restorePackageQuantity(OfferPackage $package, int $packagesSold): void
    {
        if ($packagesSold < 1) {
            return;
        }

        $package->package_quantity = max(0, (int) ($package->package_quantity ?? 0)) + $packagesSold;
        $package->save();
    }

    /**
     * Active (non-cancelled) parent instant sales for this package.
     */
    private function activePackageSalesQuery(int $offerPackageId)
    {
        return InstantSale::query()
            ->where('offer_package_id', $offerPackageId)
            ->whereNull('parent_id')
            ->where(function ($q) {
                $q->where('status', '!=', 'cancelled')->orWhereNull('status');
            })
            ->whereNull('cancelled_at');
    }

    /** Total package units sold via instant sale (sum of sale quantity). */
    public function packagesSoldQuantity(OfferPackage $package): int
    {
        return (int) $this->activePackageSalesQuery($package->id)->sum('quantity');
    }

    /** Number of instant-sale invoices for this package. */
    public function packageSalesCount(OfferPackage $package): int
    {
        return (int) $this->activePackageSalesQuery($package->id)->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function formatPackage(OfferPackage $package, bool $withItems = true): array
    {
        $available = $this->availableQuantity($package);

        $unitPrice = (float) $package->price;
        $packageQty = max(1, (int) ($package->package_quantity ?? 1));
        $package->loadMissing(['items.product']);
        $partsTotal = $package->items->sum(function ($item) {
            $productPrice = (float) ($item->product->normailPrice ?? 0);

            return $productPrice * max(1, (int) $item->quantity);
        });

        $data = [
            'id' => $package->id,
            'name' => $package->name,
            'price' => $unitPrice,
            'package_quantity' => $packageQty,
            'parts_total_price' => round((float) $partsTotal, 2),
            'effective_price' => round((float) $partsTotal, 2),
            'image' => $this->imagePublicPath($package->image_path),
            'is_active' => (bool) $package->is_active,
            'available_quantity' => $available,
            'packages_sold' => $this->packagesSoldQuantity($package),
            'sales_count' => $this->packageSalesCount($package),
            'remaining_quantity' => max(0, (int) ($package->package_quantity ?? 0)),
            'max_sellable_quantity' => $this->maxSellableQuantity($package),
            'needs_adjustment' => $this->maxSellableQuantity($package) < 1,
        ];

        if ($withItems) {
            $package->loadMissing(['items.product.normalImages', 'items.product.viewImages']);
            $data['items'] = $package->items->map(function ($item) {
                $product = $item->product;
                $image = $product?->viewImages->first() ?? $product?->normalImages->first();

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_name' => $product?->nameAr ?? '-',
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) ($product?->normailPrice ?? 0),
                    'stock' => (float) ($product?->stock ?? 0),
                    'product_image' => $image
                        ? ApiImageUrl::normalize($image->imageUrl)
                        : 'no image',
                ];
            })->values()->all();
        }

        return $data;
    }

    public function storeUploadedImage(UploadedFile $file): string
    {
        if (config('platform.mode') === 'platform') {
            return app(\App\Services\Platform\ProductMedia::class)->image($file);
        }
        $dir = public_path(self::IMAGE_DIR);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $name = app(MediaUploadService::class)->storePublic(
            $file,
            self::IMAGE_DIR,
            MediaUploadService::imageMimes(),
        );

        return $name;
    }

    public function deleteImageFile(?string $imagePath): void
    {
        if (config('platform.mode') === 'platform') {
            return; // Retention checks shared references separately.
        }
        if ($imagePath === null || $imagePath === '') {
            return;
        }

        $full = public_path(self::IMAGE_DIR.'/'.$imagePath);
        if (is_file($full)) {
            unlink($full);
        }
    }

    /**
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     */
    public function syncItems(OfferPackage $package, array $items): void
    {
        $package->items()->delete();

        foreach ($items as $row) {
            $package->items()->create([
                'product_id' => (int) $row['product_id'],
                'quantity' => max(1, (int) $row['quantity']),
            ]);
        }
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public function validateStockForSale(OfferPackage $package, int $packagesSold): array
    {
        $package->loadMissing(['items.product']);

        if ($packagesSold < 1) {
            return ['ok' => false, 'message' => __('messages.cant_sale')];
        }

        foreach ($package->items as $item) {
            $needed = (int) $item->quantity * $packagesSold;
            $stock = (float) ($item->product->stock ?? 0);

            if ($stock <= 0 || $needed > $stock) {
                return ['ok' => false, 'message' => __('messages.cant_sale')];
            }
        }

        return ['ok' => true];
    }

    public function deductStockForPackageSale(OfferPackage $package, int $packagesSold): void
    {
        $package->loadMissing('items.product');

        foreach ($package->items as $item) {
            $qty = (int) $item->quantity * $packagesSold;
            $product = Product::lockForUpdate()->find($item->product_id);

            if (! $product instanceof Product) {
                continue;
            }

            $this->stockService->deductForSale(
                product: $product,
                quantity: $qty,
                referenceType: 'offer_package',
                referenceId: (int) $package->id,
                note: 'بيع حزمة منتجات #'.$package->id,
            );
            $product->refresh();

            if ((float) $product->stock === 0.0) {
                $closeout = Closeout::where('product_id', $product->id)->first();
                if ($closeout) {
                    $closeout->update(['status' => 'archived']);
                }
            }
        }
    }

    public function restoreStockForPackageSale(OfferPackage $package, int $packagesSold): void
    {
        $package->loadMissing('items');

        foreach ($package->items as $item) {
            $qty = (int) $item->quantity * $packagesSold;
            $productId = (int) $item->product_id;

            $product = Product::withTrashed()->find($productId);

            if ($product) {
                $this->stockService->restoreForSale(
                    product: $product,
                    quantity: $qty,
                    referenceType: 'offer_package',
                    referenceId: (int) $package->id,
                    note: 'إلغاء بيع حزمة منتجات #'.$package->id,
                    costSourceType: 'offer_package_cancel',
                    costSourceId: (int) $package->id,
                );
                $product->refresh();
            }

            if ($product && (float) $product->stock > 0) {
                $closeout = Closeout::where('product_id', $productId)->first();
                if ($closeout && $closeout->status === 'archived') {
                    $closeout->update(['status' => 'ongoing']);
                }
            }
        }
    }
}
