<?php

namespace MailOptin\Tests\Core\Submissions;

use MailOptin\Core\AjaxHandler;
use MailOptin\Core\Audience\Subscription;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\OptinCampaignsRepository as OCR;
use MailOptin\Core\Repositories\OptinConversionsRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use WP_UnitTestCase;
use WPDieException;

/**
 * A form's request, from what the browser sends to what is saved and emailed.
 */
class FormSignupTest extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        \MailOptin\Core\Base::get_instance()->register_metadata_table();

        // The test install skips the DB updates that add these columns to the conversions table.
        global $wpdb;
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . $wpdb->prefix . 'mo_conversions');
        if ( ! in_array('custom_fields', $columns, true)) \MailOptin\Core\DBUpdates::get_instance()->update_routine_9();
        if ( ! in_array('meta_data', $columns, true)) \MailOptin\Core\DBUpdates::get_instance()->update_routine_15();
        update_option('mo_db_ver', \MailOptin\Core\DBUpdates::DB_VER);

        add_filter('mailoptin_disable_send_optin_error_email', '__return_true');
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', function () {
            return function () {
                throw new WPDieException();
            };
        });

        reset_phpmailer_instance();
    }

    public function tear_down()
    {
        $_REQUEST = [];

        parent::tear_down();
    }

    private function form($settings)
    {
        $id       = OCR::add_optin_campaign(wp_generate_password(10, false), 'Form ' . wp_generate_password(6, false), 'BareMetal', 'inpost');
        $all      = OCR::get_settings();
        $all[$id] = $settings;
        OCR::updateSettings($all);

        return $id;
    }

    private function built_in_lists($list_ids)
    {
        return ['integrations' => wp_json_encode(array_map(function ($list_id) {
            return ['connection_service' => 'MailOptinConnect', 'connection_email_list' => $list_id];
        }, $list_ids))];
    }

    private function submit($form_id, $data)
    {
        // WordPress adds slashes to everything a request holds.
        $_REQUEST['optin_data'] = wp_slash(array_merge(['optin_campaign_id' => $form_id, '_mo_timestamp' => time() - 60], $data));

        ob_start();
        try {
            (new \ReflectionClass(AjaxHandler::class))->newInstanceWithoutConstructor()->subscribe_to_email_list();
        } catch (WPDieException $e) {
        }

        return json_decode(ob_get_clean(), true);
    }

    private function sent_mail()
    {
        return tests_retrieve_phpmailer_instance()->mock_sent;
    }

    public function test_quotes_are_saved_as_typed()
    {
        $form = $this->form($this->built_in_lists([ListsRepository::create(['name' => 'News', 'double_optin' => 0])]));

        $this->assertTrue($this->submit($form, ['email' => "o'brien@example.com", 'name' => "D'Angelo \"Dee\" O'Neil"])['success']);

        $this->assertSame("D'Angelo \"Dee\" O'Neil", OptinConversionsRepository::get_conversions_by_email("o'brien@example.com")[0]['name']);
        $this->assertSame("D'Angelo", Subscribers::get_by_email("o'brien@example.com")['first_name']);
    }

    public function test_a_typed_password_only_reaches_the_field_it_is_mapped_to()
    {
        $form = $this->form([
            'integrations' => wp_json_encode([['connection_service' => 'PasswordConnect', 'connection_email_list' => 'x']]),
            'fields'       => wp_json_encode([['cid' => 'f1', 'field_type' => 'password', 'placeholder' => 'Password'], ['cid' => 'f2', 'field_type' => 'text', 'placeholder' => 'Color']]),
        ]);

        // A service that is down, so the sign-up is kept for a retry.
        if ( ! class_exists('MailOptin\PasswordConnect\Connect')) {
            eval('namespace MailOptin\PasswordConnect; class Connect extends \MailOptin\Core\Connections\AbstractConnect {
                public static $got; public $extras;
                public static function get_instance() { return new self(); }
                public function subscribe($email, $name, $list_id, $extras = null) { $this->extras = $extras; self::$got = [$extras["f1"] ?? null, wp_list_pluck($this->form_custom_fields(), "cid")]; return self::ajax_failure("down"); }
            }');
        }

        $emailed = null;
        add_filter('mo_leadbank_lead_data', function ($data) use (&$emailed) {
            return $emailed = $data;
        });

        $this->submit($form, ['email' => 'ann@example.com', 'f1' => 'secret-word', 'f2' => 'red']);

        // The integration still gets it, to make the user with, but not in the fields it sends along.
        $this->assertSame(['secret-word', [1 => 'f2']], \MailOptin\PasswordConnect\Connect::$got);

        $this->assertSame('{"Color":"red"}', $emailed['custom_fields']);

        global $wpdb;
        $this->assertStringNotContainsString('secret-word', wp_json_encode($wpdb->get_results("SELECT * FROM {$wpdb->prefix}mo_conversions")));
        $syncs = $wpdb->get_col("SELECT retry_data FROM {$wpdb->prefix}mo_conversion_syncs");
        $this->assertStringContainsString('red', end($syncs));
        $this->assertStringNotContainsString('secret-word', wp_json_encode($syncs));
    }

    public function test_values_that_do_not_fit_are_cut_instead_of_losing_the_submission()
    {
        $form = $this->form(['lead_bank_only' => true]);

        $response = $this->submit($form, [
            'email'           => 'ann@example.com',
            'name'            => str_repeat('é', 200),
            'user_agent'      => str_repeat('Mozilla ', 40),
            'conversion_page' => 'https://example.org/?fbclid=' . str_repeat('a', 400),
            'referrer'        => 'https://example.com/?gclid=' . str_repeat('b', 400),
        ]);

        $this->assertTrue($response['success']);

        $saved = OptinConversionsRepository::get_conversions_by_email('ann@example.com')[0];
        $this->assertSame(128, mb_strlen($saved['name']));
        $this->assertStringStartsWith('https://example.org/?fbclid=a', $saved['conversion_page']);

        OptinConversionsRepository::update($saved['id'], array_merge($saved, ['user_agent' => str_repeat('x', 500)]));
        $this->assertSame(150, strlen(OptinConversionsRepository::get_conversions_by_email('ann@example.com')[0]['user_agent']));
    }

    public function test_a_submission_that_could_not_be_saved_is_not_reported_as_received()
    {
        $form = $this->form(['lead_bank_only' => true]);

        // longer than the email column
        $response = $this->submit($form, ['email' => 'ann@' . str_repeat('a.', 100) . 'com']);

        $this->assertFalse($response['success']);
        $this->assertNotEmpty($response['message']);
    }

    public function test_one_email_confirms_every_list_a_form_adds()
    {
        $lists = [
            ListsRepository::create(['name' => 'News', 'double_optin' => 1]),
            ListsRepository::create(['name' => 'Events', 'double_optin' => 1]),
        ];

        $this->submit($this->form($this->built_in_lists($lists)), ['email' => 'ann@example.com']);

        $this->assertCount(1, $this->sent_mail());
        $this->assertStringContainsString('News', $this->sent_mail()[0]['body']);
        $this->assertStringContainsString('Events', $this->sent_mail()[0]['body']);
    }

    public function test_joining_another_list_soon_after_gets_its_own_confirmation()
    {
        foreach (['News', 'Events'] as $name) {
            Subscription::subscribe('ann@example.com', $list = ListsRepository::create(['name' => $name, 'double_optin' => 1]));
        }
        Subscription::subscribe('ann@example.com', $list);

        $this->assertCount(2, $this->sent_mail(), 'One for each new list, none for the repeated signup.');
        $this->assertStringContainsString('Events', $this->sent_mail()[1]['body']);
    }
}
