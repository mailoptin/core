<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Audience\Tracking;
use MailOptin\Core\Core;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\Repositories\AbstractCampaignLogMeta;
use MailOptin\Core\Repositories\CampaignActivityRepository as Activity;
use MailOptin\Core\Repositories\SendQueueRepository as Queue;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use WP_UnitTestCase;

/**
 * Sent campaigns are listed from the campaign totals, and old sends are pruned without changing
 * the engagement filters or the totals.
 */
class QueuePruningTest extends WP_UnitTestCase
{
    protected $people = [];

    public function set_up()
    {
        parent::set_up();

        foreach ([17, 20, 21, 22] as $version) DBUpdates::get_instance()->{'update_routine_' . $version}();
        update_option('mo_db_ver', DBUpdates::DB_VER);
        DBUpdates::get_instance()->update_routine_7();
        \MailOptin\Core\Base::get_instance()->register_metadata_table();
        Activity::flush_cache();

        $this->people = [];
        foreach (['ana', 'ben', 'cai'] as $name) {
            $this->people[$name] = Subscribers::create(['email' => "$name@example.org", 'status' => Subscribers::STATUS_SUBSCRIBED]);
        }
    }

    protected function log($title)
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . Core::campaign_log_table_name, ['email_campaign_id' => 1, 'title' => $title, 'content_html' => 'x', 'content_text' => 'x', 'status' => 'processed']);

        return (int)$wpdb->insert_id;
    }

    /**
     * Rows for $log, sent $days_ago, one per person; $type 'subscriber' or another recipient type.
     */
    protected function sent($log, $days_ago, $status = 'sent', $type = 'subscriber')
    {
        global $wpdb;

        foreach ($this->people as $name => $id) {
            Queue::enqueue($log, 1, [['email' => "$name@example.org", 'recipient_type' => $type, 'recipient_id' => $id]]);
        }

        $at = gmdate('Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare('UPDATE ' . Queue::table() . ' SET status = %s, sent_at = %s, next_attempt_at = %s WHERE campaign_log_id = %d', $status, 'sent' === $status ? $at : null, $at, $log));
    }

    protected function rows($log)
    {
        global $wpdb;

        return (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Queue::table() . ' WHERE campaign_log_id = %d', $log));
    }

    /**
     * What sent_campaigns() returned before: grouping the send queue.
     */
    protected function sent_campaigns_from_the_queue($limit)
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT q.campaign_log_id AS id, l.title, MIN(q.sent_at) AS first_sent FROM ' . Queue::table() . " q INNER JOIN {$wpdb->prefix}mo_campaign_log l ON l.id = q.campaign_log_id
            WHERE q.recipient_type = 'subscriber' AND q.status = 'sent'
            AND q.campaign_log_id IN (SELECT t.campaign_log_id FROM " . Activity::stats_table() . " t WHERE t.metric IN ('open_tracked', 'click_tracked'))
            GROUP BY q.campaign_log_id, l.title ORDER BY first_sent DESC LIMIT %d",
            $limit
        ), 'ARRAY_A');

        return wp_list_pluck($rows, 'title', 'id');
    }

    public function test_sent_campaigns_match_the_queue_and_are_read_once_per_request()
    {
        $old     = $this->log('Old tracked');
        $new     = $this->log('New tracked');
        $mid     = $this->log('Middle, clicks only');
        $plain   = $this->log('Not tracked');
        $contact = $this->log('Customers only');

        $this->sent($old, 40);
        $this->sent($new, 2);
        $this->sent($mid, 10);
        $this->sent($plain, 5);
        $this->sent($contact, 3, 'sent', 'woo');

        foreach ([$old, $new, $contact] as $log) Activity::mark_tracked($log, Activity::METRIC_OPEN_TRACKED);
        Activity::mark_tracked($mid, Activity::METRIC_CLICK_TRACKED);

        DBUpdates::get_instance()->update_routine_29();
        // Safe to run again.
        DBUpdates::get_instance()->update_routine_29();
        Activity::flush_cache();

        $expected = $this->sent_campaigns_from_the_queue(50);
        $this->assertSame([$new => 'New tracked', $mid => 'Middle, clicks only', $old => 'Old tracked'], $expected);
        $this->assertSame($expected, Activity::sent_campaigns());
        $this->assertSame(array_slice($expected, 0, 2, true), Activity::sent_campaigns(2));

        $queries = 0;
        $count   = function ($query) use (&$queries) {
            $queries++;

            return $query;
        };
        add_filter('query', $count);
        Activity::sent_campaigns();
        Activity::sent_campaigns(2);
        remove_filter('query', $count);

        $this->assertSame(0, $queries);
    }

    public function test_sending_records_the_first_send_and_keeps_the_earliest()
    {
        global $wpdb;

        $log = $this->log('Weekly');
        Activity::mark_tracked($log, Activity::METRIC_OPEN_TRACKED);
        $this->assertSame([], Activity::sent_campaigns());

        // The renderer notes the send as it goes out.
        (new \MailOptin\Core\Audience\CampaignRenderer())->log_sent(['recipient_type' => 'subscriber', 'recipient_id' => $this->people['ana']], $log);

        $this->assertSame([$log => 'Weekly'], Activity::sent_campaigns());

        $first = (int)$wpdb->get_var($wpdb->prepare('SELECT value FROM ' . Activity::stats_table() . ' WHERE campaign_log_id = %d AND metric = %s', $log, Activity::METRIC_FIRST_SENT));
        $this->assertEqualsWithDelta(time(), $first, 5);

        // A backfill from older queue rows moves it earlier, never later.
        $this->sent($log, 3);
        DBUpdates::get_instance()->update_routine_29();
        $backfilled = (int)$wpdb->get_var($wpdb->prepare('SELECT value FROM ' . Activity::stats_table() . ' WHERE campaign_log_id = %d AND metric = %s', $log, Activity::METRIC_FIRST_SENT));
        $this->assertEqualsWithDelta(time() - 3 * DAY_IN_SECONDS, $backfilled, 5);
    }

    public function test_pruning_keeps_what_engagement_filters_read_and_the_totals()
    {
        $kept    = $this->log('Tracked, activity kept');
        $pruned  = $this->log('Tracked, activity pruned');
        $plain   = $this->log('Not tracked');
        $welcome = $this->log('Welcome');
        $recent  = $this->log('Recent, not tracked');
        $skipped = $this->log('Skipped');

        $this->sent($kept, 400);
        $this->sent($pruned, 400);
        $this->sent($plain, 400);
        $this->sent($welcome, 400);
        $this->sent($recent, 10);
        $this->sent($skipped, 400, 'skipped');

        foreach ([$kept, $pruned, $welcome] as $log) Activity::mark_tracked($log, Activity::METRIC_OPEN_TRACKED);
        AbstractCampaignLogMeta::add_campaignlog_meta($welcome, 'mo_welcome_list_id', 1);
        global $wpdb;
        $wpdb->insert(Activity::stats_table(), ['campaign_log_id' => $pruned, 'metric' => Activity::METRIC_PRUNED, 'value' => 1]);
        Activity::record_open($kept, $this->people['ana']);

        $filters = ['not_opened ever' => ['what' => 'not_opened', 'campaign' => 0, 'days' => 0], 'never engaged' => ['what' => 'never_engaged', 'campaign' => 0, 'days' => 0], 'not_opened kept' => ['what' => 'not_opened', 'campaign' => $kept, 'days' => 0]];
        $before  = [];
        foreach ($filters as $name => $condition) {
            $before[$name] = $wpdb->get_col('SELECT s.id FROM ' . Subscribers::table() . ' s WHERE ' . Activity::condition_sql($condition) . ' ORDER BY s.id');
        }
        $counts = [];
        foreach ([$kept, $pruned, $plain, $welcome, $recent, $skipped] as $log) $counts[$log] = Queue::counts($log);

        $deleted = Queue::prune_finished(gmdate('Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS), 10, 2);

        $this->assertSame(12, $deleted);
        $this->assertSame(3, $this->rows($kept), 'Sends the filters still read are kept.');
        $this->assertSame(0, $this->rows($pruned));
        $this->assertSame(0, $this->rows($plain));
        $this->assertSame(0, $this->rows($welcome));
        $this->assertSame(3, $this->rows($recent));
        $this->assertSame(0, $this->rows($skipped));

        foreach ($filters as $name => $condition) {
            $this->assertSame($before[$name], $wpdb->get_col('SELECT s.id FROM ' . Subscribers::table() . ' s WHERE ' . Activity::condition_sql($condition) . ' ORDER BY s.id'), $name);
        }
        $this->assertNotEmpty($before['not_opened kept']);

        foreach ($counts as $log => $expected) {
            $this->assertSame($expected, Queue::counts($log), "Totals of log $log");
        }

        // Nothing left to prune.
        $this->assertSame(0, Queue::prune_finished(gmdate('Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS)));
    }

    public function test_the_daily_prune_removes_old_sent_events_and_queue_rows()
    {
        global $wpdb;

        $log = $this->log('Old');
        $this->sent($log, 400);
        Activity::mark_tracked($log, Activity::METRIC_OPEN_TRACKED);
        Activity::record_open($log, $this->people['ben']);
        $wpdb->query($wpdb->prepare('UPDATE ' . Activity::table() . ' SET first_at = %s, last_at = %s', gmdate('Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS), gmdate('Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS)));

        Subscribers::log_event($this->people['ana'], Subscribers::EVENT_SENT, [], $log);
        Subscribers::log_event($this->people['ben'], Subscribers::EVENT_SENT, [], $log);
        $wpdb->query($wpdb->prepare('UPDATE ' . Subscribers::events_table() . ' SET created_at = %s WHERE type = %s', gmdate('Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS), Subscribers::EVENT_SENT));
        Subscribers::log_event($this->people['cai'], Subscribers::EVENT_SENT, [], $log);
        Subscribers::log_event($this->people['cai'], Subscribers::EVENT_UNSUBSCRIBED);
        $wpdb->query($wpdb->prepare('UPDATE ' . Subscribers::events_table() . ' SET created_at = %s WHERE type = %s', gmdate('Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS), Subscribers::EVENT_UNSUBSCRIBED));

        Tracking::get_instance()->prune();

        // The campaign's activity went, so its sends did too; its totals stay.
        $this->assertTrue(Activity::is_pruned($log));
        $this->assertSame(0, $this->rows($log));
        $this->assertSame(3, Queue::counts($log)['sent']);
        $this->assertSame(['cai'], array_keys(array_intersect($this->people, $wpdb->get_col($wpdb->prepare('SELECT subscriber_id FROM ' . Subscribers::events_table() . ' WHERE type = %s', Subscribers::EVENT_SENT)))));
        $this->assertSame('1', $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Subscribers::events_table() . ' WHERE type = %s', Subscribers::EVENT_UNSUBSCRIBED)), 'Only sent events are pruned.');
    }

    public function test_nothing_is_pruned_when_activity_is_kept_forever()
    {
        $log = $this->log('Old');
        $this->sent($log, 4000);

        update_option(MAILOPTIN_SETTINGS_DB_OPTION_NAME, [Tracking::RETENTION_SETTING => '0']);

        Tracking::get_instance()->prune();

        $this->assertSame(3, $this->rows($log));
    }
}
