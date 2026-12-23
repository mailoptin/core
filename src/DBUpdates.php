<?php

namespace MailOptin\Core;

use MailOptin\AdvanceAnalytics\AdvanceAnalytics;
use MailOptin\Core\PluginSettings\Settings;
use MailOptin\Core\RegisterActivation\CreateDBTables;
use MailOptin\Core\Repositories\ConversionSyncRepository;
use MailOptin\Core\Repositories\SuppressionRepository;
use MailOptin\Core\Repositories\OptinCampaignsRepository;

class DBUpdates
{
    public static $instance;

    const DB_VER = 31;

    public function init_options()
    {
        add_option('mo_db_ver', 0);
    }

    public function maybe_update()
    {
        $this->init_options();

        if (get_option('mo_db_ver', 0) >= self::DB_VER) {
            return;
        }

        // One request at a time; a lock older than 10 minutes belongs to a request that died.
        if ( ! add_option('mo_db_update_lock', time(), '', 'no')) {
            if ((int)get_option('mo_db_update_lock') > time() - 10 * MINUTE_IN_SECONDS) return;
            update_option('mo_db_update_lock', time(), false);
        }

        try {
            // The updates change tables, so those come first. Does nothing once installed.
            RegisterActivation\Base::mo_install();

            // update plugin
            $this->update();
        } finally {
            delete_option('mo_db_update_lock');
        }
    }

    public function update()
    {
        // no PHP timeout for running updates
        set_time_limit(0);

        // this is the current database schema version number
        $current_db_ver = get_option('mo_db_ver');

        // this is the target version that we need to reach
        $target_db_ver = self::DB_VER;

        // run update routines one by one until the current version number
        // reaches the target version number
        while ($current_db_ver < $target_db_ver) {
            // increment the current db_ver by one
            $current_db_ver++;

            // each db version will require a separate update function
            $update_method = "update_routine_{$current_db_ver}";

            if (method_exists($this, $update_method)) {
                call_user_func(array($this, $update_method));
            }
        }

        // update the option in the database, so that this process can always
        // pick up where it left off
        update_option('mo_db_ver', $current_db_ver);
    }

    public function update_routine_1()
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::conversions_table_name;

        $sql = "ALTER TABLE $table CHANGE date_added date_added DATETIME NOT NULL DEFAULT '1000-01-01 00:00:00';";

        $wpdb->query($sql);
    }

    public function update_routine_2()
    {
        OptinCampaignsRepository::burst_all_cache();
    }

    public function update_routine_3()
    {
        $db_options                       = get_option(MAILOPTIN_CONNECTIONS_DB_OPTION_NAME, []);
        $db_options['elementor_activate'] = 'true';
        update_option(MAILOPTIN_CONNECTIONS_DB_OPTION_NAME, $db_options);
    }

    public function update_routine_4()
    {
        $all_optin_settings = OptinCampaignsRepository::get_settings();

        // UPGRADE routing for Lite version where all previous created optin are set to show globally.
        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM')) {
            $all_optin_settings = OptinCampaignsRepository::get_settings();

            foreach ($all_optin_settings as $optin_campaign_id => $setting) {
                $all_optin_settings[$optin_campaign_id]['load_optin_globally'] = true;
            }
            OptinCampaignsRepository::updateSettings($all_optin_settings);
        } else {
            $sidebar_ids = OptinCampaignsRepository::get_sidebar_optin_ids();

            foreach ($sidebar_ids as $sidebar_id) {
                $all_optin_settings[$sidebar_id]['load_optin_globally'] = true;
            }
            OptinCampaignsRepository::updateSettings($all_optin_settings);
        }
    }

    public function update_routine_5()
    {
        // All previous optin with global load empty (which means false) should explicitly be false.
        if (defined('MAILOPTIN_DETACH_LIBSODIUM')) {

            $all_optin_settings = OptinCampaignsRepository::get_settings();

            foreach ($all_optin_settings as $optin_campaign_id => $setting) {
                if ( ! isset($all_optin_settings[$optin_campaign_id]['load_optin_globally']) || $all_optin_settings[$optin_campaign_id]['load_optin_globally'] === '') {
                    $all_optin_settings[$optin_campaign_id]['load_optin_globally'] = false;
                }
            }

            OptinCampaignsRepository::updateSettings($all_optin_settings);
        }
    }

    public function update_routine_6()
    {
        // migrate old integration settings to new one
        $all_optin_settings = OptinCampaignsRepository::get_settings();

        foreach ($all_optin_settings as $optin_campaign_id => $settings) {

            $new_integration_data = [];

            if ( ! isset($all_optin_settings[$optin_campaign_id]['connection_service'])) continue;

            $connection_service                            = $all_optin_settings[$optin_campaign_id]['connection_service'];
            $new_integration_data[0]['connection_service'] = $connection_service;
            unset($all_optin_settings[$optin_campaign_id]['connection_service']);

            if (isset($all_optin_settings[$optin_campaign_id]['connection_email_list'])) {
                $connection_email_list                            = $all_optin_settings[$optin_campaign_id]['connection_email_list'];
                $new_integration_data[0]['connection_email_list'] = $connection_email_list;
                unset($all_optin_settings[$optin_campaign_id]['connection_email_list']);
            }

            // migrate connection metadata
            if ( ! is_array($all_optin_settings[$optin_campaign_id])) continue;
            foreach ($settings as $key => $value) {
                if (strpos($key, $connection_service) !== false) {
                    if ($key == 'MailChimpConnect_user_input_interests') {
                        $new_integration_data[0]['MailChimpConnect_interests'] = $value;
                    } elseif ($key == 'MailChimpConnect_automatic_interests') {
                        $new_integration_data[0]['MailChimpConnect_interests'] = array_fill_keys($value, '');
                    } else {
                        $new_integration_data[0][$key] = $value;
                    }

                    unset($all_optin_settings[$optin_campaign_id][$key]);
                }
            }

            $all_optin_settings[$optin_campaign_id]['integrations'] = wp_json_encode($new_integration_data);
        }

        OptinCampaignsRepository::updateSettings($all_optin_settings);
    }

    public function update_routine_7()
    {
        global $wpdb;

        $collate = '';
        if ($wpdb->has_cap('collation')) {
            $collate = $wpdb->get_charset_collate();
        }

        $email_campaign_meta_table = $wpdb->prefix . Core::email_campaign_meta_table_name;

        $sql = "CREATE TABLE IF NOT EXISTS $email_campaign_meta_table (
                  meta_id bigint(20) NOT NULL AUTO_INCREMENT,
                  PRIMARY KEY  (meta_id),
                  email_campaign_id bigint(20) NOT NULL,
                  meta_key varchar(255) NULL,
                  meta_value longtext NULL
				) $collate;
				";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public function update_routine_8()
    {
        OptinCampaignsRepository::burst_all_cache();
    }

    public function update_routine_9()
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::conversions_table_name;

        if ( ! $wpdb->get_var("SHOW COLUMNS FROM $table LIKE 'custom_fields'")) {
            $wpdb->query("ALTER TABLE $table ADD custom_fields LONGTEXT NULL AFTER email;");
        }
    }

    public function update_routine_10()
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::campaign_log_table_name;

        $sql = "ALTER TABLE $table CHANGE content_html content_html LONGTEXT NOT NULL";

        $wpdb->query($sql);
    }

    public function update_routine_11()
    {
        global $wpdb;

        if (class_exists('MailOptin\AdvanceAnalytics\AdvanceAnalytics')) {

            $table = AdvanceAnalytics::advance_stat_table_name();

            if ($wpdb->query("SHOW COLUMNS FROM $table LIKE 'id'") === 0) {
                $wpdb->query("ALTER TABLE $table ADD id BIGINT NOT NULL PRIMARY KEY AUTO_INCREMENT FIRST");
            }
        }
    }

    public function update_routine_12()
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook('mo_twice_daily_recurring_job');
        }
    }

    public function update_routine_13()
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::email_campaigns_table_name;

        $wpdb->query("ALTER TABLE $table CHANGE name name varchar(200) NOT NULL;");
    }

    public function update_routine_14()
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::optin_campaigns_table_name;

        $wpdb->query("ALTER TABLE $table CHANGE name name varchar(200) NOT NULL;");
    }

    public function update_routine_15()
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::conversions_table_name;

        if ( ! $wpdb->get_var("SHOW COLUMNS FROM $table LIKE 'meta_data'")) {
            $wpdb->query("ALTER TABLE $table ADD COLUMN meta_data longtext NULL DEFAULT NULL;");
        }
    }

    public function update_routine_16()
    {
        $recaptcha_site_key = Settings::instance()->recaptcha_site_key();

        if ( ! empty($recaptcha_site_key)) {
            Settings::instance()->update('recaptcha_api_platform', 'classic');
        }
    }

    public function update_routine_17()
    {
        global $wpdb;

        $collate = '';
        if ($wpdb->has_cap('collation')) {
            $collate = $wpdb->get_charset_collate();
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        foreach (CreateDBTables::audience_tables_sql($collate) as $sql) {
            dbDelta($sql);
        }
    }

    /**
     * Copy the unsubscribe lists kept by the MailOptin Leads and WordPress Registered Users
     * newsletters into the suppression table, which the send queue checks before every email.
     * The options are left in place so downgrading doesn't email anyone who opted out.
     */
    public function update_routine_18()
    {
        $legacy = [
            'mo_leadbank_unsubscribers' => 'mo_leadbank_unsubscribe',
            'mo_wp_user_unsubscribers'  => 'mo_wp_user_unsubscribe',
        ];

        foreach ($legacy as $option_name => $source) {
            $emails = array_map(function ($encoded) {
                // Older handlers stored the value as it arrived in the URL, where "+" becomes a space.
                return (string)base64_decode(str_replace(' ', '+', (string)$encoded), true);
            }, (array)get_option($option_name, []));

            SuppressionRepository::add_many($emails, SuppressionRepository::REASON_UNSUBSCRIBED, $source);
        }
    }

    /**
     * Sync tracking for submissions. Submissions saved before this have no sync history, which the
     * Submissions screen shows as "Not recorded".
     */
    public function update_routine_19()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta(CreateDBTables::conversion_syncs_table_sql($collate));

        add_option(ConversionSyncRepository::TRACKING_SINCE_OPTION, current_time('mysql'));
    }

    /**
     * Tags and custom fields for built-in list subscribers.
     */
    public function update_routine_20()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        foreach (CreateDBTables::tags_fields_tables_sql($collate) as $sql) {
            dbDelta($sql);
        }
    }

    /**
     * Saved segments of built-in list subscribers.
     */
    public function update_routine_21()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta(CreateDBTables::segments_table_sql($collate));
    }

    /**
     * Open and click tracking for campaigns sent to built-in lists, and an index for finding
     * what a subscriber was sent.
     */
    public function update_routine_22()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        foreach (CreateDBTables::tracking_tables_sql($collate) as $sql) {
            dbDelta($sql);
        }

        foreach (CreateDBTables::audience_tables_sql($collate) as $sql) {
            if (false !== strpos($sql, Core::send_queue_table_name)) dbDelta($sql);
        }
    }

    /**
     * Campaign settings move from the two option rows into their own table.
     */
    public function update_routine_23()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta(CreateDBTables::campaign_settings_table_sql($collate));

        \MailOptin\Core\Repositories\CampaignSettingsRepository::migrate();
    }

    /**
     * Automations tables, and the send queue allowing one address more than once per campaign
     * log when the recipient differs: an automation email reaches the same person once per run.
     */
    public function update_routine_24()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        foreach (CreateDBTables::automations_tables_sql($collate) as $sql) {
            dbDelta($sql);
        }

        $queue = $wpdb->prefix . Core::send_queue_table_name;

        // Add the new key before dropping the old, so the table is never without one.
        if ( ! $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM $queue WHERE Key_name = %s", 'campaign_recipient'))) {
            $wpdb->query("ALTER TABLE $queue ADD UNIQUE KEY campaign_recipient (campaign_log_id,email,recipient_id)");
        }

        if ($wpdb->get_var($wpdb->prepare("SHOW INDEX FROM $queue WHERE Key_name = %s", 'campaign_email'))) {
            $wpdb->query("ALTER TABLE $queue DROP INDEX campaign_email");
        }

        // The send queue reads a campaign's state from this table on every pass.
        $log_meta = $wpdb->prefix . Core::campaign_log_meta_table_name;

        if ( ! $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM $log_meta WHERE Key_name = %s", 'campaign_log_id'))) {
            $wpdb->query("ALTER TABLE $log_meta ADD KEY campaign_log_id (campaign_log_id)");
        }

        // Automation emails find their campaign log by meta key and value.
        if ( ! $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM $log_meta WHERE Key_name = %s", 'key_value'))) {
            $wpdb->query("ALTER TABLE $log_meta ADD KEY key_value (meta_key(64),meta_value(32))");
        }
    }

    /**
     * Marketing consent from customers, users and members.
     */
    public function update_routine_25()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta(CreateDBTables::audience_consents_table_sql($collate));
    }

    /** The email log (Settings › Email log). */
    public function update_routine_26()
    {
        global $wpdb;

        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta(CreateDBTables::email_log_table_sql($collate));

        \MailOptin\Core\Sending\Sending::add_site_mailer_option();
    }

    /**
     * The send queue claims a campaign's next pending rows in id order. Without this key MySQL reads
     * every pending row in the queue and sorts them on each claim.
     */
    public function update_routine_27()
    {
        global $wpdb;

        $queue = $wpdb->prefix . Core::send_queue_table_name;

        if ( ! $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM $queue WHERE Key_name = %s", 'claim_order'))) {
            $wpdb->query("ALTER TABLE $queue ADD KEY claim_order (campaign_log_id,status,id)");
        }
    }

    /**
     * Fewer queries on every page view, and a key for the subscribers list's default order.
     *
     * Options read on each front-end request are made to exist, autoloaded: get_option() on an option
     * that doesn't exist queries the database every time.
     */
    public function update_routine_28()
    {
        global $wpdb;

        $this->add_subscribers_created_at_key();

        // Cart recording is on while a cart automation is live; most sites have none.
        add_option(\MailOptin\Core\Automations\Carts::LIVE_OPTION, 0, '', 'yes');

        // Customers and members settings, read by every form with a consent checkbox. Saving them
        // keeps whatever autoload the option has, so make it autoloaded if it was saved before.
        if ( ! add_option(\MailOptin\Core\Audience\Sources\Sources::OPTION, [], '', 'yes')) {
            if (function_exists('wp_set_option_autoload')) {
                wp_set_option_autoload(\MailOptin\Core\Audience\Sources\Sources::OPTION, true);
            } else {
                $wpdb->update($wpdb->options, ['autoload' => 'yes'], ['option_name' => \MailOptin\Core\Audience\Sources\Sources::OPTION]);
                wp_cache_delete('alloptions', 'options');
            }
        }
    }

    /**
     * When each campaign first went to a subscriber, for listing sent campaigns from the campaign
     * totals rather than the send queue (which old sends are now pruned from).
     */
    public function update_routine_29()
    {
        // Update 22 made the campaign totals table, so it exists by now.
        \MailOptin\Core\Repositories\CampaignActivityRepository::backfill_first_sent();
    }

    /**
     * On sites activated without a logged-in admin, the updates ran before the tables were there: submissions
     * weren't saved, for want of their newer columns.
     */
    public function update_routine_30()
    {
        $this->repair_tables();
    }

    /** Templates have new default colors: campaigns there are now keep the ones they had. */
    public function update_routine_31()
    {
        \MailOptin\Core\Repositories\ClassicColors::keep_for_existing();
    }

    /**
     * Create the tables, columns and keys that are missing. Leaves data and settings alone, unlike running
     * every update again.
     */
    public function repair_tables()
    {
        CreateDBTables::make();

        // The updates that only change tables.
        foreach ([1, 7, 9, 10, 11, 13, 14, 15, 24, 27] as $update) {
            $this->{"update_routine_$update"}();
        }

        $this->add_subscribers_created_at_key();
    }

    protected function add_subscribers_created_at_key()
    {
        global $wpdb;

        $subscribers = $wpdb->prefix . Core::subscribers_table_name;

        if ( ! $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM $subscribers WHERE Key_name = %s", 'created_at'))) {
            $wpdb->query("ALTER TABLE $subscribers ADD KEY created_at (created_at,id)");
        }
    }

    public static function get_instance()
    {
        if ( ! isset(self::$instance)) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}