<?php

namespace MailOptin\Tests\Core\EmailCampaigns;

use DateTimeImmutable;
use DateTimeZone;
use MailOptin\Core\Admin\SettingsPage\Digest_Send_Page;
use MailOptin\Core\Admin\SettingsPage\Email_Campaign_List;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\EmailCampaigns\PostsEmailDigest\PostsEmailDigest;
use MailOptin\Core\Repositories\EmailCampaignMeta;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SendQueueRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use WP_UnitTestCase;

/**
 * Sending a Posts Digest by hand, and how that fits with its schedule.
 */
class DigestSendNowTest extends WP_UnitTestCase
{
    protected $list_id;
    protected $campaign_id;

    /** @var PostsEmailDigest */
    protected $digest;

    public function set_up()
    {
        parent::set_up();

        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM')) define('MAILOPTIN_DETACH_LIBSODIUM', true);
        add_filter('mailoptin_enable_post_email_digest', '__return_true');

        foreach ([17, 20, 21, 22] as $version) DBUpdates::get_instance()->{'update_routine_' . $version}();
        update_option('mo_db_ver', DBUpdates::DB_VER);
        DBUpdates::get_instance()->update_routine_7();
        \MailOptin\Core\Base::get_instance()->register_metadata_table();
        if (is_null(\MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process)) {
            \MailOptin\Core\AsyncHandler\AsyncHandler::get_instance()->bg_process = new \MailOptin\Core\AsyncHandler\BGProcess();
        }
        add_filter('pre_http_request', function () {
            return ['response' => ['code' => 200], 'body' => ''];
        });

        update_option('timezone_string', 'Europe/London');
        update_option('start_of_week', 1);
        update_option(MAILOPTIN_SETTINGS_DB_OPTION_NAME, ['from_name' => 'Acme Garden Supply', 'from_email' => 'hello@acmegarden.co']);

        $this->list_id     = ListsRepository::create(['name' => 'Newsletter']);
        $this->campaign_id = ER::add_email_campaign('Weekly roundup', ER::POSTS_EMAIL_DIGEST, 'Lucid');
        $this->digest      = PostsEmailDigest::get_instance();

        ER::update_settings_by_id($this->campaign_id, [
            'activate_email_campaign' => true,
            'email_campaign_subject'  => 'This week in the garden',
            'connection_service'      => 'MailOptinConnect',
            'connection_email_list'   => (string)$this->list_id,
            'custom_post_type'        => 'post',
            'item_number'             => 5,
            'schedule_interval'       => 'every_week',
            'schedule_day'            => 1,
            'schedule_time'           => 9,
        ]);

        // The last digest went out on Monday 3 November 2026, 9:00.
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', '2026-11-03 09:00:00');

        foreach (['maya@example.org', 'tom@example.org'] as $email) {
            $id = Subscribers::create(['email' => $email, 'status' => Subscribers::STATUS_SUBSCRIBED]);
            Subscribers::set_membership($id, $this->list_id, Subscribers::STATUS_SUBSCRIBED);
        }

        // Friday 7 November 2026, 15:00.
        $this->clock(self::site_time('2026-11-07 15:00'));
    }

    /**
     * A connection whose sends always fail, as a revoked API key would.
     */
    protected function failing_connection()
    {
        if ( ! class_exists('MailOptin\\DigestFailingConnect\\Connect')) {
            eval('namespace MailOptin\\DigestFailingConnect; class Connect {
                public static function get_instance() { return new self(); }
                public function replace_placeholder_tags($content, $type = "html") { return $content; }
                public function send_newsletter() { return ["success" => false, "message" => "Bad API key"]; }
            }');
        }

        ER::update_settings_by_id($this->campaign_id, ['connection_service' => 'DigestFailingConnect']);
    }

    public function tear_down()
    {
        $this->clock(null);
        \MailOptin\Core\Repositories\CampaignSettingsRepository::delete_all(\MailOptin\Core\Repositories\CampaignSettingsRepository::TYPE_EMAIL);
        delete_option('mo_digest_send_lock_' . $this->campaign_id);
        $_POST = $_GET = $_REQUEST = [];

        parent::tear_down();
    }

    protected function clock($now)
    {
        $clock = new \ReflectionProperty(PostsEmailDigest::class, 'clock');
        $clock->setValue(null, $now);
    }

    protected static function site_time($time, $timezone = 'Europe/London')
    {
        return new DateTimeImmutable($time, new DateTimeZone($timezone));
    }

    protected function post($title, $date)
    {
        return self::factory()->post->create(['post_title' => $title, 'post_date' => $date, 'post_status' => 'publish']);
    }

    protected function queued()
    {
        global $wpdb;

        return (int)$wpdb->get_var('SELECT COUNT(*) FROM ' . SendQueueRepository::table());
    }

    protected function logs()
    {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . $wpdb->prefix . \MailOptin\Core\Core::campaign_log_table_name . ' WHERE email_campaign_id = %d', $this->campaign_id), ARRAY_A);
    }

    protected function meta($key)
    {
        return EmailCampaignMeta::get_meta_data($this->campaign_id, $key);
    }

    public function test_sends_only_the_ticked_posts_to_the_list()
    {
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $shrubs = $this->post('Five shrubs that survive frost', '2026-11-05 10:00:00');
        $closed = $this->post('Shop closed for stocktake', '2026-11-04 10:00:00');
        $this->post('An old post', '2026-10-01 10:00:00');

        $this->assertSame([$tulips, $shrubs, $closed], wp_list_pluck($this->digest->post_collection($this->campaign_id), 'ID'));

        $log_id = $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips, $shrubs]]);

        $this->assertIsInt($log_id);
        $logs = $this->logs();
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('Planting tulips in November', $logs[0]['content_html']);
        $this->assertStringContainsString('Five shrubs that survive frost', $logs[0]['content_html']);
        $this->assertStringNotContainsString('Shop closed for stocktake', $logs[0]['content_html']);
        $this->assertSame('This week in the garden', $logs[0]['title']);
        $this->assertSame(2, $this->queued());

        // The next digest starts after this one.
        $this->assertSame('2026-11-07 15:00:00', $this->meta('last_processed_at'));
        $this->assertSame([], $this->digest->post_collection($this->campaign_id));
    }

    public function test_a_query_string_does_not_send_the_digest_outside_its_schedule()
    {
        $this->post('Planting tulips in November', '2026-11-07 10:00:00');

        // A visitor, not logged in, on admin-ajax.php (which runs admin_init).
        wp_set_current_user(0);
        $_GET['mo_ped_debug'] = $_REQUEST['mo_ped_debug'] = '1';

        // What the digest hooks on admin_init (all of admin_init would send headers here).
        global $wp_filter;
        foreach ($wp_filter['admin_init']->callbacks as $callbacks) {
            foreach ($callbacks as $callback) {
                $fn = $callback['function'];
                $owner = $fn instanceof \Closure ? (new \ReflectionFunction($fn))->getClosureThis() : (is_array($fn) && is_object($fn[0]) ? $fn[0] : null);
                if ($owner instanceof PostsEmailDigest) call_user_func($fn);
            }
        }
        $this->digest->run_job();

        $this->assertSame([], $this->logs());
        $this->assertSame(0, $this->queued());
    }

    public function test_posts_the_digest_wouldnt_send_are_refused()
    {
        $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $old = $this->post('An old post', '2026-10-01 10:00:00');
        $draft = self::factory()->post->create(['post_title' => 'Draft', 'post_status' => 'draft', 'post_date' => '2026-11-06 10:00:00']);

        $result = $this->digest->send_now($this->campaign_id, ['post_ids' => [$old, $draft]]);

        $this->assertWPError($result);
        $this->assertSame('mo_digest_no_posts', $result->get_error_code());
        $this->assertSame([], $this->logs());
        $this->assertSame(0, $this->queued());
    }

    public function test_the_latest_posts_can_be_sent_when_nothing_is_new()
    {
        $old = $this->post('An old post', '2026-10-01 10:00:00');

        $this->assertSame([], $this->digest->post_collection($this->campaign_id));
        $this->assertWPError($this->digest->send_now($this->campaign_id, ['post_ids' => [$old]]));

        $this->assertIsInt($this->digest->send_now($this->campaign_id, ['post_ids' => [$old], 'include_latest' => true]));
        $this->assertSame(2, $this->queued());
    }

    public function test_a_send_in_progress_blocks_another()
    {
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');

        $this->assertTrue($this->digest->lock($this->campaign_id));

        $result = $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips]]);
        $this->assertWPError($result);
        $this->assertSame('mo_digest_busy', $result->get_error_code());

        // The schedule waits too.
        $this->clock(self::site_time('2026-11-09 09:10'));
        $this->digest->run_job();
        $this->assertSame([], $this->logs());

        // A lock left by a send that died is taken over after ten minutes.
        update_option('mo_digest_send_lock_' . $this->campaign_id, time() - 11 * MINUTE_IN_SECONDS);
        $this->assertIsInt($this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips]]));
        $this->assertFalse(get_option('mo_digest_send_lock_' . $this->campaign_id));
    }

    public function test_next_scheduled_send()
    {
        $this->assertSame('2026-11-09 09:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_day', 'schedule_time' => 18]);
        $this->assertSame('2026-11-07 18:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        // A slot that passed under an hour ago still counts: the hourly job can still send it.
        ER::update_settings_by_id($this->campaign_id, ['schedule_time' => 14]);
        $this->assertSame('2026-11-07 14:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        // Unless it already went out.
        EmailCampaignMeta::update_meta_data($this->campaign_id, PostsEmailDigest::LAST_SCHEDULED_META, '2026-11-07 14:05:00');
        $this->assertSame('2026-11-08 14:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_month', 'schedule_month_date' => 3, 'schedule_time' => 9]);
        $this->assertSame('2026-12-03 09:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => PostsEmailDigest::SCHEDULE_MANUAL]);
        $this->assertNull($this->digest->next_scheduled_at($this->campaign_id));
        $this->assertTrue($this->digest->is_manual_only($this->campaign_id));
    }

    /** The hour stays the site's, whatever the clocks do before it or that night. */
    public static function clock_changes()
    {
        return [
            'spring, the night itself' => ['every_day', 9, '2026-03-28 12:00', '2026-03-29 09:00 +01:00'],
            'autumn, the night itself' => ['every_day', 9, '2026-10-24 12:00', '2026-10-25 09:00 +00:00'],
            'weekly over spring'       => ['every_week', 9, '2026-03-28 12:00', '2026-03-30 09:00 +01:00'],
            // 1:00 to 2:00 doesn't exist on March 29.
            'an hour that is skipped'  => ['every_day', 1, '2026-03-28 12:00', '2026-03-29 02:00 +01:00'],
            'weekly, the days after'   => ['every_week', 1, '2026-03-29 02:30', '2026-03-30 01:00 +01:00'],
            'monthly over autumn'      => ['every_month', 9, '2026-10-20 12:00', '2026-11-03 09:00 +00:00'],
        ];
    }

    /** @dataProvider clock_changes */
    public function test_the_hour_is_kept_when_the_clocks_change($interval, $hour, $now, $next)
    {
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', '2026-01-05 09:00:00');
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => $interval, 'schedule_time' => $hour, 'schedule_month_date' => 3]);
        $this->clock(self::site_time($now));

        $this->assertSame($next, $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i P'));
    }

    public function test_a_week_starts_on_the_sites_day()
    {
        $saturday = self::site_time('2026-11-07 23:59:59');
        $sunday   = self::site_time('2026-11-08 00:00:00');

        update_option('start_of_week', 0);
        $this->assertFalse($this->digest->is_same_week($saturday, $sunday));
        $this->assertTrue($this->digest->is_same_week($sunday, self::site_time('2026-11-14 23:59:59')));

        update_option('start_of_week', 1);
        $this->assertTrue($this->digest->is_same_week($saturday, $sunday));
        $this->assertFalse($this->digest->is_same_week($sunday, self::site_time('2026-11-09 00:00:00')));
    }

    public function test_skipping_the_next_scheduled_digest()
    {
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips], 'skip_next' => true]);
        $this->assertSame('2026-11-09 09:00:00', $this->meta(PostsEmailDigest::SKIP_UNTIL_META));

        // A post after it would have gone out on Monday: the hand-sent digest took Monday's place.
        $this->post('Pruning roses', '2026-11-07 16:00:00');
        $this->clock(self::site_time('2026-11-09 09:10'));
        $this->digest->run_job();
        $this->assertCount(1, $this->logs());

        // The week after, it goes out as usual, with the posts since the hand-sent one.
        $this->clock(self::site_time('2026-11-16 09:10'));
        $this->digest->run_job();
        $logs = $this->logs();
        $this->assertCount(2, $logs);
        $this->assertStringContainsString('Pruning roses', $logs[1]['content_html']);
        $this->assertStringNotContainsString('Planting tulips', $logs[1]['content_html']);
        $this->assertSame('', (string)$this->meta(PostsEmailDigest::SKIP_UNTIL_META));
    }

    public function test_keeping_the_next_scheduled_digest()
    {
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_day', 'schedule_time' => 18]);
        // The schedule last sent it yesterday.
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', '2026-11-06 18:00:00');

        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips], 'skip_next' => false]);
        $this->assertSame('', (string)$this->meta(PostsEmailDigest::SKIP_UNTIL_META));

        // The schedule's own record is unchanged, so today's 18:00 digest still goes, with the newer post.
        $this->assertSame('2026-11-06 18:00:00', $this->meta(PostsEmailDigest::LAST_SCHEDULED_META));
        $this->post('Pruning roses', '2026-11-07 16:00:00');
        $this->clock(self::site_time('2026-11-07 18:10'));
        $this->digest->run_job();

        $logs = $this->logs();
        $this->assertCount(2, $logs);
        $this->assertStringContainsString('Pruning roses', $logs[1]['content_html']);
        $this->assertStringNotContainsString('Planting tulips', $logs[1]['content_html']);
        $this->assertSame('2026-11-07', substr($this->meta(PostsEmailDigest::LAST_SCHEDULED_META), 0, 10));

        // And not twice.
        $this->clock(self::site_time('2026-11-07 18:40'));
        $this->post('Bulb lasagne', '2026-11-07 18:20:00');
        $this->digest->run_job();
        $this->assertCount(2, $this->logs());
    }

    public function test_digests_from_before_this_still_use_their_last_send()
    {
        // No last_scheduled_at: the schedule's last send is last_processed_at, as it always was.
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_day', 'schedule_time' => 9]);
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', '2026-11-07 09:00:00');
        $this->post('Planting tulips in November', '2026-11-07 10:00:00');

        $this->clock(self::site_time('2026-11-07 09:30'));
        $this->digest->run_job();
        $this->assertSame([], $this->logs());

        $this->assertSame('2026-11-08 09:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));
    }

    public function test_manual_only_digests_are_never_sent_by_the_schedule()
    {
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => PostsEmailDigest::SCHEDULE_MANUAL]);
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');

        foreach ([[2026, 11, 9, 9, 10], [2026, 11, 10, 0, 10], [2026, 12, 1, 9, 10]] as $t) {
            $this->clock(self::site_time("{$t[0]}-{$t[1]}-{$t[2]} {$t[3]}:{$t[4]}"));
            $this->digest->run_job();
        }
        $this->assertSame([], $this->logs());

        $this->assertIsInt($this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips]]));
        $this->assertCount(1, $this->logs());
    }

    public function test_without_pro_a_digest_is_paused_and_picks_up_again()
    {
        $item = ['id' => $this->campaign_id, 'name' => 'Weekly roundup', 'campaign_type' => ER::POSTS_EMAIL_DIGEST];
        $this->post('Planting tulips in November', '2026-11-07 10:00:00');

        remove_filter('mailoptin_enable_post_email_digest', '__return_true');
        $this->clock(self::site_time('2026-11-09 09:10'));
        $this->digest->run_job();
        $this->assertCount(0, $this->logs());

        $next = Email_Campaign_List::get_instance()->column_next_send($item);
        $this->assertStringContainsString('Paused', $next);
        $this->assertStringContainsString('MailOptin Pro', $next);

        ER::deactivate_email_campaign($this->campaign_id);
        $this->assertStringContainsString('Not activated', Email_Campaign_List::get_instance()->column_next_send($item));
        ER::activate_email_campaign($this->campaign_id);

        // With Pro again: nothing out of turn, then the posts since the last one sent.
        add_filter('mailoptin_enable_post_email_digest', '__return_true');
        $this->clock(self::site_time('2026-11-12 12:00'));
        $this->digest->run_job();
        $this->assertCount(0, $this->logs());

        $this->clock(self::site_time('2026-11-16 09:10'));
        $this->digest->run_job();
        $this->assertCount(1, $this->logs());
        $this->assertStringContainsString('Planting tulips', $this->logs()[0]['content_html']);
    }

    public function test_the_emails_list_shows_send_now_and_the_next_send()
    {
        $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $item = ['id' => $this->campaign_id, 'name' => 'Weekly roundup', 'campaign_type' => ER::POSTS_EMAIL_DIGEST];
        $list = Email_Campaign_List::get_instance();

        $this->assertStringContainsString('view=send-digest', $list->column_name($item));
        $next = $list->column_next_send($item);
        $this->assertStringContainsString('1 post waiting', $next);
        $this->assertStringContainsString(wp_date(get_option('date_format'), self::site_time('2026-11-09 09:00')->getTimestamp()), $next);

        $other = ['id' => 999, 'name' => 'Alert', 'campaign_type' => ER::NEW_PUBLISH_POST];
        $this->assertStringNotContainsString('send-digest', $list->column_name($other));
        $this->assertSame('&mdash;', $list->column_next_send($other));

        // Without Premium there's no Send now.
        remove_filter('mailoptin_enable_post_email_digest', '__return_true');
        $this->assertStringNotContainsString('send-digest', $list->column_name($item));
    }

    public function test_send_page_form()
    {
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $shrubs = $this->post('Five shrubs that survive frost', '2026-11-05 10:00:00');

        $_GET = $_REQUEST = ['page' => MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_SLUG, 'view' => Digest_Send_Page::VIEW, 'id' => $this->campaign_id];
        set_current_screen('dashboard');

        $html = Digest_Send_Page::html();
        $this->assertStringContainsString('Planting tulips in November', $html);
        $this->assertStringContainsString('Five shrubs that survive frost', $html);
        $this->assertStringContainsString('Send to 2 subscribers', $html);
        $this->assertStringContainsString('Newsletter · 2 subscribers', $html);
        $this->assertStringContainsString('name="skip_next" value="1" checked', $html);

        // A test email goes to one address and sends nothing to the list.
        $sent = [];
        add_filter('pre_wp_mail', function ($null, $atts) use (&$sent) {
            $sent[] = $atts;

            return true;
        }, 10, 2);
        $this->assertTrue(Digest_Send_Page::send_test($this->campaign_id, [get_post($shrubs)], 'maya@example.org'));
        $this->assertCount(1, $sent);
        $this->assertSame('[Test] This week in the garden', $sent[0]['subject']);
        $this->assertStringContainsString('Five shrubs', $sent[0]['message']);
        $this->assertStringNotContainsString('Planting tulips', $sent[0]['message']);
        $this->assertSame([], $this->logs());

        // Nothing new: the page offers the latest posts instead of a send button.
        $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips, $shrubs]]);
        $html = Digest_Send_Page::html();
        $this->assertStringContainsString('No posts have been published since the last digest', $html);
        $this->assertStringContainsString('latest=1', $html);
        $this->assertStringNotContainsString('value="send"', $html);
    }

    public function test_no_email_service_means_nothing_changes()
    {
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        ER::update_settings_by_id($this->campaign_id, ['connection_service' => '']);

        $result = $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips]]);

        $this->assertWPError($result);
        $this->assertSame('mo_digest_no_connection', $result->get_error_code());
        $this->assertSame([], $this->logs());
        $this->assertSame('', (string)$this->meta(PostsEmailDigest::SKIP_UNTIL_META));
        $this->assertSame('2026-11-03 09:00:00', $this->meta('last_processed_at'));

        // The page doesn't offer to send.
        $_GET = $_REQUEST = ['page' => MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_SLUG, 'view' => Digest_Send_Page::VIEW, 'id' => $this->campaign_id];
        $html = Digest_Send_Page::html();
        $this->assertStringContainsString('No email service is chosen yet', $html);
        $this->assertStringNotContainsString('value="send"', $html);
    }

    public function test_a_failed_send_keeps_the_posts_and_the_schedule()
    {
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $this->failing_connection();

        $result = $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips], 'skip_next' => true]);

        $this->assertWPError($result);
        $this->assertSame('mo_digest_send_failed', $result->get_error_code());
        $this->assertSame('failed', $this->logs()[0]['status']);
        $this->assertSame('2026-11-03 09:00:00', $this->meta('last_processed_at'));
        $this->assertSame('', (string)$this->meta(PostsEmailDigest::SKIP_UNTIL_META));
        $this->assertSame([$tulips], wp_list_pluck($this->digest->post_collection($this->campaign_id), 'ID'));
        $this->assertFalse(get_option('mo_digest_send_lock_' . $this->campaign_id));
    }

    public function test_the_lock_is_taken_once()
    {
        $this->assertTrue($this->digest->lock($this->campaign_id));
        // Even with a different timestamp, and with the options cache saying there's no lock.
        wp_cache_delete('mo_digest_send_lock_' . $this->campaign_id, 'options');
        wp_cache_set('notoptions', ['mo_digest_send_lock_' . $this->campaign_id => true], 'options');
        $this->assertFalse($this->digest->lock($this->campaign_id));

        // A stale lock is taken over once: the second taker finds it fresh.
        global $wpdb;
        $wpdb->update($wpdb->options, ['option_value' => time() - 11 * MINUTE_IN_SECONDS], ['option_name' => 'mo_digest_send_lock_' . $this->campaign_id]);
        $this->assertTrue($this->digest->lock($this->campaign_id));
        $this->assertFalse($this->digest->lock($this->campaign_id));

        $this->digest->unlock($this->campaign_id);
        $this->assertTrue($this->digest->lock($this->campaign_id));
    }

    public function test_a_late_slot_is_still_the_next_send()
    {
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_day', 'schedule_time' => 9]);
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', '2026-11-06 09:00:00');

        // 10:30, cron late: today's 9:00 can still go out, as should_send() agrees.
        $this->clock(self::site_time('2026-11-07 10:30'));
        $this->assertSame('2026-11-07 09:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        $this->post('Planting tulips in November', '2026-11-07 08:00:00');
        $this->digest->run_job();
        $this->assertCount(1, $this->logs());

        // At 11:30 it's too late for today.
        $this->clock(self::site_time('2026-11-07 11:30'));
        EmailCampaignMeta::delete_meta_data($this->campaign_id, PostsEmailDigest::LAST_SCHEDULED_META);
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', '2026-11-06 09:00:00');
        $this->assertSame('2026-11-08 09:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));
    }

    public function test_week_start_and_month_end()
    {
        // Weeks starting Sunday, digest on Sunday 9:00: from Saturday the 7th, the next is Sunday the 8th.
        update_option('start_of_week', 0);
        ER::update_settings_by_id($this->campaign_id, ['schedule_day' => 0]);
        $this->assertSame('2026-11-08 09:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        // Monthly on the 28th, from 30 November: 28 December.
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_month', 'schedule_month_date' => 28]);
        $this->clock(self::site_time('2026-11-30 12:00'));
        $this->assertSame('2026-12-28 09:00', $this->digest->next_scheduled_at($this->campaign_id)->format('Y-m-d H:i'));

        // A broken stored day can't hang the page.
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_week', 'schedule_day' => 99]);
        $this->assertNotNull($this->digest->next_scheduled_at($this->campaign_id));
    }

    public function test_an_earlier_skip_survives_a_later_send()
    {
        $tulips = $this->post('Planting tulips in November', '2026-11-07 10:00:00');
        $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips], 'skip_next' => true]);
        $this->assertSame('2026-11-09 09:00:00', $this->meta(PostsEmailDigest::SKIP_UNTIL_META));

        // The page now asks about the slot after the skipped one, and says so.
        $_GET = $_REQUEST = ['page' => MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_SLUG, 'view' => Digest_Send_Page::VIEW, 'id' => $this->campaign_id, 'latest' => 1];
        $html = Digest_Send_Page::html();
        $this->assertStringContainsString('is already skipped', $html);
        $this->assertSame('2026-11-16 09:00', $this->digest->next_unskipped_at($this->campaign_id)->format('Y-m-d H:i'));

        // Sending again and keeping the next scheduled one leaves Monday's skip in place.
        $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips], 'skip_next' => false, 'include_latest' => true]);
        $this->assertSame('2026-11-09 09:00:00', $this->meta(PostsEmailDigest::SKIP_UNTIL_META));

        // Skipping again moves it to the slot after.
        $this->digest->send_now($this->campaign_id, ['post_ids' => [$tulips], 'skip_next' => true, 'include_latest' => true]);
        $this->assertSame('2026-11-16 09:00:00', $this->meta(PostsEmailDigest::SKIP_UNTIL_META));
    }

    public function test_every_chosen_tag_counts()
    {
        $tags = [self::factory()->tag->create(['name' => 'Bulbs']), self::factory()->tag->create(['name' => 'Roses'])];
        foreach (['Planting tulips' => [$tags[0]], 'Pruning roses' => [$tags[1]], 'Raking leaves' => []] as $title => $terms) {
            wp_set_post_tags($this->post($title, '2026-11-07 10:00:00'), $terms);
        }

        // As the Customizer saves them.
        ER::update_settings_by_id($this->campaign_id, ['post_tags' => array_map('strval', $tags)]);

        $this->assertEqualsCanonicalizing(['Planting tulips', 'Pruning roses'], wp_list_pluck($this->digest->post_collection($this->campaign_id), 'post_title'));
    }

    public function test_sending_an_older_digest_again_keeps_the_waiting_posts()
    {
        $this->post('Planting tulips', '2026-11-09 08:00:00');
        $this->clock(self::site_time('2026-11-09 09:10'));
        $this->digest->run_job();
        $this->assertSame('2026-11-09 09:10:00', $this->meta('last_processed_at'));

        $roses = $this->post('Pruning roses', '2026-11-10 10:00:00');
        $this->clock(self::site_time('2026-11-11 09:00'));
        $this->digest->send_campaign($this->campaign_id, $this->logs()[0]['id']);

        $this->assertSame([$roses], wp_list_pluck($this->digest->post_collection($this->campaign_id), 'ID'));
    }

    public function test_posts_of_a_failed_scheduled_digest_wait_until_it_is_sent()
    {
        $tulips = $this->post('Planting tulips', '2026-11-09 08:00:00');
        $this->failing_connection();
        $this->clock(self::site_time('2026-11-09 09:10'));
        $this->digest->run_job();

        $this->assertSame('failed', $this->logs()[0]['status']);
        $this->assertSame([$tulips], wp_list_pluck($this->digest->post_collection($this->campaign_id), 'ID'));

        // Sent again from the campaign log once the service works: they aren't in the next digest too.
        ER::update_settings_by_id($this->campaign_id, ['connection_service' => 'MailOptinConnect']);
        $roses = $this->post('Pruning roses', '2026-11-10 10:00:00');
        $this->clock(self::site_time('2026-11-11 09:00'));
        $this->digest->send_campaign($this->campaign_id, $this->logs()[0]['id']);

        $this->assertSame([$roses], wp_list_pluck($this->digest->post_collection($this->campaign_id), 'ID'));
    }

    public function late_slots()
    {
        // Sunday 8 November 2026 23:00; for the month, Saturday 28 November.
        return [
            'daily'   => [['schedule_interval' => 'every_day'], [2026, 11, 8], [2026, 11, 9]],
            'weekly'  => [['schedule_interval' => 'every_week', 'schedule_day' => 0], [2026, 11, 8], [2026, 11, 15]],
            'monthly' => [['schedule_interval' => 'every_month', 'schedule_month_date' => 28], [2026, 11, 28], [2026, 12, 28]],
        ];
    }

    /** @dataProvider late_slots */
    public function test_a_late_evening_digest_can_go_out_after_midnight($schedule, $day, $next)
    {
        ER::update_settings_by_id($this->campaign_id, $schedule + ['schedule_time' => 23]);
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', '2026-10-01 23:05:00');
        $eleven = self::site_time("{$day[0]}-{$day[1]}-{$day[2]} 23:00");
        $this->post('Planting tulips', $eleven->modify('-3 hours')->format('Y-m-d H:i:s'));

        // No visit until 00:20.
        $this->clock($eleven->modify('+80 minutes'));
        $this->digest->run_job();
        $this->assertCount(1, $this->logs());

        // Once, and the next one still goes out on time.
        $this->post('Pruning roses', $eleven->modify('+85 minutes')->format('Y-m-d H:i:s'));
        $this->clock($eleven->modify('+100 minutes'));
        $this->digest->run_job();
        $this->assertCount(1, $this->logs());

        $later = self::site_time("{$next[0]}-{$next[1]}-{$next[2]} 23:05");
        $this->clock($later);
        $this->digest->run_job();
        $this->assertCount(2, $this->logs());

        // Sent on time, it isn't sent again after midnight.
        $this->post('Bulb lasagne', $later->modify('+5 minutes')->format('Y-m-d H:i:s'));
        $this->clock($later->modify('+60 minutes'));
        $this->digest->run_job();
        $this->assertCount(2, $this->logs());
    }

    public function test_a_post_due_before_the_digest_is_in_it_when_both_run_late()
    {
        // Really in the past, as publishing checks the real clock.
        $this->clock($now = self::site_time('yesterday 09:30'));
        ER::update_settings_by_id($this->campaign_id, ['schedule_interval' => 'every_day', 'schedule_time' => 9]);
        EmailCampaignMeta::update_meta_data($this->campaign_id, 'last_processed_at', $now->modify('-1 day')->format('Y-m-d H:i:s'));

        global $wpdb;
        foreach (['Due' => $now->modify('-35 minutes'), 'Not due' => $now->modify('+1 year')] as $title => $date) {
            $id = $this->post($title, $date->format('Y-m-d H:i:s'));
            $wpdb->update($wpdb->posts, ['post_status' => 'future'], ['ID' => $id]);
            clean_post_cache($id);
        }

        $this->digest->run_job();

        $this->assertStringContainsString('>Due<', preg_replace('/>\s+|\s+</', '$0', str_replace(["\n", '  '], '', $this->logs()[0]['content_html'])));
        $this->assertStringNotContainsString('Not due', $this->logs()[0]['content_html']);
    }
}
