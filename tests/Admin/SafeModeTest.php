<?php

namespace MailOptin\Tests\Core\Admin;

use MailOptin\Core\Admin\Customizer\SafeModeMUInstaller;
use MailOptin\Core\PluginSettings\Settings;

/** The must-use plugin behind the Customizer's safe mode. */
class SafeModeTest extends \WP_UnitTestCase
{
    const FILE = WPMU_PLUGIN_DIR . '/mailoptin-customizer-optimizer.php';

    protected $there;

    public function set_up()
    {
        parent::set_up();
        $this->there              = is_dir(WPMU_PLUGIN_DIR);
        $GLOBALS['wp_filesystem'] = null;
        if (file_exists(self::FILE)) unlink(self::FILE);
    }

    public function tear_down()
    {
        if (file_exists(self::FILE)) unlink(self::FILE);
        if ( ! $this->there && is_dir(WPMU_PLUGIN_DIR)) rmdir(WPMU_PLUGIN_DIR);
        $GLOBALS['wp_filesystem'] = null;
        Settings::instance()->update('enable_safe_mode', '');
        parent::tear_down();
    }

    protected function check()
    {
        (new SafeModeMUInstaller())->check_mu_plugin_status();
    }

    public function test_added_only_for_safe_mode_and_kept_up_to_date()
    {
        $this->check();
        $this->assertFileDoesNotExist(self::FILE);

        Settings::instance()->update('enable_safe_mode', 'true');
        $this->check();
        $current = file_get_contents(self::FILE);
        $this->assertStringContainsString('Version: 0.2', $current);

        file_put_contents(self::FILE, str_replace('Version: 0.2', 'Version: 0.1', $current));
        $this->check();
        $this->assertSame($current, file_get_contents(self::FILE));
    }

    public function test_a_site_that_cannot_write_files_directly_still_opens()
    {
        add_filter('filesystem_method', function () { return 'ftpext'; });
        Settings::instance()->update('enable_safe_mode', 'true');

        $this->check();
        $this->assertFileDoesNotExist(self::FILE);

        ob_start();
        do_action('admin_notices');
        $this->assertStringContainsString('Unable to create or write to mu-plugins directory', ob_get_clean());
    }
}
