<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void { Schema::table('online_store_settings',function(Blueprint $table){$table->json('public_information')->nullable();}); }
    public function down():void { Schema::table('online_store_settings',function(Blueprint $table){$table->dropColumn('public_information');}); }
};
