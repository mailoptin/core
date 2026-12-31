<?php

namespace MailOptin\Tests\Core\EmailCampaigns;

use MailOptin\Core\AjaxHandler;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;

/** The test email sent from the Customizer. Not in the "ajax" group, which the test suite skips. */
class CustomizerTestEmailTest extends \WP_Ajax_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        foreach ([17, 20, 21, 22] as $version) DBUpdates::get_instance()->{'update_routine_' . $version}();
        \MailOptin\Core\Base::get_instance()->register_metadata_table();
        add_filter('pre_http_request', function () { return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []]; });
        add_action('wp_ajax_mailoptin_send_test_email', [new AjaxHandler(), 'send_test_email']);
        update_option(MAILOPTIN_SETTINGS_DB_OPTION_NAME, ['from_name' => 'Acme Garden Supply', 'from_email' => 'hello@acmegarden.co']);
        reset_phpmailer_instance();
        $this->_setRole('administrator');
    }

    protected function send($type, $settings)
    {
        $id = ER::add_email_campaign('Test ' . uniqid(), $type, 'Lucid');
        ER::update_settings_by_id($id, $settings + ['email_campaign_subject' => 'Hi {{subscriber.first_name|there}}: {{title}}']);
        $_POST = ['email_campaign_id' => $id, 'email' => 'ann@example.org', 'security' => wp_create_nonce('mailoptin-send-test-email-nonce')];

        try {
            $this->_handleAjax('mailoptin_send_test_email');
        } catch (\WPAjaxDieContinueException $e) {
        }

        return tests_retrieve_phpmailer_instance()->get_sent(count(tests_retrieve_phpmailer_instance()->mock_sent) - 1);
    }

    public function test_links_for_recipients_point_nowhere()
    {
        foreach ([ER::NEW_PUBLISH_POST, ER::POSTS_EMAIL_DIGEST] as $type) {
            $email = $this->send($type, []);

            $this->assertStringNotContainsString('{{unsubscribe}}', $email->body, $type);
            $this->assertStringNotContainsString('{{webversion}}', $email->body, $type);
            $this->assertStringContainsString('Hi there', $email->subject);
        }
    }

    public function test_a_chosen_post_that_was_deleted_gives_the_sample()
    {
        $post = self::factory()->post->create(['post_title' => 'Tulips']);
        $this->assertStringContainsString('Tulips', $this->send(ER::NEW_PUBLISH_POST, ['post_as_preview' => $post])->subject);

        wp_delete_post($post, true);
        $email = $this->send(ER::NEW_PUBLISH_POST, ['post_as_preview' => $post]);
        $title = \MailOptin\Core\Admin\Customizer\EmailCampaign\SolitaryDummyContent::title();
        $this->assertStringContainsString($title, $email->subject);
        $this->assertStringContainsString($title, $email->body);
    }
}
