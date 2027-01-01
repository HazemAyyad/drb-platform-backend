<?php

namespace App\Services\Platform;

use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RestaurantWorkspace
{
    private const READS = ['menu', 'tables', 'orders', 'kitchen', 'report'];
    private const WRITES = ['menu', 'table', 'reserve', 'send', 'advance', 'transfer', 'cancel', 'pay', 'deliver'];
    private const ACTIVE = ['new', 'preparing', 'ready'];
    private const MONEY = 'required|integer|between:0,100000000';
    private const ITEM_STATIONS = ['grill', 'fryer', 'drinks'];

    public static function matches(Request $request): bool
    {
        $method = $request->method();
        $action = Str::afterLast($request->path(), '/');

        return $request->path() === 'api/restaurant/'.$action &&
            in_array($action, match ($method) {
                'GET' => self::READS, 'POST' => self::WRITES, default => [],
            }, true);
    }

    public function handle(Request $request, TenantContext $context): JsonResponse
    {
        ActivityAccess::authorize($request, $context, 'restaurant');
        if (! Schema::hasTable('dining_operations')) {
            throw new TenantAccessDenied('restaurant_not_ready', 503);
        }

        $action = Str::afterLast($request->path(), '/');
        if ($request->isMethod('GET')) {
            return ActivityAccess::response(match ($action) {
                'menu' => $this->menu($request),
                'tables' => $this->floor() + ['currency' => $context->store()->currency],
                'orders' => $this->orders($request),
                'kitchen' => $this->kitchen(),
                'report' => $this->report($context),
            }, $context);
        }
        $id = strtolower((string) $request->header('X-Operation-ID'));
        if (! Str::isUuid($id)) {
            $this->invalid('operation', 'معرّف العملية مطلوب.');
        }
        $actor = $context->token()->platform_user_id;
        $fingerprint = hash('sha256', $action."\n".$this->encode(Arr::sortRecursive($request->all())));

        return ActivityAccess::response(DB::transaction(function () use ($request, $action, $id, $actor, $fingerprint): array {
            $this->table('mutex')->where('id', 1)->lockForUpdate()->firstOrFail();
            $prior = $this->table('operations')->where('id', $id)->first();
            if ($prior) {
                if ($prior->actor !== $actor || ! hash_equals($prior->fingerprint, $fingerprint)) {
                    throw new TenantAccessDenied('restaurant_operation_conflict', 409);
                }

                return $this->decode($prior->result);
            }
            $result = match ($action) {
                'menu' => $this->saveMenu($request),
                'table' => $this->saveTable($request),
                'reserve' => $this->reserve($request),
                'send' => $this->send($request, $actor),
                default => $this->updateOrder($request, $actor, $action),
            };
            $this->table('operations')->insert(['id' => $id, 'actor' => $actor,
                'fingerprint' => $fingerprint, 'result' => $this->encode($result)]);

            return $result;
        }, 3), $context);
    }

    private function table(string $name): Builder
    {
        return DB::table('dining_'.$name);
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function decode(string $data): array
    {
        return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function menu(Request $request): array
    {
        $data = $request->validate(['q' => 'sometimes|nullable|string|max:140',
            'page' => 'sometimes|integer|between:1,10000', 'active' => 'sometimes|boolean']);
        $page = (int) ($data['page'] ?? 1);
        $query = $this->table('menu')->orderBy('category')->orderBy('id');
        if (isset($data['q'])) {
            $query->where('name', 'like', '%'.$data['q'].'%');
        }
        if ($data['active'] ?? false) {
            $query->where('active', true);
        }
        $rows = $query->offset(($page - 1) * 24)->limit(25)->get();

        return ['items' => $rows->take(24)->values(), 'more' => $rows->count() > 24];
    }

    private function saveMenu(Request $request): array
    {
        $data = $request->validate([
            'id' => 'sometimes|integer|min:1', 'name' => 'required|string|max:140',
            'category' => 'required|string|max:80', 'station' => 'required|in:'.implode(',', self::ITEM_STATIONS),
            'price_minor' => self::MONEY, 'large_minor' => self::MONEY, 'extra_minor' => self::MONEY,
            'cost_minor' => 'nullable|integer|between:0,100000000', 'active' => 'required|boolean',
            'image' => 'sometimes|nullable|string|max:250000',
        ]);
        if (isset($data['image'])) {
            $bytes = base64_decode($data['image'], true);
            $size = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (! $size || ! in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
                || $size[0] > 2048 || $size[1] > 2048) {
                $this->invalid('image', 'اختر صورة JPG أو PNG أو WebP ضمن الحجم المسموح.');
            }
        }
        $id = $data['id'] ?? null;
        unset($data['id']);
        if ($id) {
            $this->table('menu')->where('id', $id)->firstOrFail();
            $this->table('menu')->where('id', $id)->update($data);
        } else {
            $id = $this->table('menu')->insertGetId($data);
        }

        return ['id' => $id];
    }

    private function floor(): array
    {
        $orders = $this->table('orders')->where('channel', 'table')->whereIn('status', self::ACTIVE)
            ->get(['id', 'table_id', 'status', 'total_minor', 'paid_minor'])->keyBy('table_id');
        return ['tables' => $this->table('tables')->orderBy('id')->get()
            ->map(fn ($table) => (array) $table + ['order' => $orders->get($table->id)])];
    }

    private function saveTable(Request $request): array
    {
        $data = $request->validate(['id' => 'sometimes|integer|min:1', 'name' => 'required|string|max:80',
            'capacity' => 'required|integer|between:1,24']);
        $id = $data['id'] ?? null;
        unset($data['id']);
        if ($this->table('tables')->where('name', $data['name'])->where('id', '!=', $id ?? 0)->exists()) {
            $this->invalid('name', 'اسم الطاولة مستخدم.');
        }
        if ($id) {
            $this->table('tables')->where('id', $id)->firstOrFail();
            $this->table('tables')->where('id', $id)->update($data);
        } else {
            $id = $this->table('tables')->insertGetId($data);
        }

        return ['id' => $id];
    }

    private function reserve(Request $request): array
    {
        $data = $request->validate(['table_id' => 'required|integer|min:1', 'reserved' => 'required|boolean']);
        $id = (int) $data['table_id'];
        $this->assertTableAvailable($id, null);
        $this->table('tables')->where('id', $id)->update(['reserved' => $data['reserved']]);

        return ['id' => $id];
    }

    private function assertTableAvailable(int $id, ?int $orderId): object
    {
        $table = $this->table('tables')->where('id', $id)->firstOrFail();
        if ($this->table('orders')->where('table_id', $id)->where('id', '!=', $orderId ?? 0)
            ->whereIn('status', self::ACTIVE)->exists()) {
            $this->invalid('table', 'الطاولة مشغولة بطلب آخر.');
        }

        return $table;
    }

    private function orders(Request $request): array
    {
        $data = $request->validate(['id' => 'sometimes|integer|min:1', 'page' => 'sometimes|integer|between:1,10000']);
        if (isset($data['id'])) {
            return ['order' => $this->view($this->order($data['id']))];
        }
        $page = (int) ($data['page'] ?? 1);
        $rows = $this->table('orders')->leftJoin('dining_tables', 'dining_tables.id', '=', 'dining_orders.table_id')
            ->orderByDesc('dining_orders.id')->offset(($page - 1) * 24)->limit(25)->get([
                'dining_orders.id', 'channel', 'status', 'dining_orders.created_at', 'total_minor', 'paid_minor',
                'dining_tables.name as table_name',
            ]);

        return ['orders' => $rows->take(24)->values(), 'more' => $rows->count() > 24];
    }

    private function kitchen(): array
    {
        $rows = $this->table('orders')->leftJoin('dining_tables', 'dining_tables.id', '=', 'dining_orders.table_id')
            ->whereIn('status', self::ACTIVE)->orderBy('sent_at')->limit(250)->get(['dining_orders.*', 'dining_tables.name as table_name']);

        return ['server_time' => now()->getTimestamp(), 'orders' => $rows->map(fn ($row) => $this->view($row, false))];
    }

    private function order(int $id): object
    {
        return $this->table('orders')->leftJoin('dining_tables', 'dining_tables.id', '=', 'dining_orders.table_id')
            ->where('dining_orders.id', $id)->firstOrFail(['dining_orders.*', 'dining_tables.name as table_name']);
    }

    private function view(object $row, bool $payments = true): array
    {
        return (array) $row + ['sent_epoch' => \Illuminate\Support\Carbon::parse($row->sent_at)->getTimestamp(),
            'items' => $this->decode($row->lines),
            'payments' => $payments ? $this->table('payments')->where('order_id', $row->id)->orderBy('id')->get() : [],
        ];
    }

    private function revision(object $order, int $expected): void
    {
        if ((int) $order->revision !== $expected) {
            $this->invalid('revision', 'تغيّر الطلب على جهاز آخر. افتحه مرة ثانية.');
        }
    }

    private function send(Request $request, string $actor): array
    {
        $data = $request->validate([
            'id' => 'sometimes|integer|min:1', 'revision' => 'required|integer|min:0',
            'channel' => 'required|in:table,takeaway,pickup',
            'table_id' => 'nullable|required_if:channel,table|integer|min:1',
            'items' => 'required|array|min:1|max:80', 'items.*' => 'array:item_id,quantity,large,extra,note,unit_minor',
            'items.*.item_id' => 'required|integer|min:1', 'items.*.quantity' => 'required|integer|between:1,100',
            'items.*.large' => 'required|boolean', 'items.*.extra' => 'required|boolean',
            'items.*.note' => 'nullable|string|max:160', 'items.*.unit_minor' => 'required|integer|min:0|max:300000000',
        ]);
        $order = isset($data['id']) ? $this->order($data['id']) : null;
        if ($order) {
            $this->revision($order, $data['revision']);
            if (! in_array($order->status, ['new', 'preparing'], true)) {
                $this->invalid('status', 'هذا الطلب لا يقبل التعديل بعد اكتمال التحضير.');
            }
        }
        $tableId = $data['channel'] === 'table' ? (int) $data['table_id'] : null;
        if ($tableId !== null) {
            $this->assertTableAvailable($tableId, $order?->id);
            $this->table('tables')->where('id', $tableId)->update(['reserved' => false]);
        }
        $menu = $this->table('menu')->whereIn('id', array_column($data['items'], 'item_id'))->get()->keyBy('id');
        $oldItems = $order ? $this->decode($order->lines) : [];
        $lines = [];
        $seen = [];
        $total = 0;
        $cost = 0;
        foreach ($data['items'] as $raw) {
            $quantity = (int) $raw['quantity'];
            $choice = ['item_id' => (int) $raw['item_id'], 'large' => (bool) $raw['large'],
                'extra' => (bool) $raw['extra'], 'note' => trim($raw['note'] ?? '')];
            $key = $this->encode($choice);
            if (isset($seen[$key])) {
                $this->invalid('items', 'ادمج الكميات للبنود المتطابقة.');
            }
            $seen[$key] = true;
            $old = collect($oldItems)->first(fn ($row) => Arr::only($row, array_keys($choice)) == $choice);
            $item = $menu->get($raw['item_id']);
            if ((! $item || ! $item->active) && (! $old || $quantity > $old['quantity'])) {
                $this->invalid('items', 'في صنف موقوف. احذفه أو عدّل الكمية.');
            }
            if ($old) {
                $unit = $old['unit_minor'];
                $unitCost = $old['cost_minor'];
                $name = $old['name'];
                $station = $old['station'];
            } else {
                if (($choice['large'] && ! $item->large_minor) || ($choice['extra'] && ! $item->extra_minor)) {
                    $this->invalid('items', 'خيارات الصنف تغيّرت. أعد اختياره من المنيو.');
                }
                $unit = $item->price_minor + ($choice['large'] ? $item->large_minor : 0)
                    + ($choice['extra'] ? $item->extra_minor : 0);
                $unitCost = $choice['large'] || $choice['extra'] ? null : $item->cost_minor;
                $name = $item->name;
                $station = $item->station;
            }
            if ((int) $raw['unit_minor'] !== $unit) {
                $this->invalid('price', 'تغيّر السعر. أعد اختيار الصنف قبل إرسال الطلب.');
            }
            $total += $unit * $quantity;
            $cost = $cost === null || $unitCost === null ? null : $cost + $unitCost * $quantity;
            $lines[] = $choice + ['quantity' => $quantity, 'unit_minor' => $unit, 'cost_minor' => $unitCost,
                'name' => $name, 'station' => $station];
        }
        $attributes = ['table_id' => $tableId, 'channel' => $data['channel'],
            'lines' => $this->encode($lines), 'total_minor' => $total, 'cost_minor' => $cost];
        if ($order) {
            $this->record($order, 'edit', $actor, $attributes, $this->view($order, false));
            $id = $order->id;
        } else {
            $id = $this->table('orders')->insertGetId($attributes + [
                'status' => 'new', 'revision' => 1, 'sent_at' => now(), 'actor' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($id, 1, 'send', $actor, []);
        }

        return ['order' => $this->view($this->order($id))];
    }

    private function updateOrder(Request $request, string $actor, string $action): array
    {
        $data = $request->validate(['id' => 'required|integer|min:1', 'revision' => 'required|integer|min:1'] + match ($action) {
            'transfer' => ['table_id' => 'required|integer|min:1'],
            'cancel' => ['reason' => 'required|string|min:3|max:250'],
            'pay' => ['amount_minor' => 'required|integer|min:0|max:2400000000000', 'method' => 'required|in:cash,card',
                'split_size' => 'required|integer|between:1,8'],
            default => [],
        });
        $order = $this->order($data['id']);
        $this->revision($order, $data['revision']);
        $changes = match ($action) {
            'advance' => ['status' => match ($order->status) {
                'new' => 'preparing', 'preparing' => 'ready',
                default => $this->invalid('status', 'الطلب في حالة لا تسمح بتغيير التحضير.'),
            }],
            'transfer' => $this->transfer($order, (int) $data['table_id']),
            'cancel' => $this->cancel($order, $data['reason']),
            'pay' => $this->pay($order, $data, $actor),
            'deliver' => $this->deliver($order, $actor),
        };
        $this->record($order, $action, $actor, $changes, $data);

        return ['order' => $this->view($this->order($order->id))];
    }

    private function transfer(object $order, int $id): array
    {
        if ($order->channel !== 'table' || ! in_array($order->status, self::ACTIVE, true)) {
            $this->invalid('table', 'يمكن نقل طلب مفتوح مرتبط بطاولة فقط.');
        }
        $table = $this->assertTableAvailable($id, $order->id);
        if ($table->reserved) {
            $this->invalid('table', 'اختر طاولة متاحة وغير محجوزة.');
        }

        return ['table_id' => $id];
    }

    private function cancel(object $order, string $reason): array
    {
        if (! in_array($order->status, self::ACTIVE, true) || $this->table('payments')->where('order_id', $order->id)->exists()) {
            $this->invalid('status', 'الطلب مغلق أو عليه دفعة مسجلة ولا يمكن إلغاؤه من هنا.');
        }

        return ['status' => 'cancelled', 'cancel_reason' => $reason];
    }

    private function pay(object $order, array $data, string $actor): array
    {
        if ($order->status !== 'ready') {
            $this->invalid('status', 'لازم يكون الطلب جاهز قبل الدفع.');
        }
        $completed = $this->table('payments')->where('order_id', $order->id)->count();
        $size = (int) $data['split_size'];
        if (($order->split_size !== null && (int) $order->split_size !== $size) || $completed >= $size) {
            $this->invalid('split_size', 'عدد الحصص مثبت أو فاتورة الطلب مسددة.');
        }
        $remaining = $order->total_minor - $order->paid_minor;
        $unpaid = $size - $completed;
        $portion = $unpaid === 1 ? $remaining : intdiv($remaining, $unpaid);
        if ((int) $data['amount_minor'] !== $portion || ($size > 1 && $portion <= 0)) {
            $this->invalid('amount_minor', 'المبلغ لا يساوي الحصة المطلوبة. راجع الرصيد المتبقي.');
        }
        $this->table('payments')->insert([
            'order_id' => $order->id, 'amount_minor' => $portion,
            'method' => $data['method'], 'actor' => $actor, 'created_at' => now(),
        ]);

        return ['paid_minor' => $order->paid_minor + $portion, 'split_size' => $size];
    }

    private function deliver(object $order, string $actor): array
    {
        if ($order->status !== 'ready' || $order->split_size === null || (int) $order->total_minor !== (int) $order->paid_minor) {
            $this->invalid('delivery', 'كمّل دفع الحساب قبل تسليم الطلب.');
        }

        return ['status' => 'delivered', 'closed_by' => $actor, 'delivered_at' => now()];
    }

    private function record(object $order, string $kind, string $actor, array $changes, array $details): void
    {
        $version = $order->revision + 1;
        $this->table('orders')->where('id', $order->id)->update($changes + ['revision' => $version, 'updated_at' => now()]);
        $this->event($order->id, $version, $kind, $actor, $details);
    }

    private function event(int $id, int $version, string $kind, string $actor, array $details): void
    {
        $this->table('order_events')->insert(['order_id' => $id, 'version' => $version, 'kind' => $kind,
            'actor' => $actor, 'details' => $this->encode($details), 'created_at' => now()]);
    }

    private function report(TenantContext $context): array
    {
        $store = $context->store();
        $today = now($store->timezone)->startOfDay();
        $week = [];
        for ($offset = 6; $offset >= 0; $offset--) {
            $day = $today->copy()->subDays($offset);
            $start = $day->copy()->utc();
            $end = $day->copy()->addDay()->utc();
            $paid = $this->table('payments')->where('created_at', '>=', $start)->where('created_at', '<', $end);
            $week[] = ['day' => $day->toDateString(), 'net_minor' => (int) $paid->sum('amount_minor')];
        }
        $delivered = fn () => $this->table('orders')->where('status', 'delivered')->where('delivered_at', '>=', $today->copy()->utc());
        $items = [];
        foreach ($delivered()->select('lines')->cursor() as $row) {
            foreach ($this->decode($row->lines) as $line) {
                $id = $line['item_id'];
                $items[$id] ??= ['name' => $line['name'], 'quantity' => 0];
                $items[$id]['quantity'] += $line['quantity'];
            }
        }
        usort($items, fn ($a, $b) => $b['quantity'] <=> $a['quantity']);
        $known = $delivered()->whereNotNull('cost_minor');
        $knownCount = (clone $known)->count();

        return [
            'currency' => $store->currency, 'week' => $week, 'top' => array_slice($items, 0, 5),
            'open' => $this->table('orders')->whereIn('status', self::ACTIVE)->count(),
            'ready' => $this->table('orders')->where('status', 'ready')->count(),
            'late' => $this->table('orders')->whereIn('status', ['new', 'preparing'])->where('sent_at', '<=', now()->subMinutes(15))->count(),
            'delivered' => $delivered()->count(),
            'profit_minor' => $knownCount ? (int) (clone $known)->sum('total_minor') - (int) $known->sum('cost_minor') : null,
            'known_cost_orders' => $knownCount,
            'recent' => $this->table('orders')->orderByDesc('id')->limit(4)
                ->get(['id', 'status', 'total_minor']),
        ];
    }
}
