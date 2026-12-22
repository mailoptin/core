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
}
