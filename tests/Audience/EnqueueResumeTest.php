<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Core;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\EmailCampaigns\Newsletter\Broadcasts;
use MailOptin\Core\Repositories\AbstractCampaignLogMeta;
use MailOptin\Core\Repositories\CampaignActivityRepository as Activity;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SendQueueRepository as Queue;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use MailOptin\Core\SendQueue\QueueRunner;
use MailOptin\MailOptinConnect\Connect as BuiltInConnect;
use WP_UnitTestCase;

/**
 * Queueing a broadcast is time-bounded: it carries on in the background and resumes where it stopped.
 */
class EnqueueResumeTest extends WP_UnitTestCase
{
    protected $list_id;
    protected $campaign;
    protected $members = [];

    public function set_up()
    {
        parent::set_up();

        foreach ([17, 20, 21, 22] as $version) DBUpdates::get_instance()->{'update_routine_' . $version}();
        update_option('mo_db_ver', DBUpdates::DB_VER);
        DBUpdates::get_instance()->update_routine_7();
        \MailOptin\Core\Base::get_instance()->register_metadata_table();
        Activity::flush_cache();
        if (is_null(\MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process)) {
            \MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process = new \MailOptin\Core\AsyncHandler\BGProcess();
        }
        add_filter('pre_http_request', function () {
            return ['response' => ['code' => 200], 'body' => ''];
        });

        $this->list_id = ListsRepository::create(['name' => 'Newsletter']);

        $this->members = [];
        foreach (['ana', 'ben', 'cai', 'dee', 'eli'] as $name) {
            $id = Subscribers::create(['email' => "$name@example.org", 'status' => Subscribers::STATUS_SUBSCRIBED]);
            Subscribers::set_membership($id, $this->list_id, Subscribers::STATUS_SUBSCRIBED);
            $this->members[] = $id;
        }

        $this->campaign = ER::add_email_campaign('Notes', ER::NEWSLETTER, 'Lucid');
        Broadcasts::save($this->campaign, ['connection_service' => 'MailOptinConnect', 'connection_email_list' => (string)$this->list_id]);

        // Two recipients a batch and one batch a request, so a five-person list takes three requests.
        add_filter('mo_audience_enqueue_batch_size', function () {
            return 2;
        });
        add_filter('mo_audience_enqueue_time_budget', '__return_zero');
    }

    public function tear_down()
    {
        wp_clear_scheduled_hook(BuiltInConnect::ENQUEUE_CRON_HOOK);
        wp_clear_scheduled_hook(QueueRunner::CRON_HOOK);

        parent::tear_down();
    }

    protected function log()
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . Core::campaign_log_table_name, ['email_campaign_id' => $this->campaign, 'title' => 'Notes', 'content_html' => '<p>Hi</p>', 'content_text' => 'Hi', 'status' => 'draft']);

        return (int)$wpdb->insert_id;
    }

    protected function queued($log)
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT recipient_id FROM ' . Queue::table() . ' WHERE campaign_log_id = %d ORDER BY recipient_id', $log)));
    }

    protected function send($log)
    {
        return BuiltInConnect::get_instance()->send_newsletter($this->campaign, $log, 'Notes', '<p>Hi</p>', 'Hi');
    }

    public function test_queueing_stops_at_the_time_budget_and_carries_on_in_the_background()
    {
        $log = $this->log();

        $result = $this->send($log);

        // Accepted, not failed, but only the first batch is queued and nothing sends yet.
        $this->assertTrue($result['success']);
        $this->assertSame(QueueRunner::LOG_STATUS_SENDING, $result['status']);
        $this->assertSame(array_slice($this->members, 0, 2), $this->queued($log));
        $this->assertEmpty(AbstractCampaignLogMeta::get_campaignlog_meta($log, BuiltInConnect::ENQUEUED_META));
        $this->assertSame($this->members[1], (int)AbstractCampaignLogMeta::get_campaignlog_meta($log, BuiltInConnect::ENQUEUE_AFTER_META));
        $this->assertFalse(QueueRunner::get_instance()->is_sending($log));
        $this->assertSame('draft', \MailOptin\Core\Logging\CampaignLogRepository::instance()->getById($log)->status);
        $this->assertNotFalse(wp_next_scheduled(BuiltInConnect::ENQUEUE_CRON_HOOK, [$log, $this->campaign]), 'A cron event backs up the background request.');

        // The background request (or the cron event) picks it up.
        do_action('mailoptin_async_handler_job', BuiltInConnect::ENQUEUE_ASYNC_ACTION, ['campaign_log_id' => $log, 'email_campaign_id' => $this->campaign]);
        $this->assertSame(array_slice($this->members, 0, 4), $this->queued($log));
        $this->assertFalse(QueueRunner::get_instance()->is_sending($log));

        do_action(BuiltInConnect::ENQUEUE_CRON_HOOK, $log, $this->campaign);

        // Everyone once, and sending starts only now.
        $this->assertSame($this->members, $this->queued($log));
        $this->assertEquals(1, AbstractCampaignLogMeta::get_campaignlog_meta($log, BuiltInConnect::ENQUEUED_META));
        $this->assertSame('', (string)AbstractCampaignLogMeta::get_campaignlog_meta($log, BuiltInConnect::ENQUEUE_AFTER_META));
        $this->assertTrue(QueueRunner::get_instance()->is_sending($log));
        $this->assertFalse(wp_next_scheduled(BuiltInConnect::ENQUEUE_CRON_HOOK, [$log, $this->campaign]));

        // A late continuation does nothing.
        do_action(BuiltInConnect::ENQUEUE_CRON_HOOK, $log, $this->campaign);
        $this->assertSame($this->members, $this->queued($log));
    }

    public function test_a_retry_after_queueing_died_resumes_without_duplicates_or_gaps()
    {
        $log = $this->log();
        remove_all_filters('mo_audience_enqueue_time_budget');

        // The request dies while writing the second batch.
        $inserts = 0;
        $die     = function ($query) use (&$inserts) {
            if (0 === strpos(ltrim($query), 'INSERT IGNORE INTO ' . Queue::table()) && 2 === ++$inserts) {
                throw new \RuntimeException('Request timed out');
            }

            return $query;
        };
        add_filter('query', $die);

        try {
            $this->send($log);
            $this->fail('The request should have died.');
        } catch (\RuntimeException $e) {
        }

        remove_filter('query', $die);
        $this->assertSame(array_slice($this->members, 0, 2), $this->queued($log));
        $this->assertFalse(QueueRunner::get_instance()->is_sending($log));

        // Resend reads on from the last saved batch, not from the start of the list.
        $reads = [];
        $spy   = function ($query) use (&$reads) {
            if (preg_match('/AND subscriber_id > (\d+) ORDER BY subscriber_id LIMIT 1 OFFSET/', $query, $m)) $reads[] = (int)$m[1];

            return $query;
        };
        add_filter('query', $spy);

        $result = $this->send($log);

        remove_filter('query', $spy);
        $this->assertTrue($result['success']);
        $this->assertSame([$this->members[1], $this->members[3]], $reads);
        $this->assertSame($this->members, $this->queued($log));
        $this->assertSame(5, array_sum(Queue::counts($log)));
        $this->assertTrue(QueueRunner::get_instance()->is_sending($log));
    }

    public function test_a_continuation_waits_while_another_request_is_queueing()
    {
        $log = $this->log();
        $this->send($log);
        wp_clear_scheduled_hook(BuiltInConnect::ENQUEUE_CRON_HOOK);

        add_option('mo_audience_enqueue_lock_' . $log, time(), '', 'no');

        do_action(BuiltInConnect::ENQUEUE_CRON_HOOK, $log, $this->campaign);

        $this->assertSame(array_slice($this->members, 0, 2), $this->queued($log));
        $this->assertNotFalse(wp_next_scheduled(BuiltInConnect::ENQUEUE_CRON_HOOK, [$log, $this->campaign]), 'It checks back in case that request died.');

        // A lock left by a request that died long ago doesn't hold it up.
        update_option('mo_audience_enqueue_lock_' . $log, time() - HOUR_IN_SECONDS);
        remove_all_filters('mo_audience_enqueue_time_budget');
        do_action(BuiltInConnect::ENQUEUE_CRON_HOOK, $log, $this->campaign);

        $this->assertSame($this->members, $this->queued($log));
        $this->assertFalse(get_option('mo_audience_enqueue_lock_' . $log));
    }

    public function test_a_continuation_for_a_log_that_never_started_queueing_does_nothing()
    {
        $log = $this->log();

        do_action(BuiltInConnect::ENQUEUE_CRON_HOOK, $log, $this->campaign);

        $this->assertSame([], $this->queued($log));
    }
    public function test_windowed_batches_match_the_whole_list_for_every_engagement_condition()
    {
        global $wpdb;

        // Opens and clicks filters are Pro and Agency's: without them they match nobody.
        add_filter('mailoptin_pro_features_available', '__return_true');

        // Twelve members more, so windows of five split the list several ways.
        foreach (range(1, 12) as $n) {
            $id = Subscribers::create(['email' => "m$n@example.org", 'status' => Subscribers::STATUS_SUBSCRIBED]);
            Subscribers::set_membership($id, $this->list_id, Subscribers::STATUS_SUBSCRIBED);
            $this->members[] = $id;
        }

        // Someone not on the list who was sent everything and never engaged must never appear.
        $outsider = Subscribers::create(['email' => 'outsider@example.org', 'status' => Subscribers::STATUS_SUBSCRIBED]);

        $logs = [];
        for ($i = 0; $i < 6; $i++) {
            $wpdb->insert($wpdb->prefix . Core::campaign_log_table_name, ['email_campaign_id' => 1, 'title' => "C$i", 'content_html' => 'x', 'content_text' => 'x', 'status' => 'processed']);
            $logs[] = $log = (int)$wpdb->insert_id;
            Activity::mark_tracked($log, Activity::METRIC_OPEN_TRACKED);
            Activity::mark_tracked($log, Activity::METRIC_CLICK_TRACKED);

            foreach (array_merge($this->members, [$outsider]) as $k => $sid) {
                // The first two members miss the last campaign; the rest get everything.
                if ($k < 2 && 5 === $i) continue;
                Queue::enqueue($log, 1, [['email' => $wpdb->get_var($wpdb->prepare('SELECT email FROM ' . Subscribers::table() . ' WHERE id = %d', $sid)), 'recipient_type' => 'subscriber', 'recipient_id' => $sid]]);

                if ($sid !== $outsider && 0 === ($k + $i) % 3) Activity::record_open($log, $sid);
                if ($sid !== $outsider && 0 === ($k + $i) % 7) Activity::record_click($log, $sid, Activity::get_link(Activity::link_id($log, 'https://x.example')));
            }
        }

        // Older sends, and members 10 and up never engaged.
        $wpdb->query('UPDATE ' . Queue::table() . " SET status = 'sent', sent_at = '" . gmdate('Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS) . "' WHERE campaign_log_id = {$logs[0]}");
        $wpdb->query('UPDATE ' . Queue::table() . " SET status = 'sent', sent_at = '" . gmdate('Y-m-d H:i:s') . "' WHERE campaign_log_id <> {$logs[0]}");
        $wpdb->query('DELETE FROM ' . Activity::table() . ' WHERE subscriber_id >= ' . (int)$this->members[10]);

        $checked = 0;
        foreach (array_keys(Activity::engagement_options()) as $what) {
            foreach ([0, $logs[2]] as $campaign) {
                foreach ([0, 30] as $days) {
                    $filters = ['engagement' => [['what' => $what, 'campaign' => $campaign, 'days' => $days]]];
                    $whole   = array_map('intval', wp_list_pluck(Subscribers::get_list_recipients($this->list_id, 0, 1000, $filters), 'id'));

                    $windowed = [];
                    $after    = 0;
                    $batches  = 0;
                    do {
                        list($rows, $after) = Subscribers::get_list_recipients_window($this->list_id, $after, 5, $filters);
                        $windowed = array_merge($windowed, array_map('intval', wp_list_pluck($rows, 'id')));
                        $batches++;
                    } while (null !== $after);

                    $label = "$what, campaign $campaign, $days days";
                    $this->assertSame($whole, $windowed, $label);
                    $this->assertSame(4, $batches, $label);
                    $this->assertNotContains($outsider, $windowed, $label);
                    if ($whole) $checked++;
                }
            }
        }

        // Most of the conditions match someone, so the comparison means something.
        $this->assertGreaterThanOrEqual(12, $checked);
    }
}
