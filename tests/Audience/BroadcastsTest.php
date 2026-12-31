<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Admin\SettingsPage\Broadcast_Page;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\EmailCampaigns\Newsletter\Broadcasts;
use MailOptin\Core\Repositories\EmailCampaignMeta;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SendQueueRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use MailOptin\Core\SendQueue\QueueRunner;
use WP_UnitTestCase;

class BroadcastsTest extends WP_UnitTestCase
{
    protected $list_id;
    protected $campaign_id;

    public function set_up()
    {
        parent::set_up();

        foreach ([17, 20, 21, 22] as $version) DBUpdates::get_instance()->{'update_routine_' . $version}();
        update_option('mo_db_ver', DBUpdates::DB_VER);

        // DB update 7 makes the email campaign meta table.
        DBUpdates::get_instance()->update_routine_7();
        \MailOptin\Core\Base::get_instance()->register_metadata_table();
        if (is_null(\MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process)) {
            \MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process = new \MailOptin\Core\AsyncHandler\BGProcess();
        }
        add_filter('pre_http_request', function () {
            return ['response' => ['code' => 200], 'body' => ''];
        });

        update_option(MAILOPTIN_SETTINGS_DB_OPTION_NAME, ['from_name' => 'Acme Garden Supply', 'from_email' => 'hello@acmegarden.co']);

        $this->list_id     = ListsRepository::create(['name' => 'Newsletter']);
        $this->campaign_id = ER::add_email_campaign('November notes', ER::NEWSLETTER, 'Lucid');

        Broadcasts::save($this->campaign_id, ['email_campaign_title' => 'Hi {{subscriber.first_name|friend}}', 'connection_service' => 'MailOptinConnect', 'connection_email_list' => (string)$this->list_id]);
    }

    public function tear_down()
    {
        \MailOptin\Core\Repositories\CampaignSettingsRepository::delete_all(\MailOptin\Core\Repositories\CampaignSettingsRepository::TYPE_EMAIL);
        $_POST = $_GET = $_REQUEST = [];

        parent::tear_down();
    }

    protected function member($email, $first_name = '')
    {
        $id = Subscribers::create(['email' => $email, 'first_name' => $first_name, 'status' => Subscribers::STATUS_SUBSCRIBED]);
        Subscribers::set_membership($id, $this->list_id, Subscribers::STATUS_SUBSCRIBED);

        return $id;
    }

    protected function queued()
    {
        global $wpdb;

        return (int)$wpdb->get_var('SELECT COUNT(*) FROM ' . SendQueueRepository::table());
    }

    public function test_status_follows_the_last_send()
    {
        $this->assertSame(Broadcasts::STATUS_DRAFT, Broadcasts::status($this->campaign_id)['status']);

        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);
        $this->assertSame(Broadcasts::STATUS_SCHEDULED, Broadcasts::status($this->campaign_id)['status']);
        Broadcasts::cancel($this->campaign_id);

        global $wpdb;
        $logs = $wpdb->prefix . \MailOptin\Core\Core::campaign_log_table_name;

        foreach (['sending' => Broadcasts::STATUS_SENDING, 'processed' => Broadcasts::STATUS_SENT, 'failed' => Broadcasts::STATUS_FAILED] as $log_status => $expected) {
            $wpdb->insert($logs, ['email_campaign_id' => $this->campaign_id, 'title' => 'x', 'content_html' => '', 'content_text' => '', 'status' => $log_status]);
            $this->assertSame($expected, Broadcasts::status($this->campaign_id)['status'], $log_status);
        }
    }

    public function test_schedule_needs_a_future_time_and_can_be_cancelled()
    {
        $this->assertSame('mo_broadcast_past', Broadcasts::schedule($this->campaign_id, time() - 10)->get_error_code());

        $at = time() + DAY_IN_SECONDS;
        $this->assertTrue(Broadcasts::schedule($this->campaign_id, $at));
        $this->assertSame($at, wp_next_scheduled(Broadcasts::CRON_HOOK, [$this->campaign_id]));
        $this->assertSame(gmdate('Y-m-d H:i:s', $at), Broadcasts::scheduled_at($this->campaign_id));

        Broadcasts::cancel($this->campaign_id);
        $this->assertFalse(wp_next_scheduled(Broadcasts::CRON_HOOK, [$this->campaign_id]));
        $this->assertNull(Broadcasts::scheduled_at($this->campaign_id));
    }

    public function test_scheduled_send_goes_out_once()
    {
        $this->member('a@example.com');
        $this->member('b@example.com');

        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);
        EmailCampaignMeta::update_meta_data($this->campaign_id, Broadcasts::SCHEDULE_META, gmdate('Y-m-d H:i:s', time() - 60));

        Broadcasts::get_instance()->run_scheduled($this->campaign_id);
        $this->assertSame(2, $this->queued());
        $this->assertNull(Broadcasts::scheduled_at($this->campaign_id));

        // A repeated or overlapping cron run sends nothing more.
        Broadcasts::get_instance()->run_scheduled($this->campaign_id);
        $this->assertSame(2, $this->queued());
        $this->assertSame(Broadcasts::STATUS_SENDING, Broadcasts::status($this->campaign_id)['status']);
    }

    public function test_the_cron_url_sends_a_broadcast_that_is_due()
    {
        $this->member('a@example.com');
        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);

        Broadcasts::run_due();
        $this->assertSame(0, $this->queued(), 'Not yet.');

        EmailCampaignMeta::update_meta_data($this->campaign_id, Broadcasts::SCHEDULE_META, gmdate('Y-m-d H:i:s', time() - 7200));
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', function () {
            return function () {
                throw new \Exception('done');
            };
        });
        $_GET['mo_queue_run'] = QueueRunner::run_key();

        ob_start();
        try {
            QueueRunner::get_instance()->cron_url_handler();
        } catch (\Exception $e) {
            $this->assertSame('done', $e->getMessage());
        }
        ob_end_clean();

        $this->assertSame(1, $this->queued());
        $this->assertNull(Broadcasts::scheduled_at($this->campaign_id));
    }

    public function test_cancelled_schedule_doesnt_send()
    {
        $this->member('a@example.com');

        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);
        Broadcasts::cancel($this->campaign_id);

        Broadcasts::get_instance()->run_scheduled($this->campaign_id);
        $this->assertSame(0, $this->queued());
    }

    public function test_checks_block_on_missing_essentials_and_warn_about_a_test()
    {
        $labels = function () {
            return array_map(function ($check) {
                return [$check['label'], $check['ok'], $check['blocking']];
            }, Broadcasts::checks($this->campaign_id));
        };

        $this->assertFalse(Broadcasts::can_send($this->campaign_id), 'Nobody to send to.');
        $this->assertContains(['Audience: 0 people', false, true], $labels());

        $this->member('a@example.com');
        $this->assertTrue(Broadcasts::can_send($this->campaign_id));
        $this->assertContains(['Test email sent', false, false], $labels(), 'No test is a warning only.');

        Broadcasts::save($this->campaign_id, ['email_campaign_title' => ' ']);
        $this->assertFalse(Broadcasts::can_send($this->campaign_id));
    }

    public function test_test_email_uses_the_subscriber_with_that_address()
    {
        reset_phpmailer_instance();
        $this->member('amara@example.com', 'Amara');

        $this->assertTrue(Broadcasts::send_test($this->campaign_id, 'amara@example.com'));
        $this->assertTrue(Broadcasts::send_test($this->campaign_id, 'stranger@example.com'));
        $this->assertFalse(Broadcasts::send_test($this->campaign_id, 'not an email'));

        $sent = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertSame('[Test] Hi Amara', $sent[0]['subject']);
        $this->assertSame('[Test] Hi friend', $sent[1]['subject']);
        $this->assertStringNotContainsString('{{unsubscribe}}', $sent[0]['body']);
        $this->assertNotEmpty(EmailCampaignMeta::get_meta_data($this->campaign_id, Broadcasts::TEST_META));
    }

    protected function post($action, $fields = [])
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $_GET     = ['page' => MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_SLUG, 'view' => Broadcast_Page::VIEW, 'id' => $this->campaign_id];
        $_POST    = $fields + ['mo_broadcast_action' => $action, 'id' => $this->campaign_id, '_wpnonce' => wp_create_nonce('mo_broadcast_' . $this->campaign_id)];
        $_REQUEST = $_GET + $_POST;

        set_current_screen('dashboard');

        $location = null;
        add_filter('mailoptin_broadcast_page_redirect', $filter = function ($url) use (&$location) {
            $location = $url;
            throw new \RuntimeException('redirected');
        });

        try {
            Broadcast_Page::get_instance()->handle_actions();
        } catch (\RuntimeException $e) {
        }

        remove_filter('mailoptin_broadcast_page_redirect', $filter);

        return (string)$location;
    }

    public function test_saving_the_page_updates_the_customizer_settings()
    {
        $other_list = ListsRepository::create(['name' => 'Workshops']);

        $location = $this->post('save', [
            'subject'               => 'Bulbs, frost and your last harvest',
            'preheader'             => 'Three jobs before the frost',
            'name'                  => 'November planting notes',
            'connection_service'    => 'MailOptinConnect',
            'connection_email_list' => (string)$other_list,
        ]);

        $this->assertStringContainsString('mo_notice=saved', $location);
        $this->assertSame('Bulbs, frost and your last harvest', Broadcasts::subject($this->campaign_id));
        $this->assertSame('Three jobs before the frost', Broadcasts::get($this->campaign_id, 'email_campaign_preheader'));
        $this->assertSame((string)$other_list, Broadcasts::get($this->campaign_id, 'connection_email_list'));
        $this->assertSame('November planting notes', ER::get_email_campaign_name($this->campaign_id));
    }

    public function test_send_now_is_refused_until_the_checks_pass_then_sends()
    {
        $this->assertStringContainsString('mo_notice=blocked', $this->post('send_now'));
        $this->assertSame(0, $this->queued());

        $this->member('a@example.com');

        $this->assertStringContainsString('mo_notice=sending', $this->post('send_now'));
        $this->assertSame(1, $this->queued());

        // Once sent, the page can't change or send it again.
        $this->post('save', ['subject' => 'Changed']);
        $this->post('send_now');
        $this->assertSame('Hi {{subscriber.first_name|friend}}', Broadcasts::subject($this->campaign_id));
        $this->assertSame(1, $this->queued());
    }

    public function test_review_rejects_a_past_schedule_and_schedule_sets_it()
    {
        $this->member('a@example.com');

        $location = $this->post('review', ['when' => 'later', 'send_date' => '2001-01-01', 'send_time' => '09:00']);
        $this->assertStringNotContainsString('review=1', $location);

        $tomorrow = (new \DateTimeImmutable('tomorrow 09:30', wp_timezone()));
        $location = $this->post('review', ['when' => 'later', 'send_date' => $tomorrow->format('Y-m-d'), 'send_time' => '09:30']);
        $this->assertStringContainsString('review=1', $location);
        $this->assertStringContainsString('at=' . $tomorrow->getTimestamp(), $location);

        $this->assertStringContainsString('mo_notice=scheduled', $this->post('schedule', ['at' => (string)$tomorrow->getTimestamp()]));
        $this->assertSame($tomorrow->getTimestamp(), wp_next_scheduled(Broadcasts::CRON_HOOK, [$this->campaign_id]));

        $this->assertStringContainsString('mo_notice=cancelled', $this->post('cancel_schedule'));
        $this->assertFalse(wp_next_scheduled(Broadcasts::CRON_HOOK, [$this->campaign_id]));
    }

    public function test_page_renders_and_links_the_designer()
    {
        $_GET = $_REQUEST = ['page' => MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_SLUG, 'view' => Broadcast_Page::VIEW, 'id' => $this->campaign_id];

        $html = Broadcast_Page::html();

        $this->assertStringContainsString('value="Hi {{subscriber.first_name|friend}}"', $html);
        // "Design email" opens the email editor.
        $this->assertStringContainsString(esc_url(\MailOptin\Core\Admin\EmailEditor\EmailEditor::url($this->campaign_id)), $html);
        $this->assertStringContainsString('Before it goes', $html);

        $_GET = $_REQUEST = [];
    }

    public function test_page_counts_recipients_once_and_reads_the_campaign_row_once()
    {
        global $wpdb;

        $this->member('a@example.com');
        $this->member('b@example.com');

        // The review step shows the count too.
        $_GET = $_REQUEST = ['page' => MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_SLUG, 'view' => Broadcast_Page::VIEW, 'id' => $this->campaign_id, 'review' => 1, 'when' => 'now'];
        wp_cache_delete($this->campaign_id, ER::ROW_CACHE_GROUP);

        $counts = 0;
        $rows   = 0;
        $spy    = function ($query) use (&$counts, &$rows) {
            if (0 === strpos($query, 'SELECT COUNT(*) FROM ' . Subscribers::table())) $counts++;
            if (false !== strpos($query, 'FROM ' . ER::email_campaigns_table() . ' WHERE id =')) $rows++;

            return $query;
        };
        add_filter('query', $spy);

        $html = Broadcast_Page::html();

        remove_filter('query', $spy);
        $_GET = $_REQUEST = [];

        $this->assertStringContainsString('Before it goes', $html);
        $this->assertSame(1, $counts);
        $this->assertSame(1, $rows);

        // Outside the page, a count is fresh each time.
        $this->member('c@example.com');
        $this->assertSame(3, Broadcasts::recipients_count($this->campaign_id));
    }

    public function test_campaign_row_lookups_see_changes_made_through_the_repository()
    {
        $this->assertSame('November notes', ER::get_email_campaign_name($this->campaign_id));
        $this->assertSame('Lucid', ER::get_template_class($this->campaign_id));

        ER::update_campaign_name('December notes', $this->campaign_id);
        \MailOptin\Core\EmailBlocks\Templates::set_for_email($this->campaign_id, 'Folio');

        $this->assertSame('December notes', ER::get_email_campaign_name($this->campaign_id));
        $this->assertSame('Folio', ER::get_template_class($this->campaign_id));
        $this->assertSame(ER::NEWSLETTER, ER::get_email_campaign_type($this->campaign_id));

        ER::delete_campaign_by_id($this->campaign_id);
        $this->assertNull(ER::get_email_campaign_name($this->campaign_id));
    }

    public function test_sending_any_other_way_clears_the_schedule()
    {
        $this->member('a@example.com');

        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);

        // As the customizer's Send button, the old send link and Resend do.
        \MailOptin\Core\EmailCampaigns\Newsletter\Newsletter::get_instance()->dispatch($this->campaign_id);

        $this->assertNull(Broadcasts::scheduled_at($this->campaign_id));
        $this->assertFalse(wp_next_scheduled(Broadcasts::CRON_HOOK, [$this->campaign_id]));

        Broadcasts::get_instance()->run_scheduled($this->campaign_id);
        $this->assertSame(1, $this->queued());
    }

    public function test_a_send_already_in_progress_is_not_repeated()
    {
        global $wpdb;

        $this->member('a@example.com');

        $wpdb->insert($wpdb->options, ['option_name' => 'mo_broadcast_sending_' . $this->campaign_id, 'option_value' => (string)time(), 'autoload' => 'no']);

        $this->assertFalse(Broadcasts::send($this->campaign_id)['success']);
        $this->assertSame(0, $this->queued());

        // A claim left by a request that died is taken over.
        $wpdb->update($wpdb->options, ['option_value' => (string)(time() - HOUR_IN_SECONDS)], ['option_name' => 'mo_broadcast_sending_' . $this->campaign_id]);
        $this->assertTrue(Broadcasts::send($this->campaign_id)['success']);
        $this->assertSame(1, $this->queued());

        // Sent: a second send, as from a double click, is refused.
        $this->assertFalse(Broadcasts::send($this->campaign_id)['success']);
        $this->assertSame(1, $this->queued());
    }

    public function test_two_scheduled_runs_at_once_send_once_and_report_no_error()
    {
        global $wpdb;

        $this->member('a@example.com');
        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);
        EmailCampaignMeta::update_meta_data($this->campaign_id, Broadcasts::SCHEDULE_META, gmdate('Y-m-d H:i:s', time() - 60));

        // The other run is still sending.
        $claim = ['option_name' => 'mo_broadcast_sending_' . $this->campaign_id];
        $wpdb->insert($wpdb->options, $claim + ['option_value' => (string)time(), 'autoload' => 'no']);
        Broadcasts::get_instance()->run_scheduled($this->campaign_id);
        $this->assertEmpty(EmailCampaignMeta::get_meta_data($this->campaign_id, Broadcasts::ERROR_META));
        $wpdb->delete($wpdb->options, $claim);

        // The other run finishes after this one read the schedule, which this one keeps in its cache.
        $sent = false;
        add_filter('pre_option_blogname', function ($pre) use (&$sent) {
            if ( ! $sent) {
                $sent  = true;
                $cache = wp_cache_get($this->campaign_id, 'email_campaign_meta');
                $this->assertArrayHasKey(Broadcasts::SCHEDULE_META, $cache);
                $this->assertTrue(Broadcasts::send($this->campaign_id)['success']);
                wp_cache_set($this->campaign_id, $cache, 'email_campaign_meta');
            }

            return $pre;
        });
        Broadcasts::get_instance()->run_scheduled($this->campaign_id);

        $this->assertTrue($sent);
        $this->assertEmpty(EmailCampaignMeta::get_meta_data($this->campaign_id, Broadcasts::ERROR_META));
        $this->assertSame(1, (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->prefix . \MailOptin\Core\Core::campaign_log_table_name . ' WHERE email_campaign_id = %d', $this->campaign_id)));
    }

    public function test_saving_without_the_list_field_keeps_the_list()
    {
        $this->post('save', ['subject' => 'Kept list', 'connection_service' => 'MailOptinConnect']);

        $this->assertSame((string)$this->list_id, Broadcasts::get($this->campaign_id, 'connection_email_list'));

        // An empty list on a connection with lists is never "no list needed".
        Broadcasts::save($this->campaign_id, ['connection_email_list' => '']);
        $this->member('a@example.com');
        $this->assertFalse(Broadcasts::can_send($this->campaign_id));
    }

    public function test_scheduled_send_is_checked_again_when_it_fires()
    {
        $this->member('a@example.com');

        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);
        EmailCampaignMeta::update_meta_data($this->campaign_id, Broadcasts::SCHEDULE_META, gmdate('Y-m-d H:i:s', time() - 60));
        Broadcasts::save($this->campaign_id, ['email_campaign_title' => '']);

        Broadcasts::get_instance()->run_scheduled($this->campaign_id);

        $this->assertSame(0, $this->queued());
        $this->assertNotEmpty(EmailCampaignMeta::get_meta_data($this->campaign_id, Broadcasts::ERROR_META));
        $this->assertSame(Broadcasts::STATUS_DRAFT, Broadcasts::status($this->campaign_id)['status']);
    }

    public function test_an_event_from_before_a_reschedule_does_not_send_early()
    {
        $this->member('a@example.com');

        Broadcasts::schedule($this->campaign_id, time() + DAY_IN_SECONDS);

        Broadcasts::get_instance()->run_scheduled($this->campaign_id);

        $this->assertSame(0, $this->queued());
        $this->assertNotNull(Broadcasts::scheduled_at($this->campaign_id));
    }

    public function test_resend_from_the_campaign_log_clears_the_schedule()
    {
        $this->member('a@example.com');

        Broadcasts::schedule($this->campaign_id, time() + HOUR_IN_SECONDS);

        $newsletter = \MailOptin\Core\EmailCampaigns\Newsletter\Newsletter::get_instance();
        $log_id     = $newsletter->save_campaign_log($this->campaign_id, 'Hi', '<p>Hi</p>');

        // Resend goes straight to deliver(), as Campaign_Log_List's resend does via send_campaign().
        $deliver = new \ReflectionMethod($newsletter, 'deliver');
        $deliver->setAccessible(true);
        $deliver->invoke($newsletter, $this->campaign_id, $log_id);

        $this->assertNull(Broadcasts::scheduled_at($this->campaign_id));
        $this->assertFalse(wp_next_scheduled(Broadcasts::CRON_HOOK, [$this->campaign_id]));
    }

    public function test_deleting_its_log_keeps_a_sent_broadcast_sent()
    {
        global $wpdb;

        $this->member('a@example.com');
        $this->assertTrue(Broadcasts::send($this->campaign_id)['success']);

        $wpdb->delete($wpdb->prefix . \MailOptin\Core\Core::campaign_log_table_name, ['email_campaign_id' => $this->campaign_id]);

        $this->assertSame(Broadcasts::STATUS_SENT, Broadcasts::status($this->campaign_id)['status']);
        $this->assertFalse(Broadcasts::send($this->campaign_id)['success']);
        $this->assertSame(1, $this->queued());
    }

    public function test_segments_and_tags_used_only_by_sent_broadcasts_can_be_deleted()
    {
        $tag     = \MailOptin\Core\Repositories\TagsRepository::create('vip');
        $segment = \MailOptin\Core\Repositories\SegmentsRepository::create('VIP', ['tag_ids' => [$tag]]);
        $other   = \MailOptin\Core\Repositories\TagsRepository::create('churned');

        Broadcasts::save($this->campaign_id, [\MailOptin\Core\Repositories\SegmentsRepository::SEGMENT_SETTING => (string)$segment, \MailOptin\Core\Repositories\SegmentsRepository::EXCLUDE_TAGS_SETTING => (string)$other]);
        $this->assertNotEmpty(\MailOptin\Core\Repositories\SegmentsRepository::used_by($segment));
        $this->assertNotEmpty(\MailOptin\Core\Repositories\SegmentsRepository::excluded_by($other));

        EmailCampaignMeta::update_meta_data($this->campaign_id, 'newsletter_date_sent', current_time('mysql'));

        $this->assertSame([], \MailOptin\Core\Repositories\SegmentsRepository::used_by($segment));
        $this->assertSame([], \MailOptin\Core\Repositories\SegmentsRepository::excluded_by($other));
    }

    public function test_the_old_send_link_goes_through_the_review()
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->member('a@example.com');

        $_GET = $_REQUEST = ['action' => 'mailoptin_send_newsletter', 'id' => $this->campaign_id, '_wpnonce' => wp_create_nonce('mailoptin-send-newsletter')];
        set_current_screen('dashboard');

        $location = null;
        add_filter('wp_redirect', $filter = function ($url) use (&$location) {
            $location = $url;
            throw new \RuntimeException('redirected');
        });

        try {
            \MailOptin\Core\EmailCampaigns\Newsletter\Newsletter::get_instance()->newsletter_sending_handler();
        } catch (\RuntimeException $e) {
        }

        remove_filter('wp_redirect', $filter);

        $this->assertStringContainsString('view=broadcast', (string)$location);
        $this->assertStringContainsString('review=1', (string)$location);
        $this->assertSame(0, $this->queued(), 'Nothing is sent until the review is confirmed.');
    }

    public function test_connections_without_lists_do_not_need_one()
    {
        // WooCommerce, MemberPress, LearnDash and the like are built on the WordPress users connection.
        if ( ! class_exists('\MailOptin\RegisteredUsersConnect\Connect')) {
            eval('namespace MailOptin\RegisteredUsersConnect; class Connect {}');
        }
        if ( ! class_exists('\MailOptin\FakeShopConnect\Connect')) {
            eval('namespace MailOptin\FakeShopConnect; class Connect extends \MailOptin\RegisteredUsersConnect\Connect {}');
        }

        $this->assertFalse(Broadcasts::connection_has_lists('FakeShopConnect'));
        $this->assertFalse(Broadcasts::connection_has_lists('RegisteredUsersConnect'));
        $this->assertFalse(Broadcasts::connection_has_lists('LeadBankConnect'));
        $this->assertTrue(Broadcasts::connection_has_lists('MailOptinConnect'));
        $this->assertTrue(Broadcasts::connection_has_lists('MailChimpConnect'), 'A connection that isn\'t loaded still needs a list.');

        $who = function () {
            return wp_list_pluck(wp_list_filter(Broadcasts::checks($this->campaign_id), ['label' => __('Who it goes to', 'mailoptin')]), 'ok');
        };

        Broadcasts::save($this->campaign_id, ['connection_service' => 'FakeShopConnect', 'connection_email_list' => '']);
        $this->assertSame([true], array_values($who()));
        $this->assertTrue(Broadcasts::can_send($this->campaign_id));

        // A connection with lists still needs one chosen.
        Broadcasts::save($this->campaign_id, ['connection_service' => 'MailChimpConnect', 'connection_email_list' => '']);
        $this->assertSame([false], array_values($who()));
        $this->assertFalse(Broadcasts::can_send($this->campaign_id));
    }
}
