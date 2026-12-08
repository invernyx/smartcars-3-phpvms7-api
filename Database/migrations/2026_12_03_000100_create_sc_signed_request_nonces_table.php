<?php

use App\Contracts\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateScSignedRequestNoncesTable extends Migration
{
    public function up()
    {
        Schema::create('sc_signed_request_nonces', function (Blueprint $table) {
            $table->char('nonce', 32)->primary();
            // Unix seconds, so no time zone applies.
            $table->unsignedBigInteger('keep_until')->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('sc_signed_request_nonces');
    }
}
