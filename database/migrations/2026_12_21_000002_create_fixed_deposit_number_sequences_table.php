<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('fixed_deposit_number_sequences', function (Blueprint $table) {
            $table->string('period', 6)->primary();
            $table->unsignedInteger('last_sequence');
        });
    }

    public function down()
    {
        Schema::dropIfExists('fixed_deposit_number_sequences');
    }
};
