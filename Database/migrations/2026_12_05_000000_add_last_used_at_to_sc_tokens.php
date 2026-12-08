<?php

use App\Contracts\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Class AddLastUsedAtToScTokens
 */
class AddLastUsedAtToScTokens extends Migration
{
    private const TABLE = 'sc_tokens';
    private const COLUMN = 'last_used_at';
    private const LINK_COLUMN = 'is_link';

    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            // Unix seconds; empty until the token is first used, created_at standing in till then.
            $table->unsignedInteger(self::COLUMN)->nullable();
            // The token smartCARS itself holds for the pilot, which being unused never ends.
            $table->boolean(self::LINK_COLUMN)->default(false);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn([self::COLUMN, self::LINK_COLUMN]);
        });
    }
}
