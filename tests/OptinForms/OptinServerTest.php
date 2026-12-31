<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\AjaxHandler;
use MailOptin\Core\Connections\AbstractConnect;
use MailOptin\Core\OptinForms\ConversionDataBuilder;
use MailOptin\Core\OptinForms\FrontEndOutput;
use MailOptin\Core\OptinForms\Wheel\Spins;
use MailOptin\Core\OptinForms\Wheel\Wheel;
use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use MailOptin\Core\Repositories\OptinCampaignStat;
use WP_UnitTestCase;

/** Optin campaigns: where they show, how they're counted, and what a sign-up answers. */
class OptinServerTest extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();
        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', 'tests');
        $GLOBALS['wpdb']->optin_campaignmeta = $GLOBALS['wpdb']->prefix . \MailOptin\Core\Core::optin_campaign_meta_table_name;
        Repository::flush_saved_customizer_data_cache();
        \MailOptin\Core\cache_transform_flush();
    }

    private function campaign($settings = [], $class = 'BareMetal', $type = 'lightbox')
    {
        $id = Repository::add_optin_campaign(wp_generate_password(10, false), wp_generate_password(8, false), $class, $type);
        $this->save($id, $settings + ['activate_optin' => true]);

        return $id;
    }

    private function save($id, $settings)
    {
        Repository::update_settings_by_id($id, $settings);
        \MailOptin\Core\cache_transform_flush();
    }

    public function test_page_rules_on_lists_of_posts()
    {
        $category = self::factory()->category->create();
        $post     = self::factory()->post->create(['post_category' => [$category]]);
        $front    = self::factory()->post->create(['post_type' => 'page']);
        $blog     = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Blog']);
        $id       = $this->campaign();

        $shows = function ($url, $settings) use ($id) {
            $this->save($id, $settings + ['load_optin_globally' => false, 'load_optin_index' => false, 'exclusive_post_types_load' => [], 'exclusive_post_types_posts_load' => [], 'pages_never_load' => []]);
            $this->go_to($url);

            return FrontEndOutput::get_instance()->page_level_targeting_rule_checker($id);
        };
        $posts = ['exclusive_post_types_load' => ['post']];

        $this->assertTrue($shows(get_permalink($post), $posts));
        $this->assertFalse($shows(get_category_link($category), $posts), 'A category is a list, not a post.');
        $this->assertFalse($shows('/?s=a', $posts));

        update_option('show_on_front', 'page');
        update_option('page_on_front', $front);
        update_option('page_for_posts', $blog);
        $on    = ['exclusive_post_types_posts_load' => [$blog]];
        $never = ['load_optin_globally' => true, 'pages_never_load' => [$blog]];

        $this->assertTrue($shows(get_permalink($blog), $on));
        $this->assertFalse($shows(get_permalink($blog), $never));
        foreach ([get_category_link($category), '/?s=a', '/?p=999999'] as $url) {
            $this->assertFalse($shows($url, $on), $url);
            $this->assertTrue($shows($url, $never), $url);
        }
    }

    public function test_switched_off_campaigns_cost_no_queries()
    {
        for ($i = 0; $i < 5; $i++) $this->campaign(['activate_optin' => false]);
        delete_transient('mo_get_optin_ids_footer_display');
        wp_cache_flush();

        $queries = 0;
        add_filter('query', function ($query) use (&$queries) {
            if (strpos($query, 'optin_campaignmeta')) $queries++;

            return $query;
        });
        FrontEndOutput::get_instance()->load_optin();

        $this->assertSame(1, $queries);
    }

    /**
     * In its own process: the stand-in for Premium's class.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_a_signup_counts_when_submissions_are_not_stored()
    {
        define('MAILOPTIN_DETACH_LIBSODIUM', true);
        eval('namespace MailOptin\Libsodium\LeadBank; class LeadBank { public static function is_leadbank_disabled() { return true; } }');
        eval('namespace MailOptin\CountedConnect; class Connect extends \MailOptin\Core\Connections\AbstractConnect {
            public static function get_instance() { return new self(); }
            public function subscribe() { return self::ajax_success(); }
        }');

        $data                    = new ConversionDataBuilder();
        $data->optin_campaign_id = $this->campaign(['lead_bank_only' => false, 'integrations' => wp_json_encode([['connection_service' => 'CountedConnect', 'connection_email_list' => '1']])]);
        $data->email             = 'a@example.com';
        $data->payload           = ['email' => 'a@example.com', '_mo_timestamp' => time() - 9];

        $this->assertTrue(AjaxHandler::do_optin_conversion($data)['success']);
        \MailOptin\Core\cache_transform_flush();
        $this->assertSame(1, (new OptinCampaignStat($data->optin_campaign_id))->get_conversions());
    }

    public function test_an_integration_without_a_service_is_an_error()
    {
        $data                    = new ConversionDataBuilder();
        $data->optin_campaign_id = $this->campaign(['lead_bank_only' => false, 'integrations' => wp_json_encode([['connection_service' => '']])]);
        $data->email             = 'a@example.com';
        $data->payload           = ['email' => 'a@example.com', '_mo_timestamp' => time() - 9];

        $this->assertSame(AbstractConnect::ajax_failure(AjaxHandler::no_email_provider_or_list_error()), AjaxHandler::do_optin_conversion($data));
    }

    public function test_the_error_email_is_escaped_and_does_not_leak_into_the_next()
    {
        reset_phpmailer_instance();
        AbstractConnect::send_optin_error_email($this->campaign(), 'Bad key <form>x</form>');
        wp_mail('a@example.com', 'Please confirm', 'Hello');

        $this->assertStringNotContainsString('<form', substr(strstr(tests_retrieve_phpmailer_instance()->get_sent(0)->body, 'Content-Type: text/html'), 0));
        $this->assertStringNotContainsString('Bad key', tests_retrieve_phpmailer_instance()->get_sent(1)->body);
    }

    public function test_a_form_without_google_fonts_keeps_that_answer()
    {
        $font = ['headline_font' => 'Arial', 'description_font' => 'Arial', 'name_field_font' => 'Arial', 'email_field_font' => 'Arial', 'note_font' => 'Arial', 'submit_button_font' => 'Arial', 'cta_button_font' => 'Arial'];
        // An older field, saved without a font.
        $form = \MailOptin\Core\Admin\Customizer\OptinForm\OptinFormFactory::make($this->campaign($font + ['fields' => wp_json_encode([['cid' => 'abc', 'field_type' => 'text']])]));

        $written = 0;
        add_action('setted_transient', function ($name) use (&$written) {
            if (0 === strpos($name, 'mo_get_optin_form_fonts_')) $written++;
        });
        $form->get_optin_form_fonts();
        $this->assertSame('', $form->get_optin_form_fonts());
        $this->assertSame(1, $written);
    }

    public function test_a_refused_spin_can_be_tried_again()
    {
        Spins::maybe_install();
        $slice = ['label' => 'Ten', 'type' => 'code', 'code' => 'TEN', 'chance' => 50, 'color' => '#2f6b4f', 'ink' => '#ffffff'];
        $id    = $this->campaign(['wheel_once' => true, 'wheel_slices' => wp_json_encode([['id' => 'a'] + $slice, ['id' => 'b'] + $slice])], 'WheelSplit');

        add_filter('mailoptin_wheel_spins_per_ip_per_hour', $one = function () { return 1; });
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->assertFalse(Wheel::spin($id, 'a@example.com')['already']);
        $this->assertTrue(Wheel::spin($id, 'b@example.com')['already']);

        remove_filter('mailoptin_wheel_spins_per_ip_per_hour', $one);
        $this->assertFalse(Wheel::spin($id, 'b@example.com')['already']);
    }

    public function test_the_odds_leave_out_prizes_that_can_not_be_given()
    {
        $this->assertSame('5 in 10 spins win a prize.', Wheel::odds_line([
            ['type' => 'coupon', 'coupon' => 0, 'chance' => 80],
            ['type' => 'code', 'code' => 'TEN', 'chance' => 10],
            ['type' => 'none', 'chance' => 10],
        ]));
    }

    public function test_views_that_arrive_together_are_all_counted()
    {
        $stat = new OptinCampaignStat($this->campaign());
        $stat->save('impression');

        // Another visitor's, between this one's read and write.
        add_filter('query', $other = function ($query) use (&$other, $stat) {
            if (0 === strpos(trim($query), 'UPDATE') && strpos($query, 'optin_campaignmeta')) {
                remove_filter('query', $other);
                $stat->save('impression');
            }

            return $query;
        });
        $stat->save('impression');
        remove_filter('query', $other);

        \MailOptin\Core\cache_transform_flush();
        $this->assertSame(3, $stat->get_impressions());
    }

    /**
     * In its own process: custom fields are Premium's.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_a_list_selection_without_lists_leaves_the_other_fields()
    {
        define('MAILOPTIN_DETACH_LIBSODIUM', true);
        $id = $this->campaign(['fields' => wp_json_encode([
            ['cid' => 'plan', 'field_type' => 'hidden', 'hidden_value' => 'the "big" one'],
            ['cid' => 'lists', 'field_type' => 'list_subscription'],
            ['cid' => 'phone', 'field_type' => 'text', 'placeholder' => 'Phone'],
        ])]);
        $html = \MailOptin\Core\Admin\Customizer\OptinForm\OptinFormFactory::make($id)->shortcode_optin_form_custom_fields([]);

        $this->assertStringContainsString('name="phone"', $html);
        $this->assertStringContainsString('value="the &quot;big&quot; one"', $html);
    }

    public function test_versions_of_a_split_test_are_not_counted_and_nothing_stays_after_deleting()
    {
        global $wpdb;
        $parent = $this->campaign();
        $list   = new \ReflectionClass(\MailOptin\Core\Admin\SettingsPage\OptinCampaign_List::class);
        $counts = function () use ($list, $wpdb) {
            $table = $list->newInstanceWithoutConstructor();
            foreach (['wpdb' => $wpdb, 'table' => $wpdb->prefix . 'mo_optin_campaigns', 'fqn_lite_themes' => ['lightbox/BareMetal']] as $name => $value) {
                $p = $list->getProperty($name);
                $p->setAccessible(true);
                $p->setValue($table, $value);
            }

            return [$table->type_counts()[''], count($table->get_optin_campaign(200))];
        };
        [$before] = $counts();

        $variant = $this->campaign();
        \MailOptin\Core\Repositories\OptinCampaignMeta::add_campaign_meta($variant, 'split_test_parent', $parent);
        (new OptinCampaignStat($variant))->save('impression');
        $this->assertSame([$before, $before], $counts());

        Repository::delete_optin_campaign($variant);
        $this->assertSame('0', $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->optin_campaignmeta WHERE optin_campaign_id = %d", $variant)));
    }
}
