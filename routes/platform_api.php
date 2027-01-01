<?php

use App\Http\Controllers\Platform\AccountRecoveryController;
use App\Http\Controllers\Platform\AppUpdateController;

use App\Http\Controllers\Platform\CustomerCatalogController;
use App\Http\Controllers\Platform\CustomerCollectionsController;
use App\Http\Controllers\Platform\CustomerImagesController;
use App\Http\Controllers\Platform\CustomerOrdersController;
use App\Http\Controllers\Platform\CustomerProfileController;
use App\Http\Controllers\Platform\CustomerPushController;
use App\Http\Controllers\Platform\CustomerRealtimeController;
use App\Http\Controllers\Platform\CustomerRecoveryController;
use App\Http\Controllers\Platform\CustomerSessionController;
use App\Http\Controllers\Platform\CustomerSupportController;
use App\Http\Controllers\Platform\CustomerToolsController;
use App\Http\Controllers\Platform\OrganizationStoresController;
use App\Http\Controllers\Platform\OrganizationRegistrationController;
use App\Http\Controllers\Platform\PlatformIdentityController as Identity;
use App\Http\Controllers\Platform\ProductReviewsController;
use App\Http\Controllers\Platform\PublicStoreController;
use App\Http\Controllers\Platform\StoreAppRequestController;
use App\Http\Controllers\Platform\StoreBrandingController;
use App\Http\Controllers\Platform\StorefrontEngagementController;
use App\Http\Controllers\Platform\StoreStartupController;
use Illuminate\Support\Facades\Route;

Route::match(['post', 'delete'], 'customer/stores/{slug}/devices', [CustomerPushController::class, 'handle'])
    ->where('slug', '[a-z0-9][a-z0-9-]{0,79}');

Route::match(['get', 'post'], 'public/stores/{slug}/engagement', StorefrontEngagementController::class)->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::match(['get', 'post'], 'customer/stores/{slug}/engagement', StorefrontEngagementController::class)->where('slug', '[a-z0-9][a-z0-9-]{0,79}');

Route::get('public/stores/{slug}/startup', StoreStartupController::class)->where('slug', '[a-z0-9][a-z0-9-]{0,79}');

Route::get('public/app-update', [AppUpdateController::class, 'check']);
Route::post('app-version', [AppUpdateController::class, 'seen']);

Route::post('auth/login', [Identity::class, 'login']);
Route::post('auth/recovery/request', [AccountRecoveryController::class, 'request']);
Route::post('auth/recovery/reset', [AccountRecoveryController::class, 'reset']);
Route::post('auth/organization-registration/start', [OrganizationRegistrationController::class, 'start']);
Route::post('auth/organization-registration/verify', [OrganizationRegistrationController::class, 'verify']);
Route::post('auth/organization-registration/resend', [OrganizationRegistrationController::class, 'resend']);
Route::post('auth/logout', [Identity::class, 'logout']);
Route::post('auth/logout-all', [Identity::class, 'logoutAll']);
Route::get('me', [Identity::class, 'me']);
Route::match(['get', 'patch'], 'me/profile', [Identity::class, 'selfProfile']);
Route::get('stores', [Identity::class, 'stores']);
Route::get('organizations/{organization}/stores', [OrganizationStoresController::class, 'index'])->whereUuid('organization');
Route::patch('organizations/{organization}/profile', [OrganizationStoresController::class, 'updateOrganization'])->whereUuid('organization');
Route::post('organizations/{organization}/stores', [OrganizationStoresController::class, 'store'])->whereUuid('organization');
Route::patch('organizations/{organization}/stores/{store}', [OrganizationStoresController::class, 'update'])->whereUuid(['organization', 'store']);
Route::post('organizations/{organization}/stores/{store}/retry', [OrganizationStoresController::class, 'retry'])->whereUuid(['organization', 'store']);
Route::post('customer/stores/{slug}/recovery/{action}', [CustomerRecoveryController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'action' => 'request|verify|reset']);
Route::get('customer/stores/{slug}/profile', [CustomerProfileController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/profile/avatar', [CustomerImagesController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/support/images', [CustomerImagesController::class, 'start'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/support/{conversation}/images', [CustomerImagesController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'conversation' => '[1-9][0-9]{0,18}']);
Route::get('customer/stores/{slug}/images/{image}', [CustomerImagesController::class, 'show'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'image' => '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}']);
Route::put('customer/stores/{slug}/profile', [CustomerProfileController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/addresses', [CustomerProfileController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::put('customer/stores/{slug}/addresses/{address}', [CustomerProfileController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'address' => '[1-9][0-9]{0,18}']);
Route::delete('customer/stores/{slug}/addresses/{address}', [CustomerProfileController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'address' => '[1-9][0-9]{0,18}']);
Route::put('customer/stores/{slug}/addresses/{address}/{action}', [CustomerProfileController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'address' => '[1-9][0-9]{0,18}', 'action' => 'default']);
Route::get('customer/stores/{slug}/support', [CustomerSupportController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/support/{conversation}', [CustomerSupportController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'conversation' => '[1-9][0-9]{0,18}']);
Route::post('customer/stores/{slug}/support', [CustomerSupportController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/support/{conversation}/{action}', [CustomerSupportController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'conversation' => '[1-9][0-9]{0,18}', 'action' => 'messages|read|typing|presence']);
Route::get('customer/stores/{slug}/orders', [CustomerOrdersController::class, 'index'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/orders/{order}', [CustomerOrdersController::class, 'show'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'order' => '[1-9][0-9]{0,18}']);
Route::post('customer/stores/{slug}/orders/{order}/cancel', [CustomerOrdersController::class, 'cancel'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'order' => '[1-9][0-9]{0,18}']);
Route::get('customer/stores/{slug}/checkout/options', [CustomerOrdersController::class, 'options'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/checkout/cities/{city}/villages', [CustomerOrdersController::class, 'villages'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'city' => '[1-9][0-9]{0,15}']);
Route::post('customer/stores/{slug}/checkout/quote', [CustomerOrdersController::class, 'quote'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/checkout/confirm', [CustomerOrdersController::class, 'confirm'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/{resource}', [CustomerCollectionsController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'resource' => 'collections']);
Route::put('customer/stores/{slug}/{resource}', [CustomerCollectionsController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'resource' => 'cart|favorites']);
Route::delete('customer/stores/{slug}/{resource}', [CustomerCollectionsController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'resource' => 'cart']);
Route::post('customer/stores/{slug}/{resource}', [CustomerCollectionsController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'resource' => 'cart/merge']);
Route::get('customer/stores/{slug}/categories', [CustomerCatalogController::class, 'categoriesRead'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/information', [CustomerCatalogController::class, 'informationRead'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/catalog', [CustomerCatalogController::class, 'catalogRead'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/home', [CustomerCatalogController::class, 'homeRead'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/products/{resource}', [CustomerCatalogController::class, 'productRead'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'resource' => '[1-9][0-9]{0,15}(?:/related)?']);
Route::post('customer/stores/{slug}/{action}', [CustomerSessionController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'action' => 'login|register|logout']);
Route::get('customer/stores/{slug}/{action}', [CustomerSessionController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'action' => 'me']);
Route::get('public/stores/{slug}/bootstrap', [PublicStoreController::class, 'bootstrap'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('public/stores/{slug}/home', [PublicStoreController::class, 'home'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('public/stores/{slug}/catalog', [PublicStoreController::class, 'publicCatalog'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('public/stores/{slug}/categories', [PublicStoreController::class, 'categories'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('public/stores/{slug}/products/{listing}', [PublicStoreController::class, 'product'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'listing' => '[1-9][0-9]{0,15}']);
Route::get('public/stores/{slug}/catalog-products/{listing}', [PublicStoreController::class, 'catalogProduct'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'listing' => '[1-9][0-9]{0,15}']);
Route::get('public/stores/{slug}/products/{listing}/related', [PublicStoreController::class, 'related'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'listing' => '[1-9][0-9]{0,15}']);
Route::get('public/stores/{slug}/legacy-products/{product}', [PublicStoreController::class, 'legacyProduct'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'product' => '[1-9][0-9]{0,15}']);
Route::get('public/stores/{slug}/media/{path}', [PublicStoreController::class, 'media'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'path' => '[a-zA-Z0-9._/-]+']);
Route::get('stores/{store}/app-request', [StoreAppRequestController::class, 'show'])->whereUuid('store');
Route::put('stores/{store}/app-request', [StoreAppRequestController::class, 'save'])->whereUuid('store');
Route::get('public/stores/{slug}/branding', [StoreBrandingController::class, 'publicShow'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('stores/{store}/branding', [StoreBrandingController::class, 'show'])->whereUuid('store');
Route::patch('stores/{store}/branding', [StoreBrandingController::class, 'update'])->whereUuid('store');
Route::post('stores/{store}/switch', [Identity::class, 'switchStore'])->whereUuid('store');
Route::post('stores/{store}/renew', [Identity::class, 'renewStore'])->whereUuid('store');
Route::get('stores/{store}/bootstrap', [Identity::class, 'bootstrap'])->whereUuid('store');
Route::get('stores/{store}/memberships', [Identity::class, 'members'])->whereUuid('store');
Route::patch('stores/{store}/memberships/{member}', [Identity::class, 'updateMember'])->whereUuid(['store', 'member']);
Route::patch('stores/{store}/memberships/{member}/profile', [Identity::class, 'updateManagerProfile'])->whereUuid(['store', 'member']);
Route::post('stores/{store}/invitations', [Identity::class, 'invite'])->whereUuid('store');
Route::get('stores/{store}/invitations', [Identity::class, 'invitations'])->whereUuid('store');
Route::delete('stores/{store}/invitations/{invitation}', [Identity::class, 'revokeInvitation'])->whereUuid(['store', 'invitation']);
Route::post('invitations/{invitation}/accept', [Identity::class, 'accept'])->whereUuid('invitation');
Route::post('invitations/{invitation}/check', [Identity::class, 'checkInvitation'])->whereUuid('invitation');
Route::post('support-access', [Identity::class, 'support']);
Route::patch('support-access/{support}', [Identity::class, 'elevateSupport'])->whereUuid('support');
Route::delete('support-access/{support}', [Identity::class, 'endSupport'])->whereUuid('support');

Route::get('public/stores/{slug}/products/{listing}/reviews', [ProductReviewsController::class, 'published'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'listing' => '[1-9][0-9]{0,15}']);
Route::match(['get', 'post'], 'customer/stores/{slug}/products/{listing}/reviews', [ProductReviewsController::class, 'customer'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'listing' => '[1-9][0-9]{0,15}']);
Route::put('customer/stores/{slug}/products/{listing}/reviews/{review}', [ProductReviewsController::class, 'customer'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'listing' => '[1-9][0-9]{0,15}', 'review' => '[1-9][0-9]{0,15}']);

Route::get('public/stores/{slug}/information', [PublicStoreController::class, 'information'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::get('customer/stores/{slug}/notifications', [CustomerToolsController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/notifications/{notification}/read', [CustomerToolsController::class, 'handle'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'notification' => '[1-9][0-9]{0,15}']);
Route::post('customer/stores/{slug}/account/deactivate', [CustomerToolsController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::put('customer/stores/{slug}/account/password', [CustomerToolsController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');

Route::get('customer/stores/{slug}/realtime', [CustomerRealtimeController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');
Route::post('customer/stores/{slug}/realtime/auth', [CustomerRealtimeController::class, 'handle'])->where('slug', '[a-z0-9][a-z0-9-]{0,79}');

Route::post('customer/stores/{slug}/support/{conversation}/messages/{message}/reaction', [CustomerSupportController::class, 'reaction'])->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'conversation' => '[1-9][0-9]{0,18}', 'message' => '[1-9][0-9]{0,18}']);

Route::match(['GET','POST'],'fingerprint/{store}/iclock/{action}', [\App\Http\Controllers\Platform\FingerprintIngressController::class,'handle'])->whereUuid('store')->where('action','cdata|getrequest|devicecmd');
