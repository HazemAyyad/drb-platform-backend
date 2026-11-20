<?php

use App\Http\Controllers\Platform\PlatformIdentityController as Identity;
use Illuminate\Support\Facades\Route;

Route::post('auth/login', [Identity::class, 'login']);
Route::post('auth/logout', [Identity::class, 'logout']);
Route::post('auth/logout-all', [Identity::class, 'logoutAll']);
Route::get('me', [Identity::class, 'me']);
Route::get('stores', [Identity::class, 'stores']);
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
