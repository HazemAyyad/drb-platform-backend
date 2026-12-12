<?php

use App\Http\Controllers\Platform\AppUpdateController;
use App\Http\Controllers\Platform\PlatformAdminController;
use App\Http\Controllers\Platform\PlatformAuthController;
use App\Http\Controllers\Platform\PlatformResourceController;
use App\Http\Controllers\Platform\StoreAppRequestController;
use App\Http\Middleware\RequirePlatformAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/login', [PlatformAuthController::class, 'show'])->name('login');
Route::post('/login', [PlatformAuthController::class, 'login'])->name('login.submit');
Route::view('/store-app-request', 'platform.store-app-owner')->name('store-app-owner');
Route::view('/store-invitation', 'platform.store-invitation')->name('store-invitation');
Route::middleware(RequirePlatformAdmin::class)->group(function (): void {
    Route::get('/app-updates', [AppUpdateController::class, 'index'])->name('app-updates');
    Route::get('/app-versions', [AppUpdateController::class, 'report'])->name('app-versions');
    Route::post('/app-updates/{platform}', [AppUpdateController::class, 'save'])->whereIn('platform', ['android', 'ios', 'windows'])->name('app-updates.save');
    Route::get('/store-apps', [StoreAppRequestController::class, 'index'])->name('store-apps');
    Route::get('/store-apps/{id}', [StoreAppRequestController::class, 'edit'])->whereUuid('id')->name('store-apps.edit');
    Route::post('/store-apps/{id}', [StoreAppRequestController::class, 'review'])->whereUuid('id')->name('store-apps.review');
    Route::redirect('/', '/platform/dashboard');
    Route::get('/dashboard', [PlatformAdminController::class, 'dashboard'])->name('dashboard');
    Route::get('/audit-logs', [PlatformAdminController::class, 'audit'])->name('audit');
    Route::post('/logout', [PlatformAuthController::class, 'logout'])->name('logout');
    $where = ['resource' => 'organizations|stores|plans|subscriptions', 'record' => '[a-fA-F0-9-]{36}'];
    Route::get('/{resource}', [PlatformResourceController::class, 'index'])->where($where)->name('resources.index');
    Route::get('/{resource}/create', [PlatformResourceController::class, 'create'])->where($where)->name('resources.create');
    Route::post('/{resource}', [PlatformResourceController::class, 'store'])->where($where)->name('resources.store');
    Route::get('/{resource}/{record}/edit', [PlatformResourceController::class, 'edit'])->where($where)->name('resources.edit');
    Route::put('/{resource}/{record}', [PlatformResourceController::class, 'update'])->where($where)->name('resources.update');
    Route::delete('/{resource}/{record}', [PlatformResourceController::class, 'destroy'])->where($where)->name('resources.destroy');
});
