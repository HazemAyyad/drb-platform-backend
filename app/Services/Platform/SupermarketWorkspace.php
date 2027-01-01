<?php

namespace App\Services\Platform;

use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SupermarketWorkspace
{
    private const ROUTES = [
        'GET api/supermarket/overview', 'GET api/supermarket/products',
        'GET api/supermarket/invoices', 'GET api/supermarket/report', 'POST api/supermarket/product',
        'POST api/supermarket/receive', 'POST api/supermarket/open',
        'POST api/supermarket/close', 'POST api/supermarket/hold',
        'POST api/supermarket/discard', 'POST api/supermarket/sale',
        'POST api/supermarket/return',
    ];

    private const MONEY = 'required|integer|min:0|max:100000000000';

    public static function matches(Request $request): bool
    {
        return in_array($request->method().' '.$request->path(), self::ROUTES, true);
    }

    public function handle(Request $request, TenantContext $context): JsonResponse
    {
        ActivityAccess::authorize($request, $context, 'supermarket');
        if (! Schema::hasTable('market_operations')) {
            throw new TenantAccessDenied('supermarket_not_ready', 503);
        }

        $action = Str::afterLast($request->path(), '/');
        $actor = $context->token()->platform_user_id;
        if ($request->isMethod('GET')) {
            $result = match ($action) {
                'overview' => $this->overview($context),
                'products' => $this->products($request),
                'invoices' => $this->invoices($request),
                'report' => app(SupermarketReport::class)->build($context->store()),
            };
        } else {
            $id = strtolower((string) $request->header('X-Operation-ID'));
            if (! Str::isUuid($id)) {
                $this->invalid('operation', 'معرّف العملية مطلوب.');
            }
            $fingerprint = hash('sha256', $action."\n".json_encode(Arr::sortRecursive($request->all()), JSON_THROW_ON_ERROR));
            $result = DB::transaction(function () use ($request, $id, $actor, $fingerprint, $action): array {
                $register = $this->table('register')->where('id', 1)->lockForUpdate()->first();
                $previous = $this->table('operations')->where('id', $id)->first();
                if ($previous) {
                    if ($previous->actor !== $actor || ! hash_equals($previous->fingerprint, $fingerprint)) {
                        throw new TenantAccessDenied('supermarket_operation_conflict', 409);
                    }

                    return $this->decode($previous->result);
                }

                $data = match ($action) {
                    'product' => $this->saveProduct($request),
                    'receive' => $this->receive($request, $actor),
                    'open' => $this->open($request, $register->shift_id, $actor),
                    'close' => $this->close($request, $register->shift_id, $actor),
                    'hold' => $this->hold($request, $register->shift_id, $actor),
                    'discard' => $this->discard($request, $register->shift_id),
                    'sale' => $this->sale($request, $register->shift_id, $actor),
                    'return' => $this->refund($request, $register->shift_id, $actor),
                };
                $this->table('operations')->insert([
                    'id' => $id, 'actor' => $actor, 'fingerprint' => $fingerprint,
                    'result' => $this->encode($data),
                ]);

                return $data;
            }, 3);
        }

        return ActivityAccess::response($result, $context);
    }

    private function table(string $name): Builder
    {
        return DB::table('market_'.$name);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function decode(string $data): array
    {
        return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function overview(TenantContext $context): array
    {
        $open = $this->table('register')->where('id', 1)->value('shift_id');
        $shift = $this->table('shifts')->latest('id')->first();
        if ($open && $shift) {
            $shift->expected_minor = $this->expected($shift);
        }
        if ($shift) {
            $entries = $this->table('register_entries')->where('shift_id', $shift->id);
            $shift->cash_sales_minor = (int) (clone $entries)->where('kind', 'sale')->sum('cash_minor');
            $shift->cash_returns_minor = -(int) (clone $entries)->where('kind', 'return')->sum('cash_minor');
        }

        return [
            'currency' => $context->store()->currency,
            'shift' => $shift,
            'holds' => $open ? $this->table('holds')->where('shift_id', $open)->orderByDesc('id')->get()
                ->map(fn ($row) => ['id' => $row->id, 'draft' => $this->decode($row->draft)]) : [],
            'low_stock' => $this->table('products')->where('balance', '<', 5)->count(),
        ];
    }

    private function products(Request $request): array
    {
        $data = $request->validate([
            'search' => 'sometimes|nullable|string|max:140', 'category' => 'sometimes|nullable|string|max:80',
            'page' => 'sometimes|integer|min:1|max:100000',
        ]);
        $query = $this->table('products');
        $search = trim($data['search'] ?? '');
        if ($search !== '') {
            $query->where(fn ($builder) => $builder->where('barcode', $search)
                ->orWhere('name', 'like', '%'.$search.'%'));
        }
        if (isset($data['category'])) {
            $query->where('category', $data['category']);
        }
        $page = (int) ($data['page'] ?? 1);
        $items = $query->orderBy('id')->offset(($page - 1) * 24)->limit(25)->get();

        return ['products' => $items->take(24)->values(), 'more' => $items->count() > 24,
            'categories' => $this->table('products')->select('category')->distinct()->orderBy('category')->limit(200)->pluck('category')];
    }

    private function invoices(Request $request): array
    {
        $data = $request->validate(['id' => 'sometimes|integer|min:1', 'page' => 'sometimes|integer|min:1|max:100000']);
        if (isset($data['id'])) {
            return ['invoice' => $this->invoice((int) $data['id'])];
        }
        $page = (int) ($data['page'] ?? 1);
        $rows = $this->table('sales')->orderByDesc('id')->offset(($page - 1) * 24)->limit(25)->get();

        return ['invoices' => $rows->take(24)->values(), 'more' => $rows->count() > 24];
    }

    private function invoice(int $id, bool $withImages = true): array
    {
        $sale = $this->table('sales')->where('id', $id)->first();
        abort_unless($sale, 404);
        $query = $this->table('sale_lines')->where('sale_id', $id)->orderBy('market_sale_lines.id');
        $lines = $withImages
            ? $query->join('market_products', 'market_products.id', '=', 'market_sale_lines.product_id')
                ->get(['market_sale_lines.*', 'market_products.image'])
            : $query->get();
        $returns = $this->table('returns')->where('sale_id', $id)->orderBy('id')->get()
            ->map(fn ($entry) => array_replace((array) $entry, [
                'lines' => $this->decode($entry->lines),
                'payments' => $this->decode($entry->payments),
            ]));

        return array_replace((array) $sale, [
            'lines' => $lines,
            'payments' => $this->decode($sale->payments),
            'returns' => $returns,
        ]);
    }

    private function saveProduct(Request $request): array
    {
        $data = $request->validate([
            'id' => 'sometimes|integer|min:1', 'name' => 'required|string|max:140',
            'barcode' => 'required|string|max:40',
            'category' => 'required|string|max:80', 'price_minor' => self::MONEY,
            'units_per_pack' => 'required|integer|between:1,10000',
            'image' => 'sometimes|nullable|string|max:250000',
        ]);
        $id = (int) ($data['id'] ?? 0);
        unset($data['id']);
        $duplicate = $this->table('products')->where('barcode', $data['barcode'])->where('id', '!=', $id)->exists();
        if ($duplicate) {
            $this->invalid('barcode', 'الباركود مستخدم لمنتج آخر.');
        }
        if (isset($data['image'])) {
            $image = base64_decode($data['image'], true);
            $size = $image === false ? false : @getimagesizefromstring($image);
            if (! $size || ! in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
                || $size[0] > 2048 || $size[1] > 2048) {
                $this->invalid('image', 'اختر صورة JPG أو PNG أو WebP لا تتجاوز 2048 بكسل وحجم 180 كيلوبايت.');
            }
        }
        $data['updated_at'] = now();
        if ($id) {
            $this->product($id);
            $this->table('products')->where('id', $id)->update($data);
        } else {
            $id = $this->table('products')->insertGetId($data + ['created_at' => now()]);
        }

        return ['product' => $this->product($id)];
    }

    private function product(int $id): object
    {
        return $this->table('products')->where('id', $id)->first()
            ?? $this->invalid('product_id', 'المنتج غير موجود.');
    }

    private function receive(Request $request, string $actor): array
    {
        $data = $request->validate([
            'product_id' => 'required|integer|min:1', 'quantity' => 'required|integer|between:1,100000',
            'unit' => 'required|in:unit,pack',
            'cost_minor' => 'nullable|integer|between:0,100000000',
        ]);
        $product = $this->product($data['product_id']);
        $units = (int) $data['quantity'] * ($data['unit'] === 'pack' ? $product->units_per_pack : 1);
        if (Schema::hasColumn('market_products', 'cost_minor')) {
            $cost = isset($data['cost_minor']) && ($product->balance === 0 || $product->cost_minor !== null)
                ? intdiv(($product->cost_minor ?? 0) * $product->balance
                    + (int) $data['cost_minor'] * $units + intdiv($product->balance + $units, 2),
                    $product->balance + $units)
                : null;
            $this->table('products')->where('id', $product->id)->update(['cost_minor' => $cost]);
            $product->cost_minor = $cost;
        }

        return ['product' => $this->move($product, $units, 'receipt', $actor, null, $data), 'units' => $units];
    }

    private function move(object $product, int $units, string $kind, string $actor, ?int $reference, array $details = []): object
    {
        $balance = $product->balance + $units;
        if ($balance < 0 || $balance > 2000000000) {
            $this->invalid('quantity', 'الرصيد غير كافٍ أو الكمية تتجاوز الحد المسموح.');
        }
        $this->table('products')->where('id', $product->id)->update(['balance' => $balance]);
        $this->table('movements')->insert([
            'product_id' => $product->id, 'units' => $units, 'kind' => $kind, 'actor' => $actor,
            'reference_id' => $reference, 'details' => $this->encode($details), 'created_at' => now(),
        ]);
        $product->balance = $balance;

        return $product;
    }

    private function requireShift(?int $id): int
    {
        return $id ?? $this->invalid('shift', 'افتح وردية الصندوق أولًا.');
    }

    private function open(Request $request, ?int $shiftId, string $actor): array
    {
        $data = $request->validate(['opening_minor' => self::MONEY]);
        if ($shiftId) {
            $this->invalid('shift', 'الوردية مفتوحة بالفعل.');
        }
        $id = $this->table('shifts')->insertGetId($data + ['opened_by' => $actor, 'opened_at' => now()]);
        $this->table('register')->where('id', 1)->update(['shift_id' => $id]);

        return ['shift_id' => $id];
    }

    private function expected(object $shift): int
    {
        return $shift->opening_minor + (int) $this->table('register_entries')->where('shift_id', $shift->id)->sum('cash_minor');
    }

    private function close(Request $request, ?int $shiftId, string $actor): array
    {
        $id = $this->requireShift($shiftId);
        $data = $request->validate(['counted_minor' => self::MONEY, 'expected_minor' => 'required|integer', 'shift_id' => 'required|integer']);
        if ($this->table('holds')->where('shift_id', $id)->exists()) {
            $this->invalid('shift', 'سوِّ الفواتير المعلقة قبل إغلاق الوردية.');
        }
        $expected = $this->expected($this->table('shifts')->where('id', $id)->first());
        if ((int) $data['shift_id'] !== $id || (int) $data['expected_minor'] !== $expected) {
            $this->invalid('shift', 'تغيّرت حركة الصندوق. راجع الإجمالي قبل إعادة المحاولة.');
        }
        unset($data['shift_id']);
        $this->table('shifts')->where('id', $id)->update($data + ['closed_by' => $actor, 'closed_at' => now()]);
        $this->table('register')->where('id', 1)->update(['shift_id' => null]);

        return ['shift_id' => $id, 'difference_minor' => $data['counted_minor'] - $expected];
    }

    private function draftRules(): array
    {
        return [
            'customer' => 'nullable|string|max:120', 'discount' => 'required|integer|between:0,99',
            'lines' => 'required|array|min:1|max:100', 'lines.*' => 'array:product_id,quantity,price_minor',
            'lines.*.product_id' => 'required|integer|min:1|distinct',
            'lines.*.quantity' => 'required|integer|between:1,100000',
            'lines.*.price_minor' => self::MONEY,
        ];
    }

    private function paymentRules(): array
    {
        return [
            'payments' => 'required|array:cash,card,credit',
            'payments.cash' => self::MONEY,
            'payments.card' => self::MONEY,
            'payments.credit' => self::MONEY,
        ];
    }

    private function hold(Request $request, ?int $shiftId, string $actor): array
    {
        $data = $request->validate($this->draftRules() + ['hold_id' => 'sometimes|integer|min:1']);
        $shift = $this->requireShift($shiftId);
        $id = $data['hold_id'] ?? null;
        unset($data['hold_id']);
        foreach ($data['lines'] as &$line) {
            $line['product'] = (array) $this->product($line['product_id']);
            unset($line['product']['image']);
        }
        unset($line);
        $holds = $this->table('holds')->where('shift_id', $shift);
        if ($id) {
            if (! $holds->where('id', $id)->update(['draft' => $this->encode($data)])) {
                // MySQL may report zero affected rows for an unchanged draft.
                abort_unless($holds->exists(), 404);
            }
        } else {
            if ($holds->count() >= 100) {
                $this->invalid('hold', 'وصلت للحد الأعلى للفواتير المعلقة.');
            }
            $id = $this->table('holds')->insertGetId([
                'shift_id' => $shift, 'actor' => $actor,
                'draft' => $this->encode($data), 'created_at' => now(),
            ]);
        }

        return ['hold_id' => $id];
    }

    private function discard(Request $request, ?int $shiftId): array
    {
        $shift = $this->requireShift($shiftId);
        $data = $request->validate(['hold_id' => 'required|integer|min:1']);
        abort_unless($this->table('holds')->where('shift_id', $shift)->where('id', $data['hold_id'])->delete(), 404);

        return ['discarded' => true];
    }

    private function sale(Request $request, ?int $shiftId, string $actor): array
    {
        $shift = $this->requireShift($shiftId);
        $data = $request->validate($this->draftRules() + $this->paymentRules() + [
            'hold_id' => 'sometimes|integer|min:1', 'shift_id' => 'required|integer|min:1',
            'cash_received_minor' => 'sometimes|integer|min:0|max:100000000000',
        ]);
        if ((int) $data['shift_id'] !== $shift) {
            $this->invalid('shift', 'تغيّرت الوردية. راجع الفاتورة قبل الدفع.');
        }
        $hold = isset($data['hold_id']) ? $this->table('holds')->where('shift_id', $shift)->where('id', $data['hold_id']) : null;
        abort_if($hold && ! $hold->exists(), 404);
        $products = [];
        $lines = [];
        $total = 0;
        foreach ($data['lines'] as $line) {
            $product = $this->product($line['product_id']);
            if ((int) $line['price_minor'] !== $product->price_minor) {
                $this->invalid('price', 'تغيّر سعر '.$product->name.'، راجع السعر قبل الدفع.');
            }
            if ($line['quantity'] > $product->balance) {
                $this->invalid('quantity', 'الرصيد المتاح لا يكفي لمنتج '.$product->name.'.');
            }
            $unit = intdiv($product->price_minor * (100 - $data['discount']) + 50, 100);
            $total += $unit * $line['quantity'];
            $products[$product->id] = $product;
            $lines[] = ['product_id' => $product->id, 'name' => $product->name,
                'quantity' => (int) $line['quantity'], 'unit_minor' => $unit];
        }
        $payments = array_map('intval', $data['payments']);
        $received = (int) ($data['cash_received_minor'] ?? $payments['cash']);
        if ($received < $payments['cash']) {
            $this->invalid('cash_received_minor', 'النقد المستلم أقل من حصة النقد المطلوبة.');
        }
        if (array_sum($payments) !== $total || ($payments['credit'] && empty($data['customer']))) {
            $this->invalid('payments', 'طابق الدفعات مع الإجمالي وحدّد الزبون للبيع الآجل.');
        }
        $id = $this->table('sales')->insertGetId([
            'shift_id' => $shift, 'actor' => $actor, 'customer' => $data['customer'] ?? null,
            'discount' => $data['discount'], 'total_minor' => $total,
            'change_minor' => $received - $payments['cash'],
            'payments' => $this->encode($payments), 'created_at' => now(),
        ]);
        foreach ($lines as $line) {
            $product = $products[$line['product_id']];
            $cost = property_exists($product, 'cost_minor') ? ['cost_minor' => $product->cost_minor] : [];
            $this->table('sale_lines')->insert($line + ['sale_id' => $id] + $cost);
            $this->move($product, -$line['quantity'], 'sale', $actor, $id);
        }
        $this->register($shift, 'sale', $id, $payments['cash']);
        $hold?->delete();

        return ['invoice' => $this->invoice($id, false)];
    }

    private function register(int $shift, string $kind, int $reference, int $cash): void
    {
        $this->table('register_entries')->insert([
            'shift_id' => $shift, 'kind' => $kind, 'reference_id' => $reference, 'cash_minor' => $cash,
        ]);
    }

    private function refund(Request $request, ?int $shiftId, string $actor): array
    {
        $shift = $this->requireShift($shiftId);
        $data = $request->validate($this->paymentRules() + [
            'sale_id' => 'required|integer|min:1',
            'return_id' => 'sometimes|integer|min:1', 'revision' => 'required|integer|min:0',
            'reason' => 'required|string|min:3|max:250',
            'lines' => 'required|array|min:1|max:100', 'lines.*' => 'array:line_id,quantity,unit_minor,restock',
            'lines.*.line_id' => 'required|integer|min:1|distinct',
            'lines.*.quantity' => 'required|integer|between:1,100000',
            'lines.*.unit_minor' => self::MONEY, 'lines.*.restock' => 'required|boolean',
        ]);
        $invoice = $this->invoice((int) $data['sale_id'], false);
        $saleLines = $invoice['lines']->keyBy('id');
        $editId = (int) ($data['return_id'] ?? 0);
        $prior = $invoice['returns']->firstWhere('id', $editId);
        if (($editId && ! $prior) || (int) $data['revision'] !== ($prior['revision'] ?? 0)) {
            $this->invalid('revision', 'تغيّر المرتجع. افتح الفاتورة مرة ثانية.');
        }
        $zero = ['cash' => 0, 'card' => 0, 'credit' => 0];
        $usedPayments = $zero;
        $usedUnits = [];
        $byProduct = [];
        foreach ($invoice['returns'] as $return) {
            if ($return['id'] === $editId) {
                foreach ($return['lines'] as $line) {
                    $product = $saleLines[$line['line_id']]->product_id;
                    $byProduct[$product] = ($byProduct[$product] ?? 0) - ($line['restock'] ? $line['quantity'] : 0);
                }
                continue;
            }
            foreach ($return['lines'] as $line) {
                $usedUnits[$line['line_id']] = ($usedUnits[$line['line_id']] ?? 0) + $line['quantity'];
            }
            foreach ($zero as $method => $_) {
                $usedPayments[$method] += $return['payments'][$method];
            }
        }
        $amount = 0;
        foreach ($data['lines'] as $line) {
            $sold = $saleLines->get($line['line_id']);
            if (! $sold || $line['unit_minor'] > $sold->unit_minor
                || $line['quantity'] + ($usedUnits[$line['line_id']] ?? 0) > $sold->quantity) {
                $this->invalid('lines', 'راجع كمية الإرجاع وسعر الوحدة من الفاتورة الأصلية.');
            }
            $amount += $line['quantity'] * $line['unit_minor'];
            $product = $sold->product_id;
            $byProduct[$product] = ($byProduct[$product] ?? 0) + ($line['restock'] ? $line['quantity'] : 0);
        }
        $payments = array_map('intval', $data['payments']);
        if (array_sum($payments) !== $amount) {
            $this->invalid('payments', 'مجموع المبالغ المستردة يجب أن يساوي قيمة المرتجع.');
        }
        foreach ($payments as $method => $value) {
            if ($usedPayments[$method] + $value > $invoice['payments'][$method]) {
                $this->invalid('payments', 'قيمة الرد تتجاوز المبلغ المدفوع بهذه الطريقة.');
            }
        }
        $attributes = [
            'revision' => ($prior['revision'] ?? 0) + 1, 'lines' => $this->encode($data['lines']),
            'payments' => $this->encode($payments), 'reason' => $data['reason'],
            'actor' => $actor, 'updated_at' => now(),
        ];
        if ($prior) {
            $this->table('return_revisions')->insert([
                'return_id' => $editId, 'revision' => $prior['revision'], 'snapshot' => $this->encode($prior),
            ]);
            $this->table('returns')->where('id', $editId)->update($attributes);
        } else {
            $editId = $this->table('returns')->insertGetId($attributes + [
                'sale_id' => $invoice['id'], 'created_at' => now(),
            ]);
        }
        foreach ($byProduct as $productId => $difference) {
            if ($difference !== 0) {
                $this->move($this->product($productId), $difference, 'return', $actor, $editId);
            }
        }
        $this->register($shift, 'return', $editId, ($prior['payments']['cash'] ?? 0) - $payments['cash']);

        return ['invoice' => $this->invoice($invoice['id'], false), 'return_id' => $editId];
    }
}
