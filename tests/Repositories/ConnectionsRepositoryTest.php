<?php

namespace MailOptin\Tests\Core\Repositories;

use MailOptin\Core\Repositories\ConnectionsRepository;
use WP_UnitTestCase;

class ConnectionsRepositoryTest extends WP_UnitTestCase
{
    public function test_a_service_that_does_not_answer_is_asked_once_until_the_settings_change()
    {
        if ( ! class_exists('MailOptin\DownConnect\Connect')) {
            eval('namespace MailOptin\DownConnect; class Connect {
                public static $checks = 0, $up = false;
                public static function is_connected() { self::$checks++; return self::$up; }
                public static function features_support() { return ["optin_campaign"]; }
            }');
        }

        add_filter('mailoptin_registered_connections', function ($connections) {
            return $connections + ['DownConnect' => 'Down'];
        });

        for ($i = 0; $i < 3; $i++) $this->assertArrayNotHasKey('DownConnect', ConnectionsRepository::get_connections());

        $this->assertSame(1, \MailOptin\DownConnect\Connect::$checks);

        \MailOptin\DownConnect\Connect::$up = true;
        update_option(MAILOPTIN_CONNECTIONS_DB_OPTION_NAME, ['down_api_key' => 'new']);

        $this->assertArrayHasKey('DownConnect', ConnectionsRepository::get_connections());
        $this->assertSame(2, \MailOptin\DownConnect\Connect::$checks);
    }
}
