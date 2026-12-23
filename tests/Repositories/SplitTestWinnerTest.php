<?php

namespace MailOptin\Tests\Core\Repositories;

use MailOptin\Core\AjaxHandler;
use MailOptin\Core\OptinForms\Shortcodes;
use MailOptin\Core\OptinForms\Wheel\Spins;
use MailOptin\Core\Repositories\OptinCampaignMeta;
use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use MailOptin\Core\Repositories\OptinCampaignStat;
use WP_UnitTestCase;

/** Ending a split test keeps the campaign's ID, whichever version won. */
class SplitTestWinnerTest extends WP_UnitTestCase
{
    protected $parent;
    protected $variant;
    protected $loser;

    public function set_up()
    {
        parent::set_up();

        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', 'tests');

        global $wpdb;
        $wpdb->optin_campaignmeta = $wpdb->prefix . \MailOptin\Core\Core::optin_campaign_meta_table_name;
        Spins::maybe_install();

        // A paused test: every version is off.
        $this->parent  = $this->version('BareMetal', ['headline' => 'First']);
        $this->variant = $this->version('Columbine', ['headline' => 'Second']);
        $this->loser   = $this->version('BareMetal', ['headline' => 'Third']);
        Repository::update_settings_by_id($this->variant, ['form_custom_css' => 'div#' . Repository::get_optin_campaign_uuid($this->variant) . '{color:red}']);

        foreach ([$this->variant, $this->loser] as $id) OptinCampaignMeta::add_campaign_meta($id, 'split_test_parent', $this->parent);
        foreach ([$this->parent => 5, $this->variant => 7, $this->loser => 2] as $id => $count) {
            for ($i = 0; $i < $count; $i++) (new OptinCampaignStat($id))->save('impression');
            $this->lead($id);
        }

        $this->fresh();
    }

    protected function version($class, $settings)
    {
        $id = Repository::add_optin_campaign(AjaxHandler::generateUniqueId(), 'Test ' . wp_generate_password(6, false), $class, 'inpost');
        Repository::save_settings_by_id($id, $settings + ['activate_optin' => false]);

        return $id;
    }

    protected function lead($id)
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'mo_conversions', ['optin_id' => $id, 'optin_type' => 'inpost', 'email' => "lead$id@example.com", 'date_added' => current_time('mysql')]);
        // The same person spun the wheel of every version.
        $wpdb->insert(Spins::table(), ['optin_id' => $id, 'email_hash' => str_repeat('a', 64), 'once_key' => str_repeat('a', 64), 'created_at' => current_time('mysql')]);
    }

    protected function fresh()
    {
        Repository::flush_saved_customizer_data_cache();
        \MailOptin\Core\cache_transform_flush();
    }

    protected function leads($id)
    {
        global $wpdb;

        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mo_conversions WHERE optin_id = %d", $id));
    }

    public function test_a_variant_that_wins_takes_the_campaigns_place()
    {
        $uuid = Repository::get_optin_campaign_uuid($this->parent);

        OptinCampaignMeta::add_campaign_meta($this->variant, 'an_add_ons_count', '12.50');
        Repository::update_settings_by_id($this->variant, ['headline_font' => 'Lobster']);
        foreach (["form_fonts_$this->parent", "form_structure_$this->parent"] as $name) set_transient("mo_get_optin_$name", 'the old design');
        foreach (['footer', 'inpost'] as $name) set_transient("mo_get_optin_ids_{$name}_display", 'the old list');

        $this->assertTrue(Repository::end_split_test($this->parent, $this->variant));
        $this->fresh();

        $this->assertSame($uuid, Repository::get_optin_campaign_uuid($this->parent));
        $this->assertNull(Repository::get_optin_campaign_by_id($this->variant));
        $this->assertNull(Repository::get_optin_campaign_by_id($this->loser));
        $this->assertFalse(Repository::is_split_test_optin($this->parent));

        $this->assertStringContainsString('Lobster', wp_json_encode(\MailOptin\Core\Admin\Customizer\OptinForm\OptinFormFactory::make($this->parent)->get_optin_form_fonts()));
        foreach (["form_fonts_$this->parent", "form_structure_$this->parent", 'ids_footer_display', 'ids_inpost_display'] as $name) $this->assertStringNotContainsString('the old', wp_json_encode(get_transient("mo_get_optin_$name")), $name);

        $settings = Repository::get_settings_by_id($this->parent);
        $this->assertSame('Second', $settings['headline']);
        $this->assertSame("div#$uuid{color:red}", $settings['form_custom_css']);
        $this->assertSame('Columbine', Repository::get_optin_campaign_by_id($this->parent)['optin_class']);
        $this->assertTrue(Repository::is_activated($this->parent));
        $this->assertSame(7, (new OptinCampaignStat($this->parent))->get_impressions());
        $this->assertSame('12.50', OptinCampaignMeta::get_campaign_meta($this->parent, 'an_add_ons_count'));

        // The submissions of the whole test, and one spin a person.
        $this->assertSame(3, $this->leads($this->parent));
        $this->assertSame(1, (int)$GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . Spins::table()));

        // Where it was placed, it still shows.
        $this->go_to(get_permalink(self::factory()->post->create()));
        $this->assertStringContainsString("id='$uuid'", do_shortcode("[mo-optin-form id=\"$uuid\"]"));
    }

    public function test_the_campaign_itself_can_win()
    {
        $this->assertTrue(Repository::end_split_test($this->parent, $this->parent));
        $this->fresh();

        $this->assertSame('First', Repository::get_settings_by_id($this->parent)['headline']);
        $this->assertTrue(Repository::is_activated($this->parent));
        $this->assertSame(5, (new OptinCampaignStat($this->parent))->get_impressions());
        $this->assertNull(Repository::get_optin_campaign_by_id($this->variant));
    }

    public function test_a_campaign_outside_the_test_changes_nothing()
    {
        $other = $this->version('BareMetal', ['headline' => 'Other']);

        $this->assertFalse(Repository::end_split_test($this->parent, $other));
        $this->assertNotNull(Repository::get_optin_campaign_by_id($this->variant));
        $this->assertNotNull(Repository::get_optin_campaign_by_id($this->parent));
    }

    public function test_only_people_who_manage_mailoptin_see_that_an_embed_is_broken()
    {
        wp_set_current_user(0);
        $this->assertSame('', (string)Shortcodes::get_instance()->get_optin(0));

        wp_set_current_user(1);
        $this->assertStringContainsString('Invalid', Shortcodes::get_instance()->get_optin(0));
    }

    /** Analytics' daily totals, with one row a day, kind of event and value. */
    protected function daily($rows = [])
    {
        global $wpdb;
        $table = $wpdb->prefix . 'mo_optin_stat_daily';

        foreach ($rows as [$date, $id, $type, $dimension, $value, $count]) {
            $wpdb->insert($table, ['date' => $date, 'optin_id' => $id, 'stat_type' => $type, 'dimension' => $dimension, 'value' => $value, 'value_hash' => md5($value), 'count' => $count]);
        }

        return array_map('array_values', $wpdb->get_results("SELECT date, optin_id, stat_type, dimension, value, count FROM $table ORDER BY optin_id, date, stat_type, dimension, value", ARRAY_A));
    }

    public static function set_up_before_class()
    {
        parent::set_up_before_class();

        // As the Analytics add-on makes it.
        global $wpdb;
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mo_optin_stat_daily (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, date date NOT NULL, optin_id bigint(20) unsigned NOT NULL DEFAULT 0,
            stat_type varchar(20) NOT NULL, dimension varchar(10) NOT NULL, value varchar(191) NOT NULL DEFAULT '', value_hash char(32) CHARACTER SET ascii NOT NULL, count int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id), UNIQUE KEY day_value (date, optin_id, stat_type, dimension, value_hash), KEY date_dimension (date, dimension)) " . $wpdb->get_charset_collate());
    }

    public static function tear_down_after_class()
    {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}mo_optin_stat_daily");

        parent::tear_down_after_class();
    }

    protected function days_of_a_test()
    {
        $this->daily([
            ['2026-11-01', $this->parent, 'impression', 'total', '', 30],
            ['2026-11-01', $this->parent, 'conversion', 'total', '', 3],
            ['2026-11-01', $this->variant, 'impression', 'total', '', 30],
            ['2026-11-01', $this->variant, 'conversion', 'total', '', 12],
            ['2026-11-01', $this->loser, 'impression', 'total', '', 4],
            ['2026-11-01', $this->variant, 'impression', 'page', '/Blog', 1],
            ['2026-11-01', $this->loser, 'impression', 'page', '/blog', 2],
            ['2026-11-02', $this->variant, 'impression', 'total', '', 7],
            ['2026-11-02', 999999, 'impression', 'total', '', 5],
        ]);

        return [
            ['2026-11-01', (string)$this->parent, 'conversion', 'total', '', '15'],
            ['2026-11-01', (string)$this->parent, 'impression', 'page', '/Blog', '1'],
            ['2026-11-01', (string)$this->parent, 'impression', 'page', '/blog', '2'],
            ['2026-11-01', (string)$this->parent, 'impression', 'total', '', '64'],
            ['2026-11-02', (string)$this->parent, 'impression', 'total', '', '7'],
            ['2026-11-02', '999999', 'impression', 'total', '', '5'],
        ];
    }

    public function test_the_daily_totals_of_every_version_go_to_the_campaign()
    {
        $expected = $this->days_of_a_test();
        update_option('mo_advance_analytics_cache_gen', 4);

        $this->assertTrue(Repository::end_split_test($this->parent, $this->variant));

        $this->assertEqualsCanonicalizing($expected, $this->daily());
        $this->assertSame(5, (int)get_option('mo_advance_analytics_cache_gen'), 'Reports made before are not shown again');
        $this->assertFalse(get_option('mo_advance_analytics_rolling_up'), 'Analytics can sum its days again');
    }

    public function test_the_daily_totals_wait_while_analytics_sums_its_days()
    {
        $expected = $this->days_of_a_test();
        $args     = [$this->parent, [$this->variant, $this->loser]];
        add_option('mo_advance_analytics_rolling_up', time());

        $this->assertTrue(Repository::end_split_test($this->parent, $this->variant));
        $this->assertCount(9, $this->daily(), 'Nothing moved yet');
        $this->assertNotFalse(wp_next_scheduled('mo_merge_daily_stats', $args));

        // The job died: its lock is old.
        update_option('mo_advance_analytics_rolling_up', time() - HOUR_IN_SECONDS);
        do_action_ref_array('mo_merge_daily_stats', $args);
        $this->assertEqualsCanonicalizing($expected, $this->daily());

        // Again changes nothing.
        do_action_ref_array('mo_merge_daily_stats', $args);
        $this->assertEqualsCanonicalizing($expected, $this->daily());
    }

    public function test_without_analytics_there_are_no_daily_totals_to_move()
    {
        global $wpdb;
        $prefix = $wpdb->prefix;
        $wpdb->prefix = 'other_';
        Repository::merge_daily_stats($this->parent, [$this->variant]);
        $wpdb->prefix = $prefix;

        $this->assertSame('', $wpdb->last_error);
        $this->assertFalse(get_option('mo_advance_analytics_cache_gen'));
    }
}
