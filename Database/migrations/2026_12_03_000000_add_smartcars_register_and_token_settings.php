<?php

use App\Contracts\Migration;
use App\Models\Setting;
use App\Services\Installer\SeederService;
use Illuminate\Support\Facades\DB;

/**
 * Class AddSmartcarsRegisterAndTokenSettings
 */
class AddSmartcarsRegisterAndTokenSettings extends Migration
{
    private const GROUP = 'smartcars';

    private const SETTINGS = [
        'smartcars.register' => [
            'name'        => 'smartCARS registration',
            'value'       => 'false',
            'type'        => 'boolean',
            'description' => "Let pilots signed in to smartCARS join this VA with their smartCARS email and name, as on the registration page. Needs smartCARS tokens on, phpVMS's own registration open (Disable registrations and Invite Only Registrations off) and a site cache that keeps its values between requests (not the array or null store).",
        ],
        'smartcars.tokens' => [
            'name'        => 'smartCARS tokens',
            'value'       => 'true',
            'type'        => 'boolean',
            'description' => "Let smartCARS keep a revocable token per device instead of the pilot's API key. Switching it off signs every such device out.",
        ],
        'smartcars.register_airline' => [
            'name'        => 'smartCARS registration airline',
            'value'       => '',
            'type'        => 'text',
            'description' => "Airline ICAO for pilots who join from smartCARS. Empty: the VA's only active airline.",
        ],
        'smartcars.register_home_airport' => [
            'name'        => 'smartCARS registration home airport',
            'value'       => '',
            'type'        => 'text',
            'description' => "Home airport ICAO for pilots who join from smartCARS. Empty: the VA's only hub.",
        ],
        'smartcars.script_url' => [
            'name'        => 'smartCARS script URL',
            'value'       => '',
            'type'        => 'text',
            'description' => 'The smartCARS script URL of this site, when it is not APP_URL followed by /api/smartcars/.',
        ],
    ];

    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        $seeder = app(SeederService::class);
        foreach (self::SETTINGS as $key => $attrs) {
            $seeder->addSetting($key, array_merge($attrs, ['group' => self::GROUP]));
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        DB::table('settings')
            ->whereIn('id', array_map(fn ($key) => Setting::formatKey($key), array_keys(self::SETTINGS)))
            ->delete();
    }
}
