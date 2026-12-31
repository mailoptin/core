<?php

namespace MailOptin\Tests\Core\Admin;

use MailOptin\Core\Admin\AdminNotices;
use MailOptin\Core\Admin\SettingsPage\SendingSettings;
use MailOptin\Core\Core;
use MailOptin\Core\PluginSettings\Settings;
use MailOptin\Core\SendQueue\QueueRunner;
use MailOptin\Core\SendQueue\WpMailSender;

class PlatformTest extends \WP_UnitTestCase
{
    public function tear_down()
    {
        $_GET = $_POST = $_REQUEST = [];
        delete_option(QueueRunner::BLOCKED_OPTION);
        parent::tear_down();
    }

    public function test_mailoptin_pages_say_that_sending_stopped()
    {
        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', '1');
        wp_set_current_user(1);
        remove_all_actions('admin_init');
        remove_all_actions('admin_notices');
        QueueRunner::block('Wrong password');
        new SendingSettings();
        new AdminNotices();

        $_GET['page'] = MAILOPTIN_SETTINGS_SETTINGS_SLUG;
        set_current_screen('toplevel_page_mailoptin-settings');
        do_action('admin_init');

        ob_start();
        do_action('admin_notices');
        $this->assertSame(1, substr_count(ob_get_clean(), 'Wrong password'));
    }

    public function test_the_sender_name_is_plain_text()
    {
        $from = function ($name) {
            Settings::instance()->update('from_name', $name);
            Settings::instance()->update('from_email', 'hello@example.com');

            return WpMailSender::default_headers()[1];
        };

        $this->assertSame('From: Smith & Son\'s "best" <hello@example.com>', $from('Smith &amp; Son&#039;s &quot;best&quot;'));
        $this->assertSame('From: Smith Sons <hello@example.com>', $from('Smith &lt;Sons'));

        update_option('blogname', 'Tom & Jerry');
        $this->assertSame('From: Tom & Jerry <hello@example.com>', $from(''));
    }

    public function test_every_table_goes_with_a_deleted_network_site()
    {
        $ours = array_filter((new \ReflectionClass(Core::class))->getConstants(), function ($name) { return '_table_name' === substr($name, -11); }, ARRAY_FILTER_USE_KEY);

        $this->assertSame([], array_values(array_diff(
            array_map(function ($table) { return $GLOBALS['wpdb']->prefix . $table; }, $ours),
            \MailOptin\Core\Base::get_instance()->wpmu_drop_tables([])
        )));
    }

    public function test_no_scripts_on_a_site_without_campaigns()
    {
        $queued = function () {
            $GLOBALS['wp_scripts'] = null;
            \MailOptin\Core\RegisterScripts::get_instance()->public_js();

            return array_values(array_intersect(['mailoptin', 'mo-google-webfont'], wp_scripts()->queue));
        };

        $this->assertSame([], $queued());

        \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign('abcdefghij', 'First', 'BareMetal', 'lightbox');
        $this->assertSame(['mailoptin', 'mo-google-webfont'], $queued());
    }
}
