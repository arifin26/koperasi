<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('fixed_deposits', function (Blueprint $table) {
            $table->boolean('auto_renew')->default(false);
        });
    }

    public function down()
    {
        Schema::table('fixed_deposits', function (Blueprint $table) {
            $table->dropColumn('auto_renew');
        });
    }
};
