<?php

namespace MailOptin\Tests\Core\Admin;

use MailOptin\Core\Admin\SettingsPage\Settings as SettingsPage;
use MailOptin\Core\Core;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\PluginSettings\Settings;
use MailOptin\Core\RegisterActivation\CreateDBTables;
use MailOptin\Core\Repositories\OptinCampaignsRepository as OCR;

/** Tables of their own, under another prefix, as the test suite makes its tables temporary. */
class InstallTest extends \WP_UnitTestCase
{
    const PREFIX = 'moinstall_';

    protected $prefix;

    public function set_up()
    {
        parent::set_up();
        global $wpdb;

        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);

        $this->prefix = $wpdb->prefix;
        $wpdb->prefix = self::PREFIX;
        $this->drop();

        $GLOBALS['EZSQL_ERROR'] = [];
        delete_option('mo_plugin_activated');
        delete_option('mo_db_ver');
        wp_set_current_user(0);
    }

    public function tear_down()
    {
        $this->drop();
        $GLOBALS['wpdb']->prefix = $this->prefix;
        $_GET                    = $_REQUEST = [];
        parent::tear_down();
    }

    protected function drop()
    {
        global $wpdb;

        foreach ($wpdb->get_col("SHOW TABLES LIKE '" . self::PREFIX . "%'") as $table) $wpdb->query("DROP TABLE $table");
    }

    protected function assert_complete()
    {
        global $wpdb;

        // dbDelta() describes every table first, there or not.
        $this->assertSame([], array_values(array_filter((array)$GLOBALS['EZSQL_ERROR'], function ($error) {
            return 0 !== strpos($error['query'], 'DESCRIBE');
        })));

        $type = function ($table, $column) use ($wpdb) {
            return $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}$table LIKE '$column'", 1);
        };

        $this->assertSame('longtext', $type(Core::conversions_table_name, 'custom_fields'));
        $this->assertSame('longtext', $type(Core::conversions_table_name, 'meta_data'));
        $this->assertSame('longtext', $type(Core::campaign_log_table_name, 'content_html'));
        $this->assertSame('varchar(200)', $type(Core::optin_campaigns_table_name, 'name'));
        $this->assertSame('varchar(200)', $type(Core::email_campaigns_table_name, 'name'));
        $this->assertNotEmpty($type(Core::email_campaign_meta_table_name, 'meta_key'));
        $this->assertNotEmpty($type(Core::email_log_table_name, 'id'));
    }

    public function test_installed_without_a_logged_in_admin()
    {
        // In the plugin, but not in this package.
        if ( ! class_exists('\MailOptin\HubspotConnect\ConnectSettingsPage')) {
            eval('namespace MailOptin\HubspotConnect; class ConnectSettingsPage { public static function get_instance() { return new self(); } public function clear_connection_cache() {} }');
        }

        DBUpdates::get_instance()->maybe_update();

        $this->assert_complete();
        $this->assertSame('true', get_option('mo_plugin_activated'));
        $this->assertSame((string)DBUpdates::DB_VER, (string)get_option('mo_db_ver'));
    }

    public function test_a_site_whose_updates_ran_before_its_tables_were_there_is_repaired()
    {
        CreateDBTables::make();
        update_option('mo_plugin_activated', 'true');
        update_option('mo_db_ver', 29);
        $this->assertNull($GLOBALS['wpdb']->get_var('SHOW COLUMNS FROM ' . self::PREFIX . Core::conversions_table_name . " LIKE 'custom_fields'"));

        DBUpdates::get_instance()->maybe_update();

        $this->assert_complete();
    }

    public function test_repairing_the_tables_changes_no_settings()
    {
        global $wpdb;

        CreateDBTables::make();
        update_option('mo_plugin_activated', 'true');
        update_option('mo_db_ver', DBUpdates::DB_VER);
        $wpdb->query('DROP TABLE ' . self::PREFIX . Core::email_log_table_name);

        Settings::instance()->update('recaptcha_site_key', 'key');
        Settings::instance()->update('recaptcha_api_platform', 'enterprise');
        OCR::updateSettings([7 => ['campaign_title' => 'Chosen pages only']]);

        wp_set_current_user(1);
        $_GET = $_REQUEST = ['mo-install-missing-db' => 'true', '_wpnonce' => wp_create_nonce('mo_install_missing_db_tables')];
        add_filter('wp_redirect', function () { throw new \RuntimeException('done'); });

        try {
            SettingsPage::get_instance()->install_missing_db_tables();
            $this->fail('No redirect.');
        } catch (\RuntimeException $e) {
        }
        DBUpdates::get_instance()->maybe_update();

        $this->assert_complete();
        $this->assertSame('enterprise', get_option(MAILOPTIN_SETTINGS_DB_OPTION_NAME)['recaptcha_api_platform']);
        $this->assertSame(['campaign_title' => 'Chosen pages only'], OCR::get_settings()[7]);
    }
}
