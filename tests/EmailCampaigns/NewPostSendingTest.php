<?php

namespace MailOptin\Tests\Core\EmailCampaigns;

use MailOptin\Core\Core;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\EmailCampaigns\Newsletter\Broadcasts;
use MailOptin\Core\EmailCampaigns\Newsletter\Newsletter;
use MailOptin\Core\EmailCampaigns\NewPublishPost\NewPublishPost;
use MailOptin\Core\Repositories\AbstractCampaignLogMeta;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use WP_UnitTestCase;

/** When a new-post email goes out, and when it shouldn't. */
class NewPostSendingTest extends WP_UnitTestCase
{
    protected $email;
    protected $list;

    public function set_up()
    {
        parent::set_up();

        foreach ([17, 20, 21, 22] as $version) DBUpdates::get_instance()->{'update_routine_' . $version}();
        update_option('mo_db_ver', DBUpdates::DB_VER);
        DBUpdates::get_instance()->update_routine_7();
        \MailOptin\Core\Base::get_instance()->register_metadata_table();
        if (is_null(\MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process)) {
            \MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process = new \MailOptin\Core\AsyncHandler\BGProcess();
        }
        add_filter('pre_http_request', function () { return ['response' => ['code' => 200], 'body' => '']; });
        update_option(MAILOPTIN_SETTINGS_DB_OPTION_NAME, ['from_name' => 'Acme Garden Supply', 'from_email' => 'hello@acmegarden.co']);

        $this->list = ListsRepository::create(['name' => 'Newsletter']);
        Subscribers::set_membership(Subscribers::create(['email' => 'ann@example.org', 'status' => Subscribers::STATUS_SUBSCRIBED]), $this->list, Subscribers::STATUS_SUBSCRIBED);

        $this->email = ER::add_email_campaign('New post alert', ER::NEW_PUBLISH_POST, 'Lucid');
        $this->set([
            'activate_email_campaign' => true,
            'email_campaign_subject'  => 'New: {{title}}',
            'connection_service'      => 'MailOptinConnect',
            'connection_email_list'   => (string)$this->list,
            'custom_post_type'        => 'post',
            'send_immediately'        => true,
        ]);
    }

    protected function set($settings)
    {
        ER::update_settings_by_id($this->email, $settings);
    }

    protected function logs($email = 0)
    {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . $wpdb->prefix . Core::campaign_log_table_name . ' WHERE email_campaign_id = %d ORDER BY id', $email ?: $this->email));
    }

    public function test_a_delayed_email_is_canceled_with_its_post_or_automation()
    {
        $this->set(['send_immediately' => false, 'schedule_digit' => '1', 'schedule_type' => 'hours']);

        $changes = [
            'nothing changed'   => function () {},
            'deleted'           => function ($post) { wp_delete_post($post, true); },
            'in the trash'      => function ($post) { wp_trash_post($post); },
            'back to a draft'   => function ($post) { wp_update_post(['ID' => $post, 'post_status' => 'draft']); },
            'made private'      => function ($post) { wp_update_post(['ID' => $post, 'post_status' => 'private']); },
            'rescheduled'       => function ($post) {
                $next_week = gmdate('Y-m-d H:i:s', time() + WEEK_IN_SECONDS);
                wp_update_post(['ID' => $post, 'post_status' => 'future', 'post_date' => $next_week, 'post_date_gmt' => $next_week]);
                $this->assertSame('future', get_post_status($post));
            },
            'private, from before its status was kept' => function ($post, $log) {
                wp_update_post(['ID' => $post, 'post_status' => 'private']);
                AbstractCampaignLogMeta::delete_campaignlog_meta($log, 'new_publish_post_status');
            },
            'automation paused' => function () { $this->set(['activate_email_campaign' => false]); },
        ];

        foreach ($changes as $what => $change) {
            $post = self::factory()->post->create();
            $logs = $this->logs();
            $log  = end($logs);
            $this->assertSame('queued', $log->status);

            $change($post, (int)$log->id);
            do_action('mailoptin_send_scheduled_email_campaign', $this->email, (int)$log->id);

            $logs = $this->logs();
            $this->assertSame('nothing changed' === $what ? 'sending' : 'canceled', end($logs)->status, $what);
        }
    }

    public function test_a_delayed_email_goes_out_once_when_its_event_runs_twice()
    {
        global $wpdb;

        $this->set(['send_immediately' => false, 'schedule_digit' => '1', 'schedule_type' => 'hours']);
        $post = self::factory()->post->create();
        $log  = (int)$this->logs()[0]->id;

        do_action('mailoptin_send_scheduled_email_campaign', $this->email, $log);
        // Where another run took the email first, and is still sending it.
        $wpdb->update($wpdb->prefix . Core::campaign_log_table_name, ['status' => 'processing'], ['id' => $log]);
        wp_trash_post($post);
        do_action('mailoptin_send_scheduled_email_campaign', $this->email, $log);

        $this->assertSame('processing', $this->logs()[0]->status, 'neither sent nor canceled by the second run');
    }

    public function test_a_delayed_email_for_a_post_announced_with_another_status()
    {
        $this->set(['send_immediately' => false, 'schedule_digit' => '1', 'schedule_type' => 'hours']);
        add_filter('mo_new_publish_post_condition_check', function ($send, $new, $old) { return 'private' === $new && 'private' !== $old; }, 10, 3);

        self::factory()->post->create(['post_status' => 'private']);
        do_action('mailoptin_send_scheduled_email_campaign', $this->email, (int)$this->logs()[0]->id);

        $this->assertSame('sending', $this->logs()[0]->status);
    }

    /** On purpose: many site owners try their emails out this way. */
    public function test_a_post_published_again_is_sent_again()
    {
        $post = self::factory()->post->create(['post_title' => 'Planting tulips', 'post_status' => 'publish']);
        $this->assertCount(1, $this->logs());

        // Saved again, it isn't news.
        wp_update_post(['ID' => $post, 'post_content' => 'Deeper.']);
        $this->assertCount(1, $this->logs());

        foreach (['draft', 'private', 'trash'] as $i => $status) {
            wp_update_post(['ID' => $post, 'post_status' => $status]);
            wp_update_post(['ID' => $post, 'post_status' => 'publish']);
            $this->assertCount($i + 2, $this->logs(), $status);
        }
    }

    public function test_an_integration_that_is_gone_is_a_failed_send()
    {
        $this->set(['connection_service' => 'GoneConnect']);
        self::factory()->post->create();
        $this->assertSame('failed', $this->logs()[0]->status);

        $broadcast = ER::add_email_campaign('Sale', ER::NEWSLETTER, 'Lucid');
        ER::update_settings_by_id($broadcast, ['email_campaign_title' => 'Sale', 'connection_service' => 'GoneConnect', 'connection_email_list' => '3']);

        $this->assertFalse(Broadcasts::can_send($broadcast));
        $this->assertStringContainsString('no longer available', implode(' ', wp_list_pluck(array_filter(Broadcasts::checks($broadcast), function ($check) { return ! $check['ok']; }), 'label')));

        // Scheduled before it went away.
        $this->assertFalse(Newsletter::get_instance()->dispatch($broadcast)['success']);
        $this->assertSame('failed', $this->logs($broadcast)[0]->status);
        $this->assertSame(Broadcasts::STATUS_FAILED, Broadcasts::status($broadcast)['status']);
    }

    public function test_a_title_is_plain_text_in_the_subject()
    {
        foreach (['Tom &amp; Jerry <em>say</em> "hi"' => 'New: Tom & Jerry say "hi"', 'Fish &#8217;n&#8217; chips' => 'New: Fish ’n’ chips', '5 < 6' => 'New: 5 < 6', 'One&#10;line&#13;&#10; of&nbsp;text' => 'New: One line of text', "Caf\xE9&#10;noir" => "New: Caf\xE9 noir"] as $title => $subject) {
            $this->assertSame($subject, NewPublishPost::format_campaign_subject('New: {{title}}', (object)['post_title' => $title]));
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_old_posts_being_imported_are_not_announced()
    {
        define('WP_IMPORTING', true);
        foreach (['Old' => '-3 years', 'From a feed' => '-1 hour'] as $title => $when) {
            self::factory()->post->create(['post_title' => $title, 'post_date' => gmdate('Y-m-d H:i:s', strtotime($when))]);
        }

        $this->assertSame(['New: From a feed'], wp_list_pluck($this->logs(), 'title'));
    }

    public function test_deleting_a_log_deletes_what_was_kept_with_it()
    {
        global $wpdb;
        $GLOBALS['hook_suffix'] = 'mailoptin';
        $meta = $wpdb->prefix . Core::campaign_log_meta_table_name;
        $kept = function () use ($wpdb, $meta) { return array_map('intval', $wpdb->get_col("SELECT DISTINCT campaign_log_id FROM $meta ORDER BY 1")); };

        for ($i = 0; $i < 3; $i++) self::factory()->post->create();
        $ids = array_map('intval', wp_list_pluck($this->logs(), 'id'));
        $this->assertSame($ids, $kept());

        $list = \MailOptin\Core\Admin\SettingsPage\Campaign_Log_List::get_instance();
        $list->delete_a_campaign_log($ids[0]);
        $this->assertSame([$ids[1], $ids[2]], $kept());

        $list->delete_all_campaign_log();
        $this->assertSame([], $kept());
    }

    public function test_the_email_is_titled_with_its_subject()
    {
        self::factory()->post->create(['post_title' => 'Save $10 & more']);

        $this->assertStringContainsString('<title>New: Save $10 &amp; more</title>', $this->logs()[0]->content_html);
    }

    public function test_a_copied_broadcast_keeps_its_subject()
    {
        global $wpdb;

        foreach (['Spring sale 1' => 'Spring sale 1', 'Spring sale 2' => '20% off all tulips'] as $name => $subject) {
            $broadcast = ER::add_email_campaign($name, ER::NEWSLETTER, 'Lucid');
            if ($name !== $subject) ER::update_settings_by_id($broadcast, ['email_campaign_title' => $subject]);

            (new \MailOptin\Core\Admin\SettingsPage\CloneEmailCampaign($broadcast))->forge();
            $copy = $wpdb->get_row("SELECT * FROM {$wpdb->prefix}" . Core::email_campaigns_table_name . ' ORDER BY id DESC LIMIT 1');

            $this->assertSame("$name - Copy", $copy->name);
            $this->assertSame($subject, Broadcasts::subject($copy->id));
        }
    }
}
