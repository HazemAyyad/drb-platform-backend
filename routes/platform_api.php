<?php

use App\Http\Controllers\Platform\CustomerSessionController;
use App\Http\Controllers\Platform\PlatformIdentityController as Identity;
use App\Http\Controllers\Platform\PublicStoreController;
use App\Http\Controllers\Platform\StoreAppRequestController;
use App\Http\Controllers\Platform\StoreBrandingController;
use Illuminate\Support\Facades\Route;

Route::post('auth/login', [Identity::class, 'login']);
Route::post('auth/logout', [Identity::class, 'logout']);
Route::post('auth/logout-all', [Identity::class, 'logoutAll']);
Route::get('me', [Identity::class, 'me']);
Route::get('stores', [Identity::class, 'stores']);
Route::post('customer/stores/{slug}/{action}', [CustomerSessionController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'action' => 'login|register|logout']);
Route::get('customer/stores/{slug}/{action}', [CustomerSessionController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'action' => 'me']);
Route::get('public/stores/{slug}/bootstrap', [PublicStoreController::class, 'bootstrap'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('public/stores/{slug}/catalog', [PublicStoreController::class, 'publicCatalog'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('public/stores/{slug}/categories', [PublicStoreController::class, 'categories'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('public/stores/{slug}/media/{path}', [PublicStoreController::class, 'media'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'path' => '[a-zA-Z0-9._/-]+']);
Route::get('stores/{store}/app-request', [StoreAppRequestController::class, 'show'])->whereUuid('store');
Route::put('stores/{store}/app-request', [StoreAppRequestController::class, 'save'])->whereUuid('store');
Route::get('public/stores/{slug}/branding', [StoreBrandingController::class, 'publicShow'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('stores/{store}/branding', [StoreBrandingController::class, 'show'])->whereUuid('store');
Route::patch('stores/{store}/branding', [StoreBrandingController::class, 'update'])->whereUuid('store');
Route::post('stores/{store}/switch', [Identity::class, 'switchStore'])->whereUuid('store');
Route::get('stores/{store}/bootstrap', [Identity::class, 'bootstrap'])->whereUuid('store');
Route::get('stores/{store}/memberships', [Identity::class, 'members'])->whereUuid('store');
Route::patch('stores/{store}/memberships/{member}', [Identity::class, 'updateMember'])->whereUuid(['store', 'member']);
Route::post('stores/{store}/invitations', [Identity::class, 'invite'])->whereUuid('store');
Route::get('stores/{store}/invitations', [Identity::class, 'invitations'])->whereUuid('store');
Route::delete('stores/{store}/invitations/{invitation}', [Identity::class, 'revokeInvitation'])->whereUuid(['store', 'invitation']);
Route::post('invitations/{invitation}/accept', [Identity::class, 'accept'])->whereUuid('invitation');
Route::post('support-access', [Identity::class, 'support']);
Route::patch('support-access/{support}', [Identity::class, 'elevateSupport'])->whereUuid('support');
Route::delete('support-access/{support}', [Identity::class, 'endSupport'])->whereUuid('support');
