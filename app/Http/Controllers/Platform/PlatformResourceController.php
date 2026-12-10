<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Platform\Organization;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformModel;
use App\Models\Platform\Store;
use App\Services\Platform\PlatformResources;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class PlatformResourceController extends Controller
{
    public function __construct(private readonly PlatformResources $resources) {}

    public function index(Request $request, string $resource)
    {
        [$class, $title] = $this->resources->definition($resource);
        $this->authorizePlatformResource('viewAny', $class);
        $search = (string) ($request->validate(['q' => ['nullable', 'string', 'max:200']])['q'] ?? '');
        $query = $class::query();
        if ($resource === 'stores') {
            $query->with('organization');
        } elseif ($resource === 'subscriptions') {
            $query->with(['store', 'plan']);
        }
        if ($search !== '') {
            $resource === 'subscriptions'
                ? $query->whereHas('store', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
                : $query->where('name', 'like', '%'.$search.'%');
        }

        return view('platform.index', compact('resource', 'title', 'search') + ['records' => $query->latest()->paginate(20)->withQueryString()]);
    }

    public function create(string $resource)
    {
        [$class] = $this->resources->definition($resource);
        $this->authorizePlatformResource('create', $class);

        return $this->form($resource, null);
    }

    public function edit(string $resource, string $record)
    {
        $model = $this->find($resource, $record);
        $this->authorizePlatformResource('update', $model);

        return $this->form($resource, $model);
    }

    public function store(Request $request, string $resource)
    {
        [$class] = $this->resources->definition($resource);
        $this->authorizePlatformResource('create', $class);
        $this->resources->save($resource, $this->resources->validated($request, $resource, null), null);

        return redirect()->route('platform.resources.index', $resource)->with('status', 'تمت الإضافة بنجاح.');
    }

    public function update(Request $request, string $resource, string $record)
    {
        $model = $this->find($resource, $record);
        $this->authorizePlatformResource('update', $model);
        $this->resources->save($resource, $this->resources->validated($request, $resource, $model), $model);

        return redirect()->route('platform.resources.index', $resource)->with('status', 'تم حفظ التعديلات.');
    }

    public function destroy(string $resource, string $record)
    {
        $model = $this->find($resource, $record);
        $this->authorizePlatformResource('delete', $model);
        $this->resources->delete($resource, $model);

        return redirect()->route('platform.resources.index', $resource)->with('status', 'تم الحذف وسُجلت العملية.');
    }

    private function find(string $resource, string $id): PlatformModel
    {
        [$class] = $this->resources->definition($resource);

        return $class::query()->findOrFail($id);
    }

    private function form(string $resource, ?PlatformModel $record)
    {
        [, $title, $singular] = $this->resources->definition($resource);
        $options = match ($resource) {
            'organizations' => ['plans' => Plan::query()->orderBy('name')->get()],
            'stores' => ['organizations' => Organization::query()->orderBy('name')->get()],
            'subscriptions' => ['stores' => Store::query()->when($record, fn ($query) => $query->whereKey($record->store_id))->orderBy('name')->get(), 'plans' => Plan::query()->orderBy('name')->get()],
            default => [],
        };

        return view('platform.form', compact('resource', 'record', 'title', 'singular') + $options);
    }

    private function authorizePlatformResource(string $ability, string|PlatformModel $subject): void
    {
        Gate::forUser(Auth::guard('platform')->user())->authorize($ability, $subject);
    }
}
