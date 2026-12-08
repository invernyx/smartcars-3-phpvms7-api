<?php

use App\Contracts\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Class CreateScTokensTable
 */
class CreateScTokensTable extends Migration
{
    private const TABLE = 'sc_tokens';
    private const SHA256_HEX_LENGTH = 64;
    private const DEVICE_ID_MAX_LENGTH = 64;

    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->index();
            $table->char('token_hash', self::SHA256_HEX_LENGTH)->unique();
            $table->char('api_key_hash', self::SHA256_HEX_LENGTH);
            $table->string('device_id', self::DEVICE_ID_MAX_LENGTH)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'device_id']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists(self::TABLE);
    }
}
