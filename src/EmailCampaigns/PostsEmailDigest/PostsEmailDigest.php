<?php

namespace MailOptin\Core\EmailCampaigns\PostsEmailDigest;

use MailOptin\Core\SendQueue\QueueRunner;
use DateTimeImmutable;
use MailOptin\Core\Connections\ConnectionFactory;
use MailOptin\Core\EmailCampaigns\AbstractTriggers;
use MailOptin\Core\EmailCampaigns\Misc;
use MailOptin\Core\Repositories\AbstractCampaignLogMeta;
use MailOptin\Core\Repositories\EmailCampaignMeta;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use WP_Post;

class PostsEmailDigest extends AbstractTriggers
{
    public function __construct()
    {
        parent::__construct();

        add_action('mo_hourly_recurring_job', [$this, 'run_job']);
    }

    public function last_processed_at($email_campaign_id)
    {
        return EmailCampaignMeta::get_meta_data($email_campaign_id, 'last_processed_at');
    }

    /** @var DateTimeImmutable|null the time tests run at */
    protected static $clock;

    /**
     * Now in site time, "Y-m-d H:i:s". Same as current_time('mysql'), from the clock the schedule uses.
     */
    public function now_mysql()
    {
        return $this->now()->format('Y-m-d H:i:s');
    }

    /**
     * Now, in the site's time zone.
     *
     * @return DateTimeImmutable
     */
    protected function now()
    {
        return (self::$clock ?: new DateTimeImmutable())->setTimezone(wp_timezone());
    }

    /**
     * @param string|null $time site time "Y-m-d H:i:s"
     *
     * @return DateTimeImmutable|null
     */
    protected function parse($time)
    {
        return DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$time, wp_timezone()) ?: null;
    }

    /**
     * Two hours of real time later, also in a night when the clocks change.
     */
    protected function two_hours_after(DateTimeImmutable $time)
    {
        return $time->setTimestamp($time->getTimestamp() + 2 * HOUR_IN_SECONDS);
    }

    /** Schedule choice for a digest that only goes out when someone sends it. */
    const SCHEDULE_MANUAL = 'manual';

    /**
     * When the schedule last sent this digest. Sending by hand moves "last_processed_at" (the start of the
     * next digest's posts) but not this, so a hand-sent digest doesn't by itself stop the scheduled one.
     */
    const LAST_SCHEDULED_META = 'last_scheduled_at';

    /** Scheduled sends up to and including this time (site time, Y-m-d H:i:s) are skipped. */
    const SKIP_UNTIL_META = 'skip_scheduled_until';

    /** Campaign log meta: when a digest's posts were collected (site time). Posts since then are the next one's. */
    const COLLECTED_AT_META = 'digest_collected_at';

    /** Lets a digest that has never been sent by its schedule say so, once it has been sent by hand. */
    const NEVER = 'never';

    /** How long a send may hold the lock before it's treated as abandoned. */
    const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

    /**
     * Take the digest's send lock, so the schedule and a "Send now" can't send the same digest at once.
     *
     * @return bool false when another send holds it
     */
    public function lock($email_campaign_id)
    {
        global $wpdb;

        $name = self::lock_name($email_campaign_id);
        $now  = time();

        // INSERT IGNORE succeeds for exactly one caller: option_name is a unique key. (add_option() won't do:
        // it upserts, and it trusts the options cache.)
        $taken = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $now));

        if (1 === (int)$taken) return $this->lock_taken($name);

        $since = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));

        if (null === $since || $now - (int)$since < self::LOCK_TTL) return false;

        // Abandoned by a send that died mid-way: take it over, unless someone else just did.
        $taken = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $name, $since));

        return 1 === (int)$taken ? $this->lock_taken($name) : false;
    }

    protected static function lock_name($email_campaign_id)
    {
        return 'mo_digest_send_lock_' . absint($email_campaign_id);
    }

    protected function lock_taken($name)
    {
        wp_cache_delete($name, 'options');
        wp_cache_delete('notoptions', 'options');

        return true;
    }

    public function unlock($email_campaign_id)
    {
        global $wpdb;

        $name = self::lock_name($email_campaign_id);

        $wpdb->delete($wpdb->options, ['option_name' => $name]);
        wp_cache_delete($name, 'options');
    }

    /**
     * When the schedule last sent the digest, for working out whether this period's digest went out.
     *
     * @return string|null site time "Y-m-d H:i:s", or null when it never has
     */
    public function last_scheduled_at($email_campaign_id)
    {
        $value = EmailCampaignMeta::get_meta_data($email_campaign_id, self::LAST_SCHEDULED_META);

        if (self::NEVER === $value) return null;

        // Digests sent before this existed only have last_processed_at, and only the schedule set it then.
        if (empty($value)) $value = $this->last_processed_at($email_campaign_id);

        return empty($value) ? null : $value;
    }

    /**
     * The digest's schedule.
     *
     * @return array interval, hour, day (0 = Sunday), month_date
     */
    public function schedule($email_campaign_id)
    {
        return [
            'interval'   => (string)ER::get_merged_customizer_value($email_campaign_id, 'schedule_interval'),
            'hour'       => min(23, absint(ER::get_merged_customizer_value($email_campaign_id, 'schedule_time'))),
            'day'        => min(6, absint(ER::get_merged_customizer_value($email_campaign_id, 'schedule_day'))),
            'month_date' => min(28, max(1, absint(ER::get_merged_customizer_value($email_campaign_id, 'schedule_month_date')))),
        ];
    }

    public function is_manual_only($email_campaign_id)
    {
        return self::SCHEDULE_MANUAL === $this->schedule($email_campaign_id)['interval'];
    }

    /**
     * The next time the schedule would send the digest, counting a slot that passed under two hours ago and
     * hasn't gone out yet (the hourly job still catches those). Ignores whether there will be posts to send.
     *
     * @param int $email_campaign_id
     * @param DateTimeImmutable|null $now
     *
     * @return DateTimeImmutable|null null for a digest that's only sent by hand
     */
    public function next_scheduled_at($email_campaign_id, $now = null)
    {
        $schedule = $this->schedule($email_campaign_id);
        $now      = $now ?: $this->now();

        // should_send() still sends a slot while it's under two hours late.
        $from = $now->setTimestamp($now->getTimestamp() - 2 * HOUR_IN_SECONDS + 1);
        $slot = $from->setTime($schedule['hour'], 0);

        // The hour is set again after each move: on the day the clocks change it can be another one.
        switch ($schedule['interval']) {
            case 'every_day':
                if ($slot < $from) $slot = $slot->modify('+1 day')->setTime($schedule['hour'], 0);
                break;
            case 'every_week':
                for ($i = 0; $i < 8 && ((int)$slot->format('w') !== $schedule['day'] || $slot < $from); $i++) {
                    $slot = $slot->modify('+1 day')->setTime($schedule['hour'], 0);
                }
                break;
            case 'every_month':
                // Days stop at the 28th, so every month has it.
                $slot = $slot->setDate((int)$from->format('Y'), (int)$from->format('n'), $schedule['month_date'])->setTime($schedule['hour'], 0);
                if ($slot < $from) $slot = $slot->modify('+1 month')->setTime($schedule['hour'], 0);
                break;
            default:
                return null;
        }

        // A slot already sent this period doesn't count: move on to the next one.
        if ($slot <= $now && ! $this->should_send($email_campaign_id, $slot, $schedule['interval'])) {
            return $this->next_scheduled_at($email_campaign_id, $this->two_hours_after($slot));
        }

        return $slot;
    }

    /**
     * The next scheduled send that will really go out: {@see next_scheduled_at()} past any slot a send by hand
     * already took the place of.
     *
     * @return DateTimeImmutable|null
     */
    public function next_unskipped_at($email_campaign_id, $now = null)
    {
        $next = $this->next_scheduled_at($email_campaign_id, $now);

        for ($i = 0; $next && $i < 5 && $this->is_skipped($email_campaign_id, $next); $i++) {
            $next = $this->next_scheduled_at($email_campaign_id, $this->two_hours_after($next));
        }

        return $next;
    }

    /**
     * Whether the scheduled send at $slot was skipped by a send by hand.
     */
    public function is_skipped($email_campaign_id, DateTimeImmutable $slot)
    {
        $until = EmailCampaignMeta::get_meta_data($email_campaign_id, self::SKIP_UNTIL_META);

        if (empty($until)) return false;

        $until = $this->parse($until);

        if ( ! $until) return false;

        // Long past: tidy it away.
        if ($this->two_hours_after($until) < $this->now()) {
            EmailCampaignMeta::delete_meta_data($email_campaign_id, self::SKIP_UNTIL_META);
        }

        return $slot <= $until;
    }

    public function post_collect_query($email_campaign_id)
    {
        $item_count = ER::get_merged_customizer_value($email_campaign_id, 'item_number');

        $parameters = [
            'posts_per_page' => $item_count,
            'post_status'    => apply_filters('mailoptin_post_digest_post_status', 'publish', $email_campaign_id),
            'order'          => 'DESC',
            'orderby'        => 'post_date',
            'has_password'   => false
        ];

        $post_authors = ER::get_merged_customizer_value($email_campaign_id, 'post_authors');

        if ( ! empty($post_authors)) {
            $parameters['author'] = implode(',', $post_authors);
        }

        $custom_post_type = ER::get_merged_customizer_value($email_campaign_id, 'custom_post_type');

        $parameters['post_type'] = $custom_post_type;

        // The post type the digest's filters were chosen for.
        $filtered_post_type = empty($custom_post_type) ? 'post' : $custom_post_type;

        $custom_post_type_settings = ER::get_merged_customizer_value($email_campaign_id, 'custom_post_type_settings');

        if ( ! empty($custom_post_type_settings)) {

            $custom_post_type_settings = json_decode($custom_post_type_settings, true);

            if (is_array($custom_post_type_settings) && ! empty($custom_post_type_settings)) {

                $parameters['tax_query'] = [];

                foreach ($custom_post_type_settings as $taxonomy => $digest_terms) {
                    // Only the chosen post type's own taxonomies: a filter left over from another post
                    // type can never match, and would leave every digest empty.
                    if ( ! empty($digest_terms) && is_object_in_taxonomy($filtered_post_type, $taxonomy)) {
                        $parameters['tax_query'][] = [
                            'taxonomy' => $taxonomy,
                            'field'    => 'term_id',
                            'terms'    => array_map('absint', $digest_terms)
                        ];
                    }
                }
            }
        }

        $categories = ER::get_merged_customizer_value($email_campaign_id, 'post_categories');
        $tags       = ER::get_merged_customizer_value($email_campaign_id, 'post_tags');

        // Post categories and tags are kept when the post type changes to one without them.
        if ( ! empty($categories) && is_object_in_taxonomy($filtered_post_type, 'category')) {
            $parameters['category'] = implode(',', array_map('trim', $categories));
        }

        if ( ! empty($tags) && is_object_in_taxonomy($filtered_post_type, 'post_tag')) {
            $parameters['tag__in'] = array_map('absint', (array)$tags);
        }

        return $parameters;
    }

    /**
     * @param $email_campaign_id
     *
     * @return WP_Post[]
     */
    public function post_collection($email_campaign_id)
    {
        $newer_than_timestamp = $this->posts_since($email_campaign_id);

        $parameters = $this->post_collect_query($email_campaign_id);

        $parameters['date_query'] = [
            [
                'column' => 'post_date',
                'after'  => $newer_than_timestamp
            ]
        ];

        do_action('mo_post_digest_post_collection', $email_campaign_id, $parameters);

        $parameters = apply_filters('mo_post_digest_get_posts_args', $parameters, $email_campaign_id);

        return apply_filters(
            'mo_post_email_digest_post_collection',
            get_posts($parameters),
            $email_campaign_id,
            $this,
            $parameters
        );
    }

    /**
     * The latest matching posts, whenever they were published: for a digest sent by hand with nothing new.
     *
     * @return WP_Post[]
     */
    public function latest_posts($email_campaign_id)
    {
        $parameters = $this->post_collect_query($email_campaign_id);

        $parameters = apply_filters('mo_post_digest_get_posts_args', $parameters, $email_campaign_id, 'latest');

        return apply_filters('mo_post_email_digest_post_collection', get_posts($parameters), $email_campaign_id, $this, $parameters);
    }

    /**
     * Site time after which posts go into the next digest.
     *
     * @return string
     */
    public function posts_since($email_campaign_id)
    {
        $newer_than_timestamp = EmailCampaignMeta::get_meta_data($email_campaign_id, 'created_at');
        // backward compat for bug we've fixed where meta was being saved as array.
        if (is_array($newer_than_timestamp)) {
            $newer_than_timestamp = $newer_than_timestamp[0];
        }

        $last_processed_at = $this->last_processed_at($email_campaign_id);

        if ( ! empty($last_processed_at)) {
            $newer_than_timestamp = $last_processed_at;
        }

        return (string)$newer_than_timestamp;
    }

    /**
     * Check if two dates fall within the same custom week.
     *
     * @param DateTimeImmutable $date
     * @param DateTimeImmutable $now
     *
     * @return bool
     */
    public function is_same_week(DateTimeImmutable $date, DateTimeImmutable $now)
    {
        $start_of_week = absint(get_option('start_of_week', 1));

        $week_start = $now->setTime(0, 0)->modify('-' . (((int)$now->format('w') - $start_of_week + 7) % 7) . ' days');

        return $date >= $week_start && $date < $week_start->modify('+7 days');
    }

    /**
     * @param $email_campaign_id
     * @param DateTimeImmutable $schedule_hour
     * @param $digest_type
     *
     * @return bool
     */
    public function should_send($email_campaign_id, $schedule_hour, $digest_type)
    {
        $last_sent = $this->parse($this->last_scheduled_at($email_campaign_id));

        if ($last_sent) {

            if ($digest_type == 'every_day') {
                if ($last_sent->format('Y-m-d') === $schedule_hour->format('Y-m-d')) {
                    return false;
                }
            }

            if ($digest_type == 'every_week') {
                if ($this->is_same_week($last_sent, $schedule_hour)) {
                    return false;
                }
            }

            if ($digest_type == 'every_month') {
                if ($last_sent->format('Y-m') === $schedule_hour->format('Y-m')) {
                    return false;
                }
            }
        }

        // add an hour grace so missed schedule can still run: under two hours either side of the slot.
        if (abs($this->now()->getTimestamp() - $schedule_hour->getTimestamp()) < 2 * HOUR_IN_SECONDS) {
            return true;
        }

        return false;
    }

    /**
     * @return void|null
     */
    public function run_job()
    {
        // Paused, not lost: with Pro again, the next digest has the posts since the last one sent.
        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM') || ! \MailOptin\Core\Admin\SettingsPage\Digest_Send_Page::is_enabled()) return;

        $postDigests = ER::get_by_email_campaign_type(ER::POSTS_EMAIL_DIGEST);

        if (empty($postDigests)) return;

        foreach ($postDigests as $postDigest) {

            $email_campaign_id = absint($postDigest['id']);

            if (ER::is_campaign_active($email_campaign_id) === false) continue;

            $slot = $this->next_scheduled_at($email_campaign_id);

            // Also a slot late last night that no visit ran the job for until after midnight.
            if ( ! $slot || $slot > $this->now()) continue;

            // A send by hand took this slot's place.
            if ($this->is_skipped($email_campaign_id, $slot)) continue;

            $this->create_and_send_campaign($email_campaign_id, $slot);
        }
    }

    /**
     * @param int $email_campaign_id
     * @param DateTimeImmutable|null $slot the scheduled time it's sent for
     */
    public function create_and_send_campaign($email_campaign_id, $slot = null)
    {
        if ( ! $this->lock($email_campaign_id)) return;

        try {
            if ($slot) $this->publish_due_posts($email_campaign_id);

            $campaign_id = $this->create_campaign($email_campaign_id);

            if ($campaign_id) {
                if ($slot) {
                    EmailCampaignMeta::update_meta_data($email_campaign_id, self::LAST_SCHEDULED_META, $slot->format('Y-m-d H:i:s'));
                }

                $this->send_campaign($email_campaign_id, $campaign_id);
            }
        } finally {
            $this->unlock($email_campaign_id);
        }
    }

    /**
     * Publish posts whose time has come, as WordPress is about to when its scheduled tasks run late and the
     * digest is first. Published after it, but dated before it, they would be in no digest.
     */
    protected function publish_due_posts($email_campaign_id)
    {
        $posts = get_posts([
            'post_type'      => ER::get_merged_customizer_value($email_campaign_id, 'custom_post_type') ?: 'post',
            'post_status'    => 'future',
            'date_query'     => [['column' => 'post_date', 'before' => $this->now_mysql(), 'inclusive' => true]],
            'posts_per_page' => 100,
            'fields'         => 'ids'
        ]);

        foreach ($posts as $post_id) check_and_publish_future_post($post_id);
    }

    /**
     * Send the digest now, outside its schedule.
     *
     * @param int $email_campaign_id
     * @param array $args post_ids: the posts to include (from those the digest would send now, or the latest
     *                    posts with include_latest); skip_next: whether this replaces the next scheduled send.
     *
     * @return int|\WP_Error campaign log ID
     */
    public function send_now($email_campaign_id, $args = [])
    {
        $args = wp_parse_args($args, ['post_ids' => [], 'skip_next' => true, 'include_latest' => false]);

        $email_campaign_id = absint($email_campaign_id);

        if (ER::POSTS_EMAIL_DIGEST !== ER::get_email_campaign_type($email_campaign_id)) {
            return new \WP_Error('mo_digest_not_found', __('That digest no longer exists.', 'mailoptin'));
        }

        if ( ! ConnectionFactory::make($this->connection_service($email_campaign_id))) {
            return new \WP_Error('mo_digest_no_connection', __('Choose who the digest goes to in its settings first.', 'mailoptin'));
        }

        // Before choosing posts: a scheduled send in progress may be about to move the start of the next digest.
        if ( ! $this->lock($email_campaign_id)) {
            return new \WP_Error('mo_digest_busy', __('This digest is being sent right now. Check the campaign log in a minute.', 'mailoptin'));
        }

        try {
            $available = $args['include_latest'] ? $this->latest_posts($email_campaign_id) : $this->post_collection($email_campaign_id);
            $wanted    = array_map('absint', (array)$args['post_ids']);

            // Only posts the digest would send anyway: the form can't add others.
            $posts = array_values(array_filter($available, function ($post) use ($wanted) {
                return in_array((int)$post->ID, $wanted, true);
            }));

            if (empty($posts)) {
                return new \WP_Error('mo_digest_no_posts', __('Choose at least one post to send.', 'mailoptin'));
            }

            $next           = $this->next_unskipped_at($email_campaign_id);
            $last_processed = (string)$this->last_processed_at($email_campaign_id);

            $campaign_log_id = $this->create_campaign($email_campaign_id, $posts);

            if ( ! $campaign_log_id) {
                return new \WP_Error('mo_digest_not_created', __('The digest couldn\'t be created. Try again.', 'mailoptin'));
            }

            // From now on the schedule's own record decides whether this period's digest went out.
            if ('' === (string)EmailCampaignMeta::get_meta_data($email_campaign_id, self::LAST_SCHEDULED_META)) {
                EmailCampaignMeta::update_meta_data($email_campaign_id, self::LAST_SCHEDULED_META, $last_processed ?: self::NEVER);
            }

            if ( ! $this->send_campaign($email_campaign_id, $campaign_log_id)) {
                return new \WP_Error('mo_digest_send_failed', __('The digest couldn\'t be sent. The campaign log says why.', 'mailoptin'));
            }

            // "Still send it" leaves any earlier skip alone: it's about the slot after it.
            if ($args['skip_next'] && $next) {
                EmailCampaignMeta::update_meta_data($email_campaign_id, self::SKIP_UNTIL_META, $next->format('Y-m-d H:i:s'));
            }

            do_action('mailoptin_digest_sent_by_hand', $email_campaign_id, $campaign_log_id, $posts);

            return $campaign_log_id;

        } finally {
            $this->unlock($email_campaign_id);
        }
    }

    /**
     * @param $email_campaign_id
     *
     * @return bool|int
     */
    public function create_campaign($email_campaign_id, $post_collection = null)
    {
        $email_subject = Misc::parse_email_subject(ER::get_merged_customizer_value($email_campaign_id, 'email_campaign_subject'));

        if (null === $post_collection) $post_collection = $this->post_collection($email_campaign_id);

        if (empty($post_collection)) return false;

        $collected_at  = $this->now_mysql();
        $email_subject = apply_filters('mailoptin_digest_email_campaign_subject', $email_subject, $email_campaign_id, $post_collection);

        $content_html = (new Templatify($email_campaign_id, $post_collection))->forge();

        $campaign_log_id = $this->save_campaign_log(
            $email_campaign_id,
            $email_subject,
            $content_html
        );

        if ($campaign_log_id) AbstractCampaignLogMeta::update_campaignlog_meta($campaign_log_id, self::COLLECTED_AT_META, $collected_at);

        return $campaign_log_id;
    }

    /**
     * Does the actual campaign sending.
     *
     * @param int $email_campaign_id
     * @param int $campaign_log_id
     *
     * @return bool whether it was sent (or queued)
     */
    public function send_campaign($email_campaign_id, $campaign_log_id)
    {
        do_action('mo_posts_email_digest_before_send_campaign', $email_campaign_id, $campaign_log_id);

        $campaign           = $this->CampaignLogRepository->getById($campaign_log_id);
        $connection_service = $this->connection_service($email_campaign_id);

        $connection_instance = ConnectionFactory::make($connection_service);

        if ( ! $connection_instance) {
            $this->update_campaign_status($campaign_log_id, 'failed');

            return false;
        }

        // The next digest starts where this one's posts end. Sending an older one again leaves it alone.
        $last_processed = (string)$this->last_processed_at($email_campaign_id);
        $collected_at   = (string)AbstractCampaignLogMeta::get_campaignlog_meta($campaign_log_id, self::COLLECTED_AT_META);
        $is_latest      = $collected_at > $last_processed;

        if ($is_latest) EmailCampaignMeta::update_meta_data($email_campaign_id, 'last_processed_at', $collected_at);

        $response = $connection_instance->send_newsletter(
            $email_campaign_id,
            $campaign_log_id,
            $campaign->title,
            $connection_instance->replace_placeholder_tags($campaign->content_html, 'html'),
            $connection_instance->replace_placeholder_tags($campaign->content_text, 'text')
        );

        if (isset($response['success']) && (true === $response['success'])) {
            // The send queue marks the campaign processed itself once every email has gone out.
            if (($response['status'] ?? '') !== QueueRunner::LOG_STATUS_SENDING) {
                $this->update_campaign_status($campaign_log_id, 'processed');
            }

            return true;
        }

        $this->update_campaign_status($campaign_log_id, 'failed');

        // Nothing went out: the posts stay for the next digest.
        if ($is_latest && '' === $last_processed) {
            EmailCampaignMeta::delete_meta_data($email_campaign_id, 'last_processed_at');
        } elseif ($is_latest) {
            EmailCampaignMeta::update_meta_data($email_campaign_id, 'last_processed_at', $last_processed);
        }

        return false;
    }

    /**
     * Singleton.
     *
     * @return PostsEmailDigest
     */
    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}