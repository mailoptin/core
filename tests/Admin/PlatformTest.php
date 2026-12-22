<?php

namespace MailOptin\Tests\Core\Admin;

use MailOptin\Core\Admin\AdminNotices;
use MailOptin\Core\Admin\SettingsPage\SendingSettings;
use MailOptin\Core\Core;
use MailOptin\Core\PluginSettings\Settings;
use MailOptin\Core\SendQueue\QueueRunner;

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
}
