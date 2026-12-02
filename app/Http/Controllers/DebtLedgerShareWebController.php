<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\InstantSale;
use App\Models\ProfitSale;
use App\Models\SalesOrder;
use App\Services\DebtAccountStatementService;
use App\Services\DebtLedgerService;
use Illuminate\Support\Facades\Cache;

class DebtLedgerShareWebController extends Controller
{
    public function __construct(private DebtLedgerService $ledger)
    {
    }

    public function show(string $token)
    {
        $payload = Cache::get('debt_ledger_share:' . $token);

        if (! is_array($payload)) {
            abort(404);
        }

        $customerId = $payload['customer_id'] ?? null;
        $sellerId = $payload['seller_id'] ?? null;
        $detailLevel = $payload['report_detail_level'] ?? 'summary';
        $startDate = $payload['start_date'] ?? null;
        $endDate = $payload['end_date'] ?? null;
        $currency = $this->ledger->normalizeCurrency($payload['currency'] ?? null);
        $person = $this->ledger->getPersonInfo($customerId, $sellerId);
        $transactions = app(DebtAccountStatementService::class)
            ->rows($customerId, $sellerId, $currency, $startDate, $endDate)
            ->map(fn (array $row) => (object) $row);

        $totals = $this->ledger->calculateTotals(
            $customerId,
            $sellerId,
            $startDate,
            $endDate,
            $currency
        );

        $view = $detailLevel === 'summary'
            ? 'debt-ledger.public-share-summary'
            : 'debt-ledger.public-share';

        return view($view, [
            'person' => $person,
            'store_name' => config('platform.mode') === 'platform' ? app(\App\Tenancy\TenantContext::class)->store()->name : 'دكتور بايك',
            'store_logo' => config('platform.mode') === 'platform' ? $this->storeLogo() : asset('appImages/logo.jpg'),
            'transactions' => $transactions,
            'total_taken' => $transactions->where('type', 'taken')->sum('amount'),
            'total_given' => $transactions->where('type', 'given')->sum('amount'),
            'balance' => $totals['balance'],
            'currency' => $currency,
            'period_label' => $startDate && $endDate
                ? ($startDate === $endDate ? $startDate : $startDate.' إلى '.$endDate)
                : 'جميع المعاملات',
            'detail_level' => $detailLevel,
            'source_details' => $this->reportSourceDetails($transactions, $detailLevel),
            'taken_label' => $payload['taken_label'] ?? $this->ledger->takenLabel(scope: $this->ledger->labelScopeForPerson($customerId, $sellerId)),
            'given_label' => $payload['given_label'] ?? $this->ledger->givenLabel(scope: $this->ledger->labelScopeForPerson($customerId, $sellerId)),
        ]);
    }

    private function reportSourceDetails($transactions, string $detailLevel): array
    {
        if ($detailLevel === 'summary') {
            return [];
        }

        $withImages = $detailLevel === 'detailed_with_images';
        $details = [];

        foreach ($transactions as $transaction) {
            if ($transaction->is_invoice_receipt ?? false) {
                continue;
            }
            $source = (string) ($transaction->source ?? '');
            $sourceId = (int) ($transaction->source_id ?? 0);
            if ($sourceId <= 0) {
                continue;
            }

            $detail = match ($source) {
                'sales_order' => $this->salesOrderReportDetail($sourceId, $withImages),
                'instant_sale' => $this->instantSaleReportDetail($sourceId, $withImages),
                'profit_sale' => $this->profitSaleReportDetail($sourceId),
                'bill' => $this->billReportDetail($sourceId, $withImages),
                default => null,
            };

            if ($detail !== null) {
                $details[(int) $transaction->id] = $detail;
            }
        }

        return $details;
    }

    private function salesOrderReportDetail(int $orderId, bool $withImages): ?array
    {
        $order = SalesOrder::query()
            ->with(['items.product.normalImages', 'items.size', 'items.sizeColor'])
            ->find($orderId);

        if (! $order) {
            return null;
        }

        return [
            'title' => 'تفاصيل طلبية البيع '.($order->serial_number ?: '#'.$order->id),
            'meta' => array_filter([
                'رقم الطلبية' => $order->serial_number ?: '#'.$order->id,
                'طريقة الدفع' => $order->payment_type,
                'الإجمالي' => $order->total,
                'الخصم' => $order->discount,
            ], fn ($value) => $value !== null && $value !== ''),
            'items' => $order->items
                ->where('is_hidden', false)
                ->map(fn ($item) => $this->formatReportItem(
                    $item->product_name ?: $item->product?->nameAr,
                    (float) $item->quantity,
                    (float) $item->unit_price,
                    (float) $item->line_total,
                    $withImages ? $this->productImageUrl($item->product) : null
                ))
                ->values()
                ->all(),
        ];
    }

    private function instantSaleReportDetail(int $saleId, bool $withImages): ?array
    {
        $sale = InstantSale::query()
            ->with(['product.normalImages', 'size', 'sizeColor', 'subProducts.product.normalImages'])
            ->find($saleId);

        if (! $sale) {
            return null;
        }

        $rows = $sale->subProducts->isNotEmpty() ? $sale->subProducts : collect([$sale]);

        $invoiceNumber = $sale->serial_number
            ?: 'SAL-'.str_pad((string) $sale->id, 7, '0', STR_PAD_LEFT);

        return [
            'title' => 'تفاصيل فاتورة البيع '.$invoiceNumber,
            'document_number' => $invoiceNumber,
            'meta' => array_filter([
                'الإجمالي' => $sale->total_cost,
                'المدفوع' => $sale->payment_box_value,
            ], fn ($value) => $value !== null && $value !== ''),
            'items' => $rows
                ->map(fn ($item) => $this->formatReportItem(
                    $item->product?->nameAr,
                    (float) ($item->quantity ?? 1),
                    (float) ($item->cost ?? 0),
                    (float) (($item->quantity ?? 1) * ($item->cost ?? 0)),
                    $withImages ? $this->productImageUrl($item->product) : null
                ))
                ->values()
                ->all(),
        ];
    }

    private function profitSaleReportDetail(int $saleId): ?array
    {
        $sale = ProfitSale::query()->find($saleId);

        if (! $sale) {
            return null;
        }

        return [
            'title' => 'تفاصيل البيع الربحي #'.$sale->id,
            'meta' => array_filter([
                'الإجمالي' => $sale->total_cost,
                'المدفوع' => $sale->payment_box_value,
                'ملاحظات' => $sale->notes,
            ], fn ($value) => $value !== null && $value !== ''),
            'items' => [],
        ];
    }

    private function billReportDetail(int $billId, bool $withImages): ?array
    {
        $bill = Bill::query()
            ->with(['seller', 'items.product.normalImages'])
            ->find($billId);

        if (! $bill) {
            return null;
        }

        return [
            'title' => 'تفاصيل فاتورة شراء #'.$bill->id,
            'meta' => array_filter([
                'المورد' => $bill->seller?->name,
                'الإجمالي' => $bill->total,
                'الخصم' => $bill->discount,
                'الحالة' => $bill->status,
            ], fn ($value) => $value !== null && $value !== ''),
            'items' => $bill->items
                ->map(fn ($item) => $this->formatReportItem(
                    $item->product?->nameAr,
                    (float) $item->quantity,
                    (float) $item->price,
                    (float) ($item->quantity * $item->price),
                    $withImages ? $this->productImageUrl($item->product) : null
                ))
                ->values()
                ->all(),
        ];
    }

    private function formatReportItem(?string $name, float $quantity, float $unitPrice, float $lineTotal, ?string $imageUrl = null): array
    {
        return [
            'name' => $name ?: 'منتج',
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'image_url' => $imageUrl,
        ];
    }

    private function storeLogo(): string
    {
        $brand = app(\App\Services\Platform\Branding::class)->payload(app(\App\Tenancy\TenantContext::class)->store());
        $bytes = base64_decode($brand['logo_base64'] ?? '', true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        return $info && in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
            ? 'data:'.$info['mime'].';base64,'.base64_encode($bytes) : '';
    }

    private function productImageUrl($product): ?string
    {
        if (config('platform.mode') === 'platform') {
            $raw = $product?->normalImages?->first()?->imageUrl;
            $relative = app(\App\Services\Platform\ImportedMedia::class)->reference($raw ?? '')
                ?? app(\App\Services\Platform\PublicProductImages::class)->reference($raw ?? '');
            if (! $relative) { return null; }
            $path = app(\App\Services\Platform\EmployeePrivateMedia::class)->path($relative);
            $mime = mime_content_type($path);
            return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) && filesize($path) <= 10485760
                ? 'data:'.$mime.';base64,'.base64_encode(file_get_contents($path)) : null;
        }

        $raw = $product?->normalImages?->first()?->imageUrl;
        if (! $raw || $raw === 'no image') {
            return null;
        }

        if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://')) {
            return $raw;
        }

        return asset(ltrim(str_replace('\\', '/', $raw), '/'));
    }
}
