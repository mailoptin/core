<?php

namespace MailOptin\Tests\Core\Repositories;

use MailOptin\Core\Connections\AbstractConnect;
use WP_UnitTestCase;

class AbstractConnectTest extends WP_UnitTestCase
{
    public $instance;
    public $mail_filter;
    public $disable_email_filter;
    public $notification_key;

    public function set_up()
    {
        parent::set_up();
    }

    public function tear_down()
    {
        if ( ! empty($this->mail_filter)) {
            remove_filter('pre_wp_mail', $this->mail_filter);
        }

        if ( ! empty($this->disable_email_filter)) {
            remove_filter('mailoptin_disable_send_optin_error_email', $this->disable_email_filter);
        }

        if ( ! empty($this->notification_key)) {
            delete_transient($this->notification_key);
        }

        if (file_exists(AbstractConnect::optin_error_log_path('mailchimp'))) {
            $this->unlink(AbstractConnect::optin_error_log_path('mailchimp'));
        }

        parent::tear_down();
    }


    public function testSaveOptinErrorLog()
    {
        AbstractConnect::save_optin_error_log('hello', 'mailchimp');
        AbstractConnect::save_optin_error_log('hi', 'mailchimp');

        $content = file_get_contents(AbstractConnect::optin_error_log_path('mailchimp'));

        // Each line is prefixed with the time it was logged.
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}: hello\r\n\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}: hi\r\n$/', $content);
    }

    public function testLogsSavedUnderPlainNamesAreMovedOutOfReach()
    {
        AbstractConnect::save_optin_error_log('hello', 'mailchimp');

        $path = AbstractConnect::optin_error_log_path('mailchimp');
        $old  = MAILOPTIN_OPTIN_ERROR_LOG . 'mailchimp.log';

        $this->assertFileExists(MAILOPTIN_OPTIN_ERROR_LOG . '.htaccess');
        $this->assertFileDoesNotExist($old);

        rename($path, $old);
        unlink(MAILOPTIN_OPTIN_ERROR_LOG . '.htaccess');

        // twice: a log already renamed stays where it is
        AbstractConnect::secure_optin_error_logs();
        AbstractConnect::secure_optin_error_logs();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists(MAILOPTIN_OPTIN_ERROR_LOG . '.htaccess');
        $this->assertTrue(AbstractConnect::has_optin_error_log('mailchimp'));
        $this->assertStringContainsString('hello', AbstractConnect::get_optin_error_log('mailchimp'));
    }

    public function testSendOptinErrorEmailThrottlesRepeatedNotifications()
    {
        $error_message          = 'Unit test optin error ' . microtime(true);
        $this->notification_key = 'mailoptin_optin_error_email_' . md5('0||' . $error_message);
        $sent_emails            = [];

        $this->disable_email_filter = function () {
            return false;
        };

        $this->mail_filter = function ($pre_wp_mail, $atts) use (&$sent_emails) {
            $sent_emails[] = $atts;

            return true;
        };

        add_filter('mailoptin_disable_send_optin_error_email', $this->disable_email_filter);
        add_filter('pre_wp_mail', $this->mail_filter, 10, 2);

        AbstractConnect::send_optin_error_email(0, $error_message);
        AbstractConnect::send_optin_error_email(0, $error_message);

        $this->assertCount(1, $sent_emails);
        $this->assertNotFalse(strpos($sent_emails[0]['subject'], 'Unknown optin campaign'));
    }


    public function test_a_refresh_token_arrives_as_it_was_issued()
    {
        $asked = '';
        add_filter('pre_http_request', function ($reply, $args, $url) use (&$asked) {
            $asked = $url;

            return ['headers' => [], 'cookies' => [], 'response' => ['code' => 200, 'message' => 'OK'], 'body' => '{"success":true,"data":{}}'];
        }, 10, 3);

        AbstractConnect::static_oauth_token_refresh('testservice', 'a+b/c&d=e%2B', ['location' => 'e+u']);

        parse_str(wp_parse_url($asked, PHP_URL_QUERY), $query);
        $this->assertSame(['refresh_token' => 'a+b/c&d=e%2B', 'location' => 'e+u'], $query);
    }
}
