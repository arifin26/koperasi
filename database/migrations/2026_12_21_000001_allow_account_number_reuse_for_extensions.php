<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('fixed_deposits', function (Blueprint $table) {
            $table->dropUnique('unique_customer_account_number');
        });
    }

    public function down()
    {
        if (DB::table('fixed_deposits')
            ->select('customer_id', 'account_number')
            ->whereNotNull('account_number')
            ->groupBy('customer_id', 'account_number')
            ->havingRaw('COUNT(*) > 1')
            ->exists()) {
            throw new RuntimeException('Cannot restore unique deposit account numbers while extensions reuse account numbers.');
        }

        Schema::table('fixed_deposits', function (Blueprint $table) {
            $table->unique(['customer_id', 'account_number'], 'unique_customer_account_number');
        });
    }
};
