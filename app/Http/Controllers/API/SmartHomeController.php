<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\SmartDeviceActivityLogResource;
use App\Http\Resources\SmartDeviceFunctionResource;
use App\Http\Resources\SmartDeviceResource;
use App\Http\Resources\SmartDeviceScheduleResource;
use App\Http\Resources\SmartHomeEventLogResource;
use App\Http\Resources\SmartHomeResource;
use App\Http\Resources\SmartRoomResource;
use App\Http\Resources\SmartSceneResource;
use App\Models\EmployeeDetail;
use App\Models\SmartDevice;
use App\Models\SmartDeviceActivityLog;
use App\Models\SmartDeviceEmployeePermission;
use App\Models\SmartDeviceFunction;
use App\Models\SmartHome;
use App\Models\SmartHomeEmployeePermission;
use App\Models\SmartHomeEventLog;
use App\Models\SmartHomeTuyaUser;
use App\Models\SmartRoom;
use App\Models\SmartRoomEmployeePermission;
use App\Models\SmartScene;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SmartHomeController extends Controller
{
    public function bootstrap(Request $request)
    {
        $isAdmin = $request->user()?->type === 'admin';
        $employeeId = $request->user()?->employee?->id;
        $owners = collect();

        if ($isAdmin) {
            $owners = User::query()
                ->select('id', 'name', 'phone', 'type')
                ->whereHas('smartDevices')
                ->withCount([
                    'smartHomes as homes_count',
                    'smartDevices as devices_count',
                    'smartDevices as online_devices_count' => fn (Builder $query) => $query->where('online', true),
                ])
                ->orderBy('name')
                ->get()
                ->map(fn (User $user) => [
                    'id' => (int) $user->id,
                    'name' => $user->name,
                    'phone' => $user->phone,
                    'type' => $user->type,
                    'homes_count' => (int) ($user->homes_count ?? 0),
                    'devices_count' => (int) ($user->devices_count ?? 0),
                    'online_devices_count' => (int) ($user->online_devices_count ?? 0),
                ]);
        }

        $employeeOwnerId = ! $isAdmin && $employeeId ? $this->employeeOwnerId($employeeId) : null;
        $ownerId = $isAdmin
            ? ($request->filled('user_id')
                ? (int) $request->input('user_id')
                : (int) ($owners->first()['id'] ?? $request->user()->id))
            : (int) ($employeeOwnerId ?: $request->user()->id);
        $request->merge(['user_id' => $ownerId, 'include_debug' => true]);

        $mapping = SmartHomeTuyaUser::firstOrCreate(['user_id' => $ownerId], [
            'region' => config('platform.mode') === 'platform' ? \App\Services\Platform\SmartHomeWorkspace::settings()['region'] : config('services.tuya.region'),
        ]);
        $homes = SmartHome::query()
            ->where('user_id', $ownerId)
            ->when(! $isAdmin, fn (Builder $query) => $this->applyEmployeeHomeScope($query, $employeeId, 'can_view'))
            ->withCount(['rooms', 'devices'])
            ->withCount(['devices as online_devices_count' => fn (Builder $query) => $query->where('online', true)])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $hasUnassignedDevices = SmartDevice::query()
            ->where('user_id', $ownerId)
            ->whereNull('smart_home_id');
        $this->applyEmployeeDeviceScope($hasUnassignedDevices, $request, 'view');
        $hasUnassignedDevices = $hasUnassignedDevices->exists();
        $unassigned = (string) $request->input('home_id') === 'unassigned'
            || (! $isAdmin && $homes->isEmpty() && $hasUnassignedDevices);
        $home = null;
        if (! $unassigned) {
            $requestedHomeId = $request->integer('home_id');
            $home = $requestedHomeId > 0
                ? $homes->firstWhere('id', $requestedHomeId)
                : ($homes->firstWhere('is_default', true) ?? $homes->first());
            abort_if($requestedHomeId > 0 && ! $home, 404);
        }

        $rooms = collect();
        $scenes = collect();
        $devicesQuery = SmartDevice::query()
            ->with(['room:id,name,tuya_room_id', 'functions'])
            ->where(fn (Builder $query) => $query
                ->where('user_id', $ownerId)
                ->orWhereHas('home', fn (Builder $query) => $query->where('user_id', $ownerId)));

        if ($unassigned) {
            $devicesQuery->whereNull('smart_home_id');
        } elseif ($home) {
            $rooms = SmartRoom::query()
                ->where('smart_home_id', $home->id)
                ->when(! $isAdmin, fn (Builder $query) => $this->applyEmployeeRoomScope($query, $employeeId, 'can_view'))
                ->withCount('devices')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();
            $devicesQuery->where('smart_home_id', $home->id);
            $scenes = SmartScene::withTrashed()
                ->where('user_id', $ownerId)
                ->where('smart_home_id', $home->id)
                ->where(fn (Builder $query) => $query
                    ->whereNull('deleted_at')
                    ->orWhereNotNull('tuya_scene_id'))
                ->when(! $isAdmin, fn (Builder $query) => $query->whereRaw('1 = 0'))
                ->orderByRaw('deleted_at IS NOT NULL DESC')
                ->orderByDesc('enabled')
                ->orderBy('name')
                ->get();
        } else {
            $devicesQuery->whereRaw('1 = 0');
        }

        $this->applyEmployeeDeviceScope($devicesQuery, $request, 'view');
        $this->loadDeviceAccess($devicesQuery, $request);

        $devices = $devicesQuery->orderBy('display_order')->orderBy('name')->get();
        $devices->each(fn (SmartDevice $device) => $this->syncDeviceFunctions($device));
        $devices->load(['room:id,name,tuya_room_id', 'functions']);

        return response()->json([
            'status' => 'success',
            'selected_owner_id' => $ownerId,
            'selected_home_id' => $home?->id,
            'unassigned' => $unassigned,
            'has_unassigned_devices' => $hasUnassignedDevices,
            'owners' => $owners,
            'tuya_user' => [
                'user_id' => (int) $mapping->user_id,
                'tuya_uid' => $mapping->tuya_uid,
                'region' => $mapping->region,
                'last_login_at' => $mapping->last_login_at?->toISOString(),
                'linked' => filled($mapping->tuya_uid),
                'uid_login' => $this->tuyaUidLoginPayload($ownerId),
            ],
            'homes' => SmartHomeResource::collection($homes),
            'rooms' => SmartRoomResource::collection($rooms),
            'devices' => SmartDeviceResource::collection($devices),
            'scenes' => SmartSceneResource::collection($scenes),
        ]);
    }

    public function homes(Request $request)
    {
        $userId = $this->requestedOwnerId($request);
        $homes = SmartHome::query()
            ->where('user_id', $userId)
            ->when($request->user()?->type !== 'admin', function (Builder $query) use ($request) {
                $employeeId = $request->user()?->employee?->id;
                $this->applyEmployeeHomeScope($query, $employeeId, 'can_view');
            })
            ->withCount(['rooms', 'devices'])
            ->withCount(['devices as online_devices_count' => fn (Builder $query) => $query->where('online', true)])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'homes' => SmartHomeResource::collection($homes),
        ]);
    }

    public function owners(Request $request)
    {
        abort_unless($request->user()?->type === 'admin', 403);

        $owners = User::query()
            ->select('id', 'name', 'phone', 'type')
            ->whereHas('smartDevices')
            ->withCount([
                'smartHomes as homes_count',
                'smartDevices as devices_count',
                'smartDevices as online_devices_count' => fn (Builder $query) => $query->where('online', true),
            ])
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'type' => $user->type,
                'homes_count' => (int) ($user->homes_count ?? 0),
                'devices_count' => (int) ($user->devices_count ?? 0),
                'online_devices_count' => (int) ($user->online_devices_count ?? 0),
            ]);

        return response()->json([
            'status' => 'success',
            'owners' => $owners,
        ]);
    }

    public function storeHome(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'tuya_home_id' => ['nullable', 'string', 'max:128'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'geo_name' => ['nullable', 'string', 'max:255'],
            'type' => ['sometimes', 'string', 'max:40', Rule::in([SmartHome::TYPE_HOME, SmartHome::TYPE_COMPANY])],
            'is_default' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in([SmartHome::STATUS_ACTIVE, SmartHome::STATUS_ARCHIVED])],
            'raw_metadata' => ['nullable', 'array'],
        ]);

        $home = DB::transaction(function () use ($request, $data) {
            $userId = $this->requestedOwnerId($request);
            $isDefault = (bool) ($data['is_default'] ?? ! SmartHome::where('user_id', $userId)->exists());

            if ($isDefault) {
                SmartHome::where('user_id', $userId)->update(['is_default' => false]);
            }

            return SmartHome::create([
                ...$data,
                'user_id' => $userId,
                'type' => $data['type'] ?? SmartHome::TYPE_HOME,
                'is_default' => $isDefault,
                'status' => $data['status'] ?? SmartHome::STATUS_ACTIVE,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'تم إنشاء المنزل الذكي',
            'home' => new SmartHomeResource($this->homeQuery($request, $home->id)->first()),
        ], 201);
    }

    public function showHome(Request $request, int $id)
    {
        return response()->json([
            'status' => 'success',
            'home' => new SmartHomeResource($this->readableHomeQuery($request, $id)->firstOrFail()),
        ]);
    }

    public function updateHome(Request $request, int $id)
    {
        $home = $this->ownedHome($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'tuya_home_id' => ['nullable', 'string', 'max:128'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'geo_name' => ['nullable', 'string', 'max:255'],
            'type' => ['sometimes', 'string', 'max:40', Rule::in([SmartHome::TYPE_HOME, SmartHome::TYPE_COMPANY])],
            'is_default' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in([SmartHome::STATUS_ACTIVE, SmartHome::STATUS_ARCHIVED])],
            'raw_metadata' => ['nullable', 'array'],
        ]);

        DB::transaction(function () use ($request, $home, $data) {
            if (($data['is_default'] ?? false) === true) {
                SmartHome::where('user_id', $this->requestedOwnerId($request))->whereKeyNot($home->id)->update(['is_default' => false]);
            }
            $home->update($data);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'تم تحديث المنزل الذكي',
            'home' => new SmartHomeResource($this->homeQuery($request, $home->id)->first()),
        ]);
    }

    public function destroyHome(Request $request, int $id)
    {
        $home = $this->ownedHome($request, $id);
        $home->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'تم حذف المنزل الذكي',
        ]);
    }

    public function rooms(Request $request, int $homeId)
    {
        $this->readableHome($request, $homeId);

        $rooms = SmartRoom::query()
            ->where('smart_home_id', $homeId)
            ->withCount('devices')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'rooms' => SmartRoomResource::collection($rooms),
        ]);
    }

    public function storeRoom(Request $request, int $homeId)
    {
        $this->ownedHome($request, $homeId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'tuya_room_id' => ['nullable', 'string', 'max:128'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $room = SmartRoom::create([
            ...$data,
            'smart_home_id' => $homeId,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم إنشاء الغرفة',
            'room' => new SmartRoomResource($room),
        ], 201);
    }

    public function updateRoom(Request $request, int $id)
    {
        $room = $this->ownedRoom($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'tuya_room_id' => ['nullable', 'string', 'max:128'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $room->update($data);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تحديث الغرفة',
            'room' => new SmartRoomResource($room),
        ]);
    }

    public function destroyRoom(Request $request, int $id)
    {
        $room = $this->ownedRoom($request, $id);
        SmartDevice::where('smart_room_id', $room->id)->update(['smart_room_id' => null]);
        $room->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'تم حذف الغرفة',
        ]);
    }

    public function devices(Request $request)
    {
        $query = SmartDevice::query()
            ->with(['room:id,name,tuya_room_id', 'functions'])
            ->where(fn (Builder $query) => $query
                ->where('user_id', $this->requestedOwnerId($request))
                ->orWhereHas('home', fn (Builder $query) => $query->where('user_id', $this->requestedOwnerId($request))));
        $this->applyEmployeeDeviceScope($query, $request, 'view');
        $this->loadDeviceAccess($query, $request);

        if ($request->filled('home_id')) {
            if ((string) $request->input('home_id') === 'unassigned') {
                $query->whereNull('smart_home_id');
            } else {
                $this->readableHome($request, (int) $request->input('home_id'));
                $query->where('smart_home_id', (int) $request->input('home_id'));
            }
        }

        if ($request->filled('room_id')) {
            $room = $this->readableRoom($request, (int) $request->input('room_id'));
            $query->where('smart_room_id', $room->id);
        }

        if ($request->filled('online')) {
            $query->where('online', $request->boolean('online'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('category', 'like', "%{$search}%")
                ->orWhere('product_name', 'like', "%{$search}%"));
        }

        $perPage = min(max((int) $request->input('per_page', 50), 1), 100);

        $devices = $query->orderBy('display_order')->orderBy('name')->paginate($perPage);
        $devices->getCollection()->each(fn (SmartDevice $device) => $this->syncDeviceFunctions($device));
        $devices->getCollection()->load('functions');

        return response()->json([
            'status' => 'success',
            'devices' => $devices->through(fn (SmartDevice $device) => (new SmartDeviceResource($device))->resolve($request)),
        ]);
    }

    public function showDevice(Request $request, int $id)
    {
        $device = $this->readableDevice($request, $id)->load('room:id,name,tuya_room_id');
        $this->syncDeviceFunctions($device);

        return response()->json([
            'status' => 'success',
            'device' => new SmartDeviceResource($device->fresh()->load(['room:id,name,tuya_room_id', 'functions'])),
        ]);
    }

    public function registerDevice(Request $request)
    {
        $data = $this->validateDevicePayload($request, true);
        $home = $this->ownedHome($request, (int) $data['smart_home_id']);
        $roomId = $this->validRoomId($request, $data['smart_room_id'] ?? null, $home->id);

        $device = DB::transaction(function () use ($request, $data, $home, $roomId) {
            $device = SmartDevice::withTrashed()->where('tuya_device_id', $data['tuya_device_id'])->first();
            $payload = $this->devicePayload($data, $home->id, $roomId, $this->requestedOwnerId($request));

            if ($device) {
                $device->restore();
                $device->update($payload);

                return $device;
            }

            return SmartDevice::create($payload + [
                'paired_at' => $data['paired_at'] ?? now(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'تم تسجيل الجهاز',
            'device' => new SmartDeviceResource(tap($device->fresh(), fn (SmartDevice $device) => $this->syncDeviceFunctions($device))->load(['room:id,name,tuya_room_id', 'functions'])),
        ], 201);
    }

    public function syncDevices(Request $request)
    {
        $data = $request->validate([
            'smart_home_id' => ['required', 'integer'],
            'devices' => ['required', 'array'],
            'devices.*.tuya_device_id' => ['required', 'string', 'max:191'],
            'devices.*.smart_room_id' => ['nullable', 'integer'],
            'devices.*.tuya_product_id' => ['nullable', 'string', 'max:191'],
            'devices.*.tuya_uuid' => ['nullable', 'string', 'max:191'],
            'devices.*.name' => ['required', 'string', 'max:191'],
            'devices.*.category' => ['nullable', 'string', 'max:80'],
            'devices.*.product_name' => ['nullable', 'string', 'max:191'],
            'devices.*.icon' => ['nullable', 'string'],
            'devices.*.protocol' => ['nullable', 'string', 'max:64'],
            'devices.*.online' => ['sometimes', 'boolean'],
            'devices.*.model' => ['nullable', 'string', 'max:191'],
            'devices.*.manufacturer' => ['nullable', 'string', 'max:191'],
            'devices.*.raw_metadata' => ['nullable', 'array'],
            'devices.*.last_status' => ['nullable', 'array'],
            'devices.*.paired_at' => ['nullable', 'date'],
            'devices.*.last_seen_at' => ['nullable', 'date'],
        ]);

        $home = $this->ownedHome($request, (int) $data['smart_home_id']);
        $synced = collect();

        DB::transaction(function () use ($request, $data, $home, &$synced) {
            foreach ($data['devices'] as $item) {
                $roomId = $this->validRoomId($request, $item['smart_room_id'] ?? null, $home->id);
                $device = SmartDevice::withTrashed()->where('tuya_device_id', $item['tuya_device_id'])->first();
                $payload = $this->devicePayload($item, $home->id, $roomId, $this->requestedOwnerId($request));

                if ($device) {
                    $device->restore();
                    $device->update($payload);
                } else {
                    $device = SmartDevice::create($payload + [
                        'paired_at' => $item['paired_at'] ?? now(),
                    ]);
                }
                $this->syncDeviceFunctions($device);
                $synced->push($device->fresh()->load(['room:id,name,tuya_room_id', 'functions']));
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'تمت مزامنة الأجهزة',
            'devices' => SmartDeviceResource::collection($synced),
        ]);
    }

    public function updateDevice(Request $request, int $id)
    {
        $device = $this->readableDevice($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:191'],
            'smart_room_id' => ['nullable', 'integer'],
            'category' => ['nullable', 'string', 'max:80'],
            'product_name' => ['nullable', 'string', 'max:191'],
            'icon' => ['nullable', 'string'],
            'protocol' => ['nullable', 'string', 'max:64'],
            'model' => ['nullable', 'string', 'max:191'],
            'manufacturer' => ['nullable', 'string', 'max:191'],
            'raw_metadata' => ['nullable', 'array'],
        ]);

        if (array_key_exists('smart_room_id', $data)) {
            $data['smart_room_id'] = $this->validRoomId($request, $data['smart_room_id'], $device->smart_home_id);
        }

        $device->update($data);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تحديث الجهاز',
            'device' => new SmartDeviceResource($device->fresh()->load(['room:id,name,tuya_room_id', 'functions'])),
        ]);
    }

    public function reorderDevices(Request $request)
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(['home', 'room', 'unassigned'])],
            'smart_home_id' => ['nullable', 'integer'],
            'smart_room_id' => ['nullable', 'integer'],
            'device_ids' => ['required', 'array', 'min:1', 'max:100'],
            'device_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $ownerId = $this->requestedOwnerId($request);
        $query = SmartDevice::query()->where(fn (Builder $query) => $query
            ->where('user_id', $ownerId)
            ->orWhereHas('home', fn (Builder $query) => $query->where('user_id', $ownerId)));

        if ($data['scope'] === 'unassigned') {
            $query->whereNull('smart_home_id');
        } else {
            abort_if(empty($data['smart_home_id']), 422, 'المنزل مطلوب لحفظ ترتيب الأجهزة');
            $home = $this->readableHome($request, (int) $data['smart_home_id']);
            $query->where('smart_home_id', $home->id);

            if ($data['scope'] === 'room') {
                abort_if(empty($data['smart_room_id']), 422, 'الغرفة مطلوبة لحفظ ترتيب الأجهزة');
                $room = $this->readableRoom($request, (int) $data['smart_room_id']);
                abort_unless((int) $room->smart_home_id === (int) $home->id, 422, 'الغرفة لا تتبع هذا المنزل');
                $query->where('smart_room_id', $room->id);
            }
        }

        $deviceIds = collect($data['device_ids'])->map(fn ($id) => (int) $id)->values();
        $devices = $query->whereIn('id', $deviceIds)->get()->keyBy('id');
        abort_unless($devices->count() === $deviceIds->count(), 422, 'أحد الأجهزة لا يتبع النطاق المحدد');

        DB::transaction(function () use ($deviceIds): void {
            foreach ($deviceIds as $position => $deviceId) {
                SmartDevice::whereKey($deviceId)->update(['display_order' => $position]);
            }
        });

        $ordered = SmartDevice::query()
            ->with(['room:id,name,tuya_room_id', 'functions'])
            ->whereIn('id', $deviceIds)
            ->orderBy('display_order')
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'تم حفظ ترتيب الأجهزة',
            'devices' => SmartDeviceResource::collection($ordered),
        ]);
    }

    public function moveDevice(Request $request, int $id)
    {
        $device = $this->ownedDevice($request, $id);
        $data = $request->validate([
            'smart_home_id' => ['nullable', 'integer'],
            'smart_room_id' => ['nullable', 'integer'],
        ]);

        $homeId = array_key_exists('smart_home_id', $data) && $data['smart_home_id'] !== null
            ? $this->ownedHome($request, (int) $data['smart_home_id'])->id
            : null;
        $roomId = array_key_exists('smart_room_id', $data)
            ? $this->validRoomId($request, $data['smart_room_id'], $homeId)
            : null;

        if ($roomId !== null) {
            $room = $this->ownedRoom($request, $roomId);
            $homeId = (int) $room->smart_home_id;
        }

        $device->update([
            'user_id' => $this->requestedOwnerId($request),
            'smart_home_id' => $homeId,
            'smart_room_id' => $roomId,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم نقل الجهاز',
            'device' => new SmartDeviceResource($device->fresh()->load(['room:id,name,tuya_room_id', 'functions'])),
        ]);
    }

    public function deviceFunctions(Request $request, int $id)
    {
        $device = $this->readableDevice($request, $id);
        $this->syncDeviceFunctions($device);

        return response()->json([
            'status' => 'success',
            'functions' => SmartDeviceFunctionResource::collection(
                $device->fresh()->functions()->orderBy('sort_order')->orderBy('id')->get()
            ),
        ]);
    }

    public function updateDeviceFunction(Request $request, int $deviceId, int $functionId)
    {
        $device = $this->ownedDevice($request, $deviceId);
        $function = $device->functions()->whereKey($functionId)->firstOrFail();
        $data = $request->validate([
            'display_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_visible' => ['sometimes', 'boolean'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        if (array_key_exists('display_name', $data)) {
            $data['display_name'] = trim((string) $data['display_name']);
            abort_if($data['display_name'] === '', 422, 'اسم المفتاح مطلوب');
        }

        $function->update($data);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تحديث المفتاح',
            'function' => new SmartDeviceFunctionResource($function->fresh()),
            'device' => new SmartDeviceResource($device->fresh()->load(['room:id,name,tuya_room_id', 'functions'])),
        ]);
    }

    public function deviceSchedules(Request $request, int $id)
    {
        $device = $this->readableDevice($request, $id);

        return response()->json([
            'status' => 'success',
            'schedules' => SmartDeviceScheduleResource::collection(
                $device->schedules()->orderByDesc('enabled')->orderBy('next_run_at')->get()
            ),
        ]);
    }

    public function storeDeviceSchedule(Request $request, int $id)
    {
        $device = $this->accessibleDevice($request, $id, 'schedule');
        $data = $this->validateSchedulePayload($request);
        $schedule = $device->schedules()->create([
            ...$data,
            'user_id' => (int) $request->user()->id,
            'next_run_at' => $data['enabled'] ? $data['scheduled_at'] : null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تمت إضافة الجدولة',
            'schedule' => new SmartDeviceScheduleResource($schedule),
        ], 201);
    }

    public function updateDeviceSchedule(Request $request, int $deviceId, int $scheduleId)
    {
        $device = $this->accessibleDevice($request, $deviceId, 'schedule');
        $schedule = $device->schedules()->whereKey($scheduleId)->firstOrFail();
        $data = $this->validateSchedulePayload($request);
        $schedule->update([
            ...$data,
            'next_run_at' => $data['enabled'] ? $data['scheduled_at'] : null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تحديث الجدولة',
            'schedule' => new SmartDeviceScheduleResource($schedule->fresh()),
        ]);
    }

    public function destroyDeviceSchedule(Request $request, int $deviceId, int $scheduleId)
    {
        $device = $this->accessibleDevice($request, $deviceId, 'schedule');
        $device->schedules()->whereKey($scheduleId)->firstOrFail()->delete();

        return response()->json(['status' => 'success', 'message' => 'تم حذف الجدولة']);
    }

    public function destroyDevice(Request $request, int $id)
    {
        $device = $this->readableDevice($request, $id);
        $device->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'تم حذف الجهاز',
        ]);
    }

    public function updateDeviceStatus(Request $request, int $id)
    {
        $device = $this->readableDevice($request, $id);
        $data = $request->validate([
            'online' => ['sometimes', 'boolean'],
            'last_status' => ['nullable', 'array'],
            'raw_metadata' => ['nullable', 'array'],
            'last_seen_at' => ['nullable', 'date'],
        ]);

        $device->update([
            ...$data,
            'last_seen_at' => $data['last_seen_at'] ?? now(),
        ]);

        $this->syncDeviceFunctions($device);

        return response()->json([
            'status' => 'success',
            'device' => new SmartDeviceResource($device->fresh()->load(['room:id,name,tuya_room_id', 'functions'])),
        ]);
    }

    public function storeActivityLog(Request $request, int $id)
    {
        $device = $this->accessibleDevice($request, $id, 'control');
        $data = $request->validate([
            'action' => ['required', 'string', 'max:80'],
            'command_code' => ['nullable', 'string', 'max:120'],
            'command_value' => ['nullable', 'array'],
            'success' => ['required', 'boolean'],
            'error_code' => ['nullable', 'string', 'max:120'],
            'error_message' => ['nullable', 'string', 'max:2000'],
        ]);

        $log = SmartDeviceActivityLog::create([
            ...$data,
            'smart_device_id' => $device->id,
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'log' => new SmartDeviceActivityLogResource($log),
        ], 201);
    }

    public function storeControlLog(Request $request, int $id)
    {
        $device = $this->accessibleDevice($request, $id, 'control');
        $data = $request->validate([
            'command_code' => ['required', 'string', 'max:120'],
            'command_value' => ['nullable', 'array'],
            'success' => ['required', 'boolean'],
            'error_code' => ['nullable', 'string', 'max:120'],
            'error_message' => ['nullable', 'string', 'max:2000'],
            'last_status' => ['nullable', 'array'],
            'online' => ['sometimes', 'boolean'],
        ]);

        $log = SmartDeviceActivityLog::create([
            'smart_device_id' => $device->id,
            'user_id' => $request->user()->id,
            'action' => 'tuya_control',
            'command_code' => $data['command_code'],
            'command_value' => $data['command_value'] ?? null,
            'success' => (bool) $data['success'],
            'error_code' => $data['error_code'] ?? null,
            'error_message' => $data['error_message'] ?? null,
        ]);

        if ((bool) $data['success']) {
            $device->update([
                'last_status' => $data['last_status'] ?? $device->last_status,
                'online' => $data['online'] ?? $device->online,
                'last_seen_at' => now(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'log' => new SmartDeviceActivityLogResource($log),
            'device' => new SmartDeviceResource($device->fresh()->load(['room:id,name,tuya_room_id', 'functions'])),
        ], 201);
    }

    public function deviceActivity(Request $request, int $id)
    {
        $device = $this->readableDevice($request, $id);
        $perPage = min(max((int) $request->input('per_page', 30), 1), 100);

        return response()->json([
            'status' => 'success',
            'activity' => SmartDeviceActivityLogResource::collection(
                $device->activityLogs()->with('user:id,name')->latest()->paginate($perPage)
            ),
        ]);
    }

    public function devicePermissions(Request $request, int $id)
    {
        $this->ensureAdmin($request);
        $device = $this->ownedDevice($request, $id);

        return response()->json([
            'status' => 'success',
            'device_id' => (int) $device->id,
            'employees' => $this->smartHomeEmployeesQuery()
                ->with(['user:id,name,phone', 'smartDevicePermissions' => fn ($query) => $query->where('smart_device_id', $device->id)])
                ->orderBy('id')
                ->get()
                ->map(fn (EmployeeDetail $employee) => $this->employeePermissionPayload($employee, $employee->smartDevicePermissions->first())),
        ]);
    }

    public function syncDevicePermissions(Request $request, int $id)
    {
        $this->ensureAdmin($request);
        $device = $this->ownedDevice($request, $id);
        $data = $this->validatePermissionAssignments($request, 'employees');
        $allowedEmployeeIds = $this->smartHomeEmployeesQuery()
            ->whereIn('id', collect($data['employees'])->pluck('employee_id'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        abort_unless(count($allowedEmployeeIds) === count($data['employees']), 422, 'يجب منح الموظف صلاحية المنزل الذكي العامة أولاً');

        DB::transaction(function () use ($device, $data): void {
            $device->employeePermissions()->delete();
            foreach ($data['employees'] as $assignment) {
                $device->employeePermissions()->create($this->normalizedAssignment($assignment));
            }
        });

        return $this->devicePermissions($request, $device->id);
    }

    public function employeeDevices(Request $request, int $employeeId)
    {
        $this->ensureAdmin($request);
        $employee = EmployeeDetail::query()
            ->where('is_suspended', false)
            ->with('user:id,name')
            ->whereKey($employeeId)
            ->firstOrFail();
        $devices = SmartDevice::query()
            ->with([
                'home:id,name,user_id',
                'owner:id,name',
                'room:id,name',
                'employeePermissions' => fn ($query) => $query->where('employee_id', $employee->id),
            ])
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();
        $homes = SmartHome::query()
            ->with(['owner:id,name', 'employeePermissions' => fn ($query) => $query->where('employee_id', $employee->id)])
            ->orderBy('name')
            ->get();
        $rooms = SmartRoom::query()
            ->with(['home:id,name,user_id', 'home.owner:id,name', 'employeePermissions' => fn ($query) => $query->where('employee_id', $employee->id)])
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'employee' => ['id' => (int) $employee->id, 'name' => $employee->user?->name],
            'homes' => $homes->map(fn (SmartHome $home) => $this->scopePermissionPayload(
                $home->id,
                $home->name,
                $home->type,
                $home->owner?->name,
                $home->employeePermissions->first(),
            )),
            'rooms' => $rooms->map(fn (SmartRoom $room) => $this->scopePermissionPayload(
                $room->id,
                $room->name,
                'room',
                collect([$room->home?->name, $room->home?->owner?->name])->filter()->join(' • '),
                $room->employeePermissions->first(),
                $room->smart_home_id,
            )),
            'devices' => $devices->map(function (SmartDevice $device) {
                $permission = $device->employeePermissions->first();

                return [
                    'id' => (int) $device->id,
                    'name' => $device->name,
                    'home_name' => $device->home?->name,
                    'owner_name' => $device->owner?->name,
                    'room_name' => $device->room?->name,
                    'can_view' => (bool) ($permission?->can_view ?? false),
                    'can_control' => (bool) ($permission?->can_control ?? false),
                    'can_schedule' => (bool) ($permission?->can_schedule ?? false),
                ];
            }),
        ]);
    }

    public function syncEmployeeDevices(Request $request, int $employeeId)
    {
        $this->ensureAdmin($request);
        $employee = $this->smartHomeEmployeesQuery()->whereKey($employeeId)->firstOrFail();
        $request->merge([
            'homes' => $request->input('homes', []),
            'rooms' => $request->input('rooms', []),
        ]);
        $data = [
            ...$this->validatePermissionAssignments($request, 'devices', 'smart_device_id'),
            ...$this->validatePermissionAssignments($request, 'homes', 'smart_home_id'),
            ...$this->validatePermissionAssignments($request, 'rooms', 'smart_room_id'),
        ];
        $deviceIds = collect($data['devices'])->pluck('smart_device_id')->map(fn ($id) => (int) $id);
        $existingCount = SmartDevice::query()->whereIn('id', $deviceIds)->count();
        abort_unless($existingCount === $deviceIds->count(), 422, 'أحد الأجهزة المحددة غير موجود');
        $homeIds = collect($data['homes'])->pluck('smart_home_id')->map(fn ($id) => (int) $id);
        abort_unless(SmartHome::query()->whereIn('id', $homeIds)->count() === $homeIds->count(), 422, 'أحد الأماكن المحددة غير موجود');
        $roomIds = collect($data['rooms'])->pluck('smart_room_id')->map(fn ($id) => (int) $id);
        abort_unless(SmartRoom::query()->whereIn('id', $roomIds)->count() === $roomIds->count(), 422, 'إحدى الغرف المحددة غير موجودة');

        DB::transaction(function () use ($employee, $data): void {
            $employee->smartDevicePermissions()->delete();
            $employee->smartHomePermissions()->delete();
            $employee->smartRoomPermissions()->delete();
            foreach ($data['devices'] as $assignment) {
                $employee->smartDevicePermissions()->create($this->normalizedAssignment($assignment));
            }
            foreach ($data['homes'] as $assignment) {
                $employee->smartHomePermissions()->create($this->normalizedAssignment($assignment));
            }
            foreach ($data['rooms'] as $assignment) {
                $employee->smartRoomPermissions()->create($this->normalizedAssignment($assignment));
            }
        });

        return $this->employeeDevices($request, $employee->id);
    }

    public function eventLogs(Request $request)
    {
        $this->ensureAdmin($request);
        $query = SmartHomeEventLog::query()
            ->where('user_id', $this->requestedOwnerId($request))
            ->latest();

        if ($request->filled('home_id')) {
            $home = $this->readableHome($request, (int) $request->input('home_id'));
            $query->where('smart_home_id', $home->id);
        }

        $perPage = min(max((int) $request->input('per_page', 30), 1), 100);

        return response()->json([
            'status' => 'success',
            'logs' => SmartHomeEventLogResource::collection($query->paginate($perPage)),
        ]);
    }

    public function storeEventLog(Request $request)
    {
        $data = $request->validate([
            'smart_home_id' => ['nullable', 'integer'],
            'event' => ['required', 'string', 'max:100'],
            'success' => ['required', 'boolean'],
            'error_code' => ['nullable', 'string', 'max:160'],
            'message' => ['nullable', 'string', 'max:4000'],
            'context' => ['nullable', 'array'],
        ]);

        if (! empty($data['smart_home_id'])) {
            $home = $this->ownedHome($request, (int) $data['smart_home_id']);
            $data['smart_home_id'] = $home->id;
        }

        $log = SmartHomeEventLog::create([
            ...$data,
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'log' => new SmartHomeEventLogResource($log),
        ], 201);
    }

    public function tuyaUser(Request $request)
    {
        $userId = $this->requestedOwnerId($request);
        $mapping = SmartHomeTuyaUser::firstOrCreate(['user_id' => $userId], [
            'region' => config('platform.mode') === 'platform' ? \App\Services\Platform\SmartHomeWorkspace::settings()['region'] : config('services.tuya.region'),
        ]);
        $login = $this->tuyaUidLoginPayload($userId);

        return response()->json([
            'status' => 'success',
            'tuya_user' => [
                'user_id' => (int) $mapping->user_id,
                'tuya_uid' => $mapping->tuya_uid,
                'region' => $mapping->region,
                'last_login_at' => $mapping->last_login_at?->toISOString(),
                'linked' => filled($mapping->tuya_uid),
                'uid_login' => $login,
            ],
        ]);
    }

    public function updateTuyaUser(Request $request)
    {
        $data = $request->validate([
            'tuya_uid' => ['required', 'string', 'max:191'],
            'region' => ['nullable', 'string', 'max:64'],
            'raw_metadata' => ['nullable', 'array'],
        ]);

        $mapping = SmartHomeTuyaUser::updateOrCreate(
            ['user_id' => $this->requestedOwnerId($request)],
            [
                ...$data,
                'last_login_at' => now(),
            ]
        );

        return response()->json([
            'status' => 'success',
            'tuya_user' => [
                'user_id' => (int) $mapping->user_id,
                'tuya_uid' => $mapping->tuya_uid,
                'region' => $mapping->region,
                'last_login_at' => $mapping->last_login_at?->toISOString(),
                'linked' => filled($mapping->tuya_uid),
            ],
        ]);
    }

    private function tuyaUidLoginPayload(int $userId): array
    {
        if (config('platform.mode') === 'platform') {
            return \App\Services\Platform\SmartHomeWorkspace::login($userId);
        }
        $uid = 'doctorbike_user_'.$userId;
        $secret = config('app.key') ?: config('services.tuya.access_secret') ?: 'doctor-bike';

        return [
            'country_code' => config('services.tuya.country_code', '970'),
            'uid' => $uid,
            'password' => hash_hmac('sha256', $uid, $secret),
        ];
    }

    private function homeQuery(Request $request, int $id): Builder
    {
        return SmartHome::query()
            ->where('user_id', $this->requestedOwnerId($request))
            ->whereKey($id)
            ->withCount(['rooms', 'devices'])
            ->withCount(['devices as online_devices_count' => fn (Builder $query) => $query->where('online', true)]);
    }

    private function readableHomeQuery(Request $request, int $id): Builder
    {
        $query = SmartHome::query()
            ->where('user_id', $this->requestedOwnerId($request))
            ->whereKey($id);
        if ($request->user()?->type === 'employee') {
            $this->applyEmployeeHomeScope($query, $request->user()?->employee?->id, 'can_view');
        }

        return $query
            ->withCount(['rooms', 'devices'])
            ->withCount(['devices as online_devices_count' => fn (Builder $query) => $query->where('online', true)]);
    }

    private function requestedOwnerId(Request $request): int
    {
        if ($request->user()?->type === 'admin' && $request->filled('user_id')) {
            return (int) $request->input('user_id');
        }

        if ($request->user()?->type === 'employee') {
            return (int) ($this->employeeOwnerId((int) $request->user()?->employee?->id) ?: $request->user()->id);
        }

        return (int) $request->user()->id;
    }

    private function readableHome(Request $request, int $id): SmartHome
    {
        $query = SmartHome::query()
            ->where('user_id', $this->requestedOwnerId($request))
            ->whereKey($id);
        if ($request->user()?->type === 'employee') {
            $this->applyEmployeeHomeScope($query, $request->user()?->employee?->id, 'can_view');
        }

        return $query->firstOrFail();
    }

    private function ownedHome(Request $request, int $id): SmartHome
    {
        return SmartHome::query()
            ->where('user_id', $this->requestedOwnerId($request))
            ->whereKey($id)
            ->firstOrFail();
    }

    private function ownedRoom(Request $request, int $id): SmartRoom
    {
        return SmartRoom::query()
            ->whereKey($id)
            ->whereHas('home', fn (Builder $query) => $query->where('user_id', $this->requestedOwnerId($request)))
            ->firstOrFail();
    }

    private function readableRoom(Request $request, int $id): SmartRoom
    {
        $query = SmartRoom::query()
            ->whereKey($id)
            ->whereHas('home', fn (Builder $query) => $query->where('user_id', $this->requestedOwnerId($request)));
        if ($request->user()?->type === 'employee') {
            $this->applyEmployeeRoomScope($query, $request->user()?->employee?->id, 'can_view');
        }

        return $query->firstOrFail();
    }

    private function ownedDevice(Request $request, int $id): SmartDevice
    {
        return SmartDevice::query()
            ->whereKey($id)
            ->where(fn (Builder $query) => $query
                ->where('user_id', $this->requestedOwnerId($request))
                ->orWhereHas('home', fn (Builder $query) => $query->where('user_id', $this->requestedOwnerId($request))))
            ->firstOrFail();
    }

    private function readableDevice(Request $request, int $id): SmartDevice
    {
        $query = SmartDevice::query()
            ->whereKey($id)
            ->where(fn (Builder $query) => $query
                ->where('user_id', $this->requestedOwnerId($request))
                ->orWhereHas('home', fn (Builder $query) => $query->where('user_id', $this->requestedOwnerId($request))));
        $this->applyEmployeeDeviceScope($query, $request, 'view');

        return $query->firstOrFail();
    }

    private function accessibleDevice(Request $request, int $id, string $ability): SmartDevice
    {
        if ($request->user()?->type === 'admin') {
            return $this->ownedDevice($request, $id);
        }

        $column = $ability === 'schedule' ? 'can_schedule' : ($ability === 'control' ? 'can_control' : 'can_view');

        $query = SmartDevice::query()
            ->whereKey($id)
            ->where(function (Builder $query) use ($request, $column) {
                $employeeId = $request->user()?->employee?->id;
                $query->whereHas('employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                    ->orWhereHas('room.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                    ->orWhereHas('home.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true));
            });

        return $query->firstOrFail();
    }

    private function applyEmployeeDeviceScope(Builder $query, Request $request, string $ability): void
    {
        if ($request->user()?->type === 'admin') {
            return;
        }

        $column = $ability === 'schedule' ? 'can_schedule' : ($ability === 'control' ? 'can_control' : 'can_view');
        $employeeId = $request->user()?->employee?->id;
        $query->where(function (Builder $query) use ($employeeId, $column) {
            $query->whereHas('employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                ->orWhereHas('room.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                ->orWhereHas('home.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true));
        });
    }

    private function loadDeviceAccess(Builder $query, Request $request): void
    {
        if ($request->user()?->type === 'employee') {
            $employeeId = $request->user()?->employee?->id;
            $query->with([
                'employeePermissions' => fn ($query) => $query->where('employee_id', $employeeId),
                'home.employeePermissions' => fn ($query) => $query->where('employee_id', $employeeId),
                'room.employeePermissions' => fn ($query) => $query->where('employee_id', $employeeId),
            ]);
        }
    }

    private function employeeOwnerId(int $employeeId): ?int
    {
        return SmartHomeEmployeePermission::query()->where('employee_id', $employeeId)->where('can_view', true)->join('smart_homes', 'smart_homes.id', '=', 'smart_home_employee_permissions.smart_home_id')->value('smart_homes.user_id')
            ?? SmartRoomEmployeePermission::query()->where('employee_id', $employeeId)->where('can_view', true)->join('smart_rooms', 'smart_rooms.id', '=', 'smart_room_employee_permissions.smart_room_id')->join('smart_homes', 'smart_homes.id', '=', 'smart_rooms.smart_home_id')->value('smart_homes.user_id')
            ?? SmartDevice::query()->whereHas('employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where('can_view', true))->value('user_id');
    }

    private function applyEmployeeHomeScope(Builder $query, ?int $employeeId, string $column): void
    {
        $query->where(function (Builder $query) use ($employeeId, $column) {
            $query->whereHas('employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                ->orWhereHas('rooms.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                ->orWhereHas('devices.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true));
        });
    }

    private function applyEmployeeRoomScope(Builder $query, ?int $employeeId, string $column): void
    {
        $query->where(function (Builder $query) use ($employeeId, $column) {
            $query->whereHas('employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                ->orWhereHas('home.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true))
                ->orWhereHas('devices.employeePermissions', fn (Builder $query) => $query->where('employee_id', $employeeId)->where($column, true));
        });
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($request->user()?->type === 'admin', 403, 'إدارة صلاحيات الأجهزة متاحة للمدير فقط');
    }

    private function smartHomeEmployeesQuery(): Builder
    {
        return EmployeeDetail::query()
            ->where('is_suspended', false)
            ->whereHas('permissions.permission', fn (Builder $query) => $query->where('name_en', 'Smart Home'));
    }

    private function validatePermissionAssignments(Request $request, string $key, string $idKey = 'employee_id'): array
    {
        return $request->validate([
            $key => ['present', 'array'],
            "$key.*.$idKey" => ['required', 'integer', 'distinct'],
            "$key.*.can_view" => ['required', 'boolean'],
            "$key.*.can_control" => ['required', 'boolean'],
            "$key.*.can_schedule" => ['required', 'boolean'],
        ]);
    }

    private function normalizedAssignment(array $assignment): array
    {
        abort_unless((bool) $assignment['can_view'], 422, 'المشاهدة مطلوبة عند منح التحكم أو الجدولة');

        return [
            ...$assignment,
            'can_view' => true,
            'can_control' => (bool) $assignment['can_control'],
            'can_schedule' => (bool) $assignment['can_schedule'],
        ];
    }

    private function employeePermissionPayload(EmployeeDetail $employee, ?SmartDeviceEmployeePermission $permission): array
    {
        return [
            'employee_id' => (int) $employee->id,
            'name' => $employee->user?->name,
            'phone' => $employee->user?->phone,
            'can_view' => (bool) ($permission?->can_view ?? false),
            'can_control' => (bool) ($permission?->can_control ?? false),
            'can_schedule' => (bool) ($permission?->can_schedule ?? false),
        ];
    }

    private function scopePermissionPayload(int $id, string $name, string $type, ?string $subtitle, mixed $permission, ?int $homeId = null): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'type' => $type,
            'subtitle' => $subtitle,
            'smart_home_id' => $homeId,
            'can_view' => (bool) ($permission?->can_view ?? false),
            'can_control' => (bool) ($permission?->can_control ?? false),
            'can_schedule' => (bool) ($permission?->can_schedule ?? false),
        ];
    }

    private function validRoomId(Request $request, mixed $roomId, ?int $homeId): ?int
    {
        if ($roomId === null || $roomId === '') {
            return null;
        }

        abort_if($homeId === null, 422, 'لا يمكن اختيار غرفة بدون مكان');
        $room = $this->ownedRoom($request, (int) $roomId);
        abort_unless((int) $room->smart_home_id === $homeId, 422, 'الغرفة لا تتبع هذا المنزل');

        return (int) $room->id;
    }

    private function validateDevicePayload(Request $request, bool $requireHome): array
    {
        return $request->validate([
            'smart_home_id' => [$requireHome ? 'required' : 'sometimes', 'integer'],
            'smart_room_id' => ['nullable', 'integer'],
            'tuya_device_id' => ['required', 'string', 'max:191'],
            'tuya_product_id' => ['nullable', 'string', 'max:191'],
            'tuya_uuid' => ['nullable', 'string', 'max:191'],
            'name' => ['required', 'string', 'max:191'],
            'category' => ['nullable', 'string', 'max:80'],
            'product_name' => ['nullable', 'string', 'max:191'],
            'icon' => ['nullable', 'string'],
            'protocol' => ['nullable', 'string', 'max:64'],
            'online' => ['sometimes', 'boolean'],
            'model' => ['nullable', 'string', 'max:191'],
            'manufacturer' => ['nullable', 'string', 'max:191'],
            'raw_metadata' => ['nullable', 'array'],
            'last_status' => ['nullable', 'array'],
            'paired_at' => ['nullable', 'date'],
            'last_seen_at' => ['nullable', 'date'],
        ]);
    }

    private function validateSchedulePayload(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'command_code' => ['required_without:commands', 'string', 'max:120'],
            'command_value' => ['required_without:commands', 'array'],
            'command_value.value' => ['required_without:commands'],
            'commands' => ['required_without:command_code', 'array', 'min:1', 'max:32'],
            'commands.*.command_code' => ['required', 'string', 'max:120'],
            'commands.*.command_value' => ['required', 'array'],
            'commands.*.command_value.value' => ['present'],
            'scheduled_at' => ['required', 'date'],
            'repeat_type' => ['required', Rule::in(['once', 'daily', 'weekly'])],
            'repeat_days' => ['nullable', 'array'],
            'repeat_days.*' => ['string', Rule::in(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])],
            'recurrence_config' => ['nullable', 'array'],
            'enabled' => ['required', 'boolean'],
        ]);

        if ($data['repeat_type'] === 'weekly' && empty($data['repeat_days'])) {
            abort(422, 'اختر يومًا واحدًا على الأقل للتكرار الأسبوعي');
        }

        $data['repeat_days'] = array_values(array_unique($data['repeat_days'] ?? []));
        $commands = collect($data['commands'] ?? [[
            'command_code' => $data['command_code'],
            'command_value' => $data['command_value'],
        ]])
            ->keyBy(fn (array $command) => trim((string) $command['command_code']))
            ->map(fn (array $command, string $code) => [
                'command_code' => $code,
                'command_value' => $command['command_value'],
            ])
            ->values()
            ->all();

        $data['commands'] = $commands;
        $data['command_code'] = $commands[0]['command_code'];
        $data['command_value'] = $commands[0]['command_value'];
        $data['recurrence_config'] = $data['recurrence_config'] ?? [];

        return $data;
    }

    private function devicePayload(array $data, int $homeId, ?int $roomId, int $userId): array
    {
        return [
            'smart_home_id' => $homeId,
            'user_id' => $userId,
            'smart_room_id' => $roomId,
            'tuya_device_id' => $data['tuya_device_id'],
            'tuya_product_id' => $data['tuya_product_id'] ?? null,
            'tuya_uuid' => $data['tuya_uuid'] ?? null,
            'name' => $data['name'],
            'category' => $data['category'] ?? null,
            'product_name' => $data['product_name'] ?? null,
            'icon' => $data['icon'] ?? null,
            'protocol' => $data['protocol'] ?? null,
            'online' => (bool) ($data['online'] ?? false),
            'model' => $data['model'] ?? null,
            'manufacturer' => $data['manufacturer'] ?? null,
            'raw_metadata' => $data['raw_metadata'] ?? null,
            'last_status' => $data['last_status'] ?? null,
            'paired_at' => $data['paired_at'] ?? null,
            'last_seen_at' => $data['last_seen_at'] ?? null,
        ];
    }

    private function syncDeviceFunctions(SmartDevice $device): void
    {
        $metadata = $device->raw_metadata ?? [];
        if (! is_array($metadata) || $metadata === []) {
            return;
        }

        $functions = $device->relationLoaded('functions')
            ? $device->functions
            : $device->functions()->get();
        $functionsByCode = $functions->keyBy('code');

        foreach ($this->primaryFunctionDefinitions($metadata) as $definition) {
            $function = $functionsByCode->get($definition['code']) ?? new SmartDeviceFunction([
                'smart_device_id' => $device->id,
                'code' => $definition['code'],
            ]);

            $function->fill([
                'dp_id' => $definition['dp_id'],
                'function_type' => $definition['function_type'],
                'sort_order' => $function->exists ? $function->sort_order : $definition['sort_order'],
                'is_visible' => $function->exists ? $function->is_visible : true,
            ]);
            if (! $function->exists || $function->isDirty()) {
                $function->save();
            }

            if (! $functionsByCode->has($definition['code'])) {
                $functions->push($function);
                $functionsByCode->put($definition['code'], $function);
            }
        }

        $device->setRelation('functions', $functions->sortBy([
            ['sort_order', 'asc'],
            ['id', 'asc'],
        ])->values());
    }

    private function primaryFunctionDefinitions(array $metadata): array
    {
        $definitions = [];
        foreach ($this->schemaEntries($metadata) as $key => $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $dpId = trim((string) ($raw['id'] ?? $key));
            $code = trim((string) ($raw['code'] ?? ''));
            $mode = strtolower((string) ($raw['mode'] ?? ''));
            $values = $this->decodeTuyaProperty($raw['property'] ?? null);
            $type = strtolower((string) ($values['type'] ?? $raw['type'] ?? ''));

            if ($dpId === '' || $code === '' || ! str_contains($mode, 'w')) {
                continue;
            }
            if ($type !== 'bool' || ! $this->isPrimarySwitchCode($code)) {
                continue;
            }

            $definitions[] = [
                'dp_id' => $dpId,
                'code' => $code,
                'function_type' => 'switch',
                'sort_order' => (int) ($raw['id'] ?? $dpId),
            ];
        }

        usort($definitions, fn (array $a, array $b) => $a['sort_order'] <=> $b['sort_order']);

        return $definitions;
    }

    private function schemaEntries(array $metadata): array
    {
        $schemaMap = $metadata['schema_map'] ?? null;
        if (is_array($schemaMap) && $schemaMap !== []) {
            return $schemaMap;
        }

        $schema = $metadata['schema'] ?? null;
        if (is_string($schema)) {
            $decoded = json_decode($schema, true);
            $schema = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($schema)) {
            return [];
        }

        if (array_is_list($schema)) {
            return collect($schema)
                ->filter(fn ($raw) => is_array($raw) && isset($raw['id']))
                ->mapWithKeys(fn (array $raw) => [(string) $raw['id'] => $raw])
                ->all();
        }

        return $schema;
    }

    private function decodeTuyaProperty(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function isPrimarySwitchCode(string $code): bool
    {
        $clean = strtolower($code);
        if (in_array($clean, ['switch_backlight', 'switch_inching'], true)) {
            return false;
        }

        return $clean === 'switch'
            || $clean === 'switch_led'
            || preg_match('/^switch_\d+$/', $clean) === 1;
    }
}
