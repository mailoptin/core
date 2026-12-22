<?php

namespace MailOptin\Core\EmailCampaigns\Newsletter;

use MailOptin\Core\Admin\Customizer\EmailCampaign\NewsletterTemplatePreview;
use MailOptin\Core\Audience\CampaignRenderer;
use MailOptin\Core\Core;
use MailOptin\Core\EmailCampaigns\Misc;
use MailOptin\Core\PluginSettings\Settings;
use MailOptin\Core\Repositories\EmailCampaignMeta;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use MailOptin\Core\Repositories\SegmentsRepository;
use MailOptin\Core\Repositories\SubscribersRepository;
use MailOptin\Core\SendQueue\QueueRunner;

/**
 * Broadcasts (newsletter email campaigns) as the broadcast page sees them: their status, a
 * scheduled send, test emails and the checks before sending.
 */
class Broadcasts
{
    const SCHEDULE_META = 'mo_broadcast_scheduled_at';
    const TEST_META = 'mo_broadcast_test_sent_at';
    const ERROR_META = 'mo_broadcast_error';
    const CRON_HOOK = 'mo_broadcast_send';

    // Connections that send to everyone they have, without choosing a list.
    const CONNECTIONS_WITHOUT_LISTS = ['RegisteredUsersConnect', 'LeadBankConnect'];

    const STATUS_DRAFT = 'draft';
    const STATUS_SCHEDULED = 'scheduled';
    const STATUS_SENDING = 'sending';
    const STATUS_SENT = 'sent';
    const STATUS_FAILED = 'failed';

    public function __construct()
    {
        add_action(self::CRON_HOOK, [$this, 'run_scheduled']);
    }

    /* ---------------------------------------------------------------------------------------------
     * Settings the broadcast page edits. They live with the customizer's, so both stay in step.
     * ------------------------------------------------------------------------------------------ */

    public static function get($email_campaign_id, $key)
    {
        return ER::get_merged_customizer_value($email_campaign_id, $key);
    }

    /**
     * @param array $values setting name => value
     */
    public static function save($email_campaign_id, $values)
    {
        ER::update_settings_by_id($email_campaign_id, $values);
    }

    public static function subject($email_campaign_id)
    {
        return (string)self::get($email_campaign_id, 'email_campaign_title');
    }

    /* ---------------------------------------------------------------------------------------------
     * Status
     * ------------------------------------------------------------------------------------------ */

    /**
     * The newest campaign log of a broadcast: its last send.
     *
     * @return array|null
     */
    public static function last_log($email_campaign_id)
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::campaign_log_table_name;

        return $wpdb->get_row($wpdb->prepare("SELECT id, title, status, status_time FROM $table WHERE email_campaign_id = %d ORDER BY id DESC LIMIT 1", $email_campaign_id), 'ARRAY_A');
    }

    /**
     * @return array status (one of the STATUS_ constants), log (the last send, if any), scheduled_at (UTC, if scheduled)
     */
    public static function status($email_campaign_id)
    {
        $scheduled = self::scheduled_at($email_campaign_id);
        $log       = self::last_log($email_campaign_id);

        if ($scheduled) return ['status' => self::STATUS_SCHEDULED, 'log' => $log, 'scheduled_at' => $scheduled];

        if ( ! $log) {
            // Its log was deleted: the sent date it keeps still says it went out.
            $date_sent = (string)EmailCampaignMeta::get_meta_data($email_campaign_id, 'newsletter_date_sent');
            $sent      = '' !== $date_sent && ! in_array($date_sent, [ER::NEWSLETTER_STATUS_DRAFT, ER::NEWSLETTER_STATUS_FAILED], true);

            return ['status' => $sent ? self::STATUS_SENT : self::STATUS_DRAFT, 'log' => null, 'scheduled_at' => null];
        }

        $map = [
            QueueRunner::LOG_STATUS_SENDING => self::STATUS_SENDING,
            QueueRunner::LOG_STATUS_PAUSED  => self::STATUS_SENDING,
            'failed'                        => self::STATUS_FAILED,
            // A new log is a draft until its recipients are queued: it is going out, not sent.
            'draft'                         => self::STATUS_SENDING,
            ''                              => self::STATUS_SENDING,
        ];

        return ['status' => $map[$log['status']] ?? self::STATUS_SENT, 'log' => $log, 'scheduled_at' => null];
    }

    /* ---------------------------------------------------------------------------------------------
     * Scheduling
     * ------------------------------------------------------------------------------------------ */

    /**
     * @return string|null UTC datetime
     */
    public static function scheduled_at($email_campaign_id)
    {
        $value = EmailCampaignMeta::get_meta_data($email_campaign_id, self::SCHEDULE_META);

        return $value ? (string)$value : null;
    }

    /**
     * @param int $timestamp when to send, as a Unix timestamp
     *
     * @return true|\WP_Error
     */
    public static function schedule($email_campaign_id, $timestamp)
    {
        if ($timestamp < time() + MINUTE_IN_SECONDS) {
            return new \WP_Error('mo_broadcast_past', __('Choose a time in the future.', 'mailoptin'));
        }

        self::cancel($email_campaign_id);

        $scheduled = wp_schedule_single_event($timestamp, self::CRON_HOOK, [absint($email_campaign_id)], true);

        // Never show "Scheduled" for a send that won't fire.
        if (is_wp_error($scheduled) || false === $scheduled) {
            return new \WP_Error('mo_broadcast_not_scheduled', __('The send couldn\'t be scheduled. Please try again.', 'mailoptin'));
        }

        EmailCampaignMeta::update_meta_data($email_campaign_id, self::SCHEDULE_META, gmdate('Y-m-d H:i:s', $timestamp));
        EmailCampaignMeta::delete_meta_data($email_campaign_id, self::ERROR_META);

        return true;
    }

    public static function cancel($email_campaign_id)
    {
        wp_clear_scheduled_hook(self::CRON_HOOK, [absint($email_campaign_id)]);
        EmailCampaignMeta::delete_meta_data($email_campaign_id, self::SCHEDULE_META);
    }

    /**
     * Send a scheduled broadcast, if it's still scheduled for about now and still ready to go.
     */
    public function run_scheduled($email_campaign_id)
    {
        $email_campaign_id = absint($email_campaign_id);
        $scheduled         = self::scheduled_at($email_campaign_id);

        if ( ! $scheduled || ! ER::get_email_campaign_by_id($email_campaign_id)) return;

        // An event from before a reschedule: the new one sends at the new time.
        if (strtotime($scheduled . ' UTC') > time() + 5 * MINUTE_IN_SECONDS) return;

        // It may have been edited since it was scheduled.
        if ( ! self::can_send($email_campaign_id)) {
            self::cancel($email_campaign_id);
            EmailCampaignMeta::update_meta_data($email_campaign_id, self::ERROR_META, __('It wasn\'t ready to send: fix the items marked in "Before it goes", then send or schedule it again.', 'mailoptin'));

            return;
        }

        $result = self::send($email_campaign_id);

        // Two runs can start at the same moment: that the other one is sending it isn't a failure.
        if ( ! $result['success'] && empty($result['repeated'])) EmailCampaignMeta::update_meta_data($email_campaign_id, self::ERROR_META, $result['error']);
    }

    /**
     * Send the scheduled broadcasts whose time has come. For the queue's cron URL and command, which may be
     * all that runs when WP-Cron is off.
     */
    public static function run_due()
    {
        global $wpdb;

        $table = $wpdb->prefix . Core::email_campaign_meta_table_name;

        foreach ($wpdb->get_col($wpdb->prepare(
            "SELECT email_campaign_id FROM $table WHERE meta_key = %s AND meta_value <= %s", self::SCHEDULE_META, gmdate('Y-m-d H:i:s')
        )) as $email_campaign_id) {
            self::get_instance()->run_scheduled($email_campaign_id);
        }
    }

    /**
     * Send a broadcast now, once: a double click, a resubmitted form or a scheduled send at the
     * same moment can't send it twice.
     *
     * @return array success and error, as Newsletter::dispatch() returns them; repeated when it's being
     *               sent, or was sent, by another request
     */
    public static function send($email_campaign_id)
    {
        $email_campaign_id = absint($email_campaign_id);

        if ( ! self::claim($email_campaign_id)) {
            return ['success' => false, 'campaign_log_id' => 0, 'repeated' => true, 'error' => __('This broadcast is already being sent.', 'mailoptin')];
        }

        try {
            // Checked again inside the claim, from the database: another request may have just sent it.
            wp_cache_delete($email_campaign_id, 'email_campaign_meta');
            $status = self::status($email_campaign_id)['status'];

            if ( ! in_array($status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED, self::STATUS_FAILED], true)) {
                return ['success' => false, 'campaign_log_id' => 0, 'repeated' => true, 'error' => __('This broadcast was already sent.', 'mailoptin')];
            }

            return Newsletter::get_instance()->dispatch($email_campaign_id);
        } finally {
            self::release($email_campaign_id);
        }
    }

    protected static function claim_name($email_campaign_id)
    {
        return 'mo_broadcast_sending_' . absint($email_campaign_id);
    }

    /**
     * An atomic claim on sending: inserting the same option row twice fails. A claim older than
     * 15 minutes belongs to a request that died, and is taken over.
     */
    protected static function claim($email_campaign_id)
    {
        global $wpdb;

        $name = self::claim_name($email_campaign_id);

        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string)time()))) {
            return true;
        }

        return (bool)$wpdb->query($wpdb->prepare(
            "UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
            (string)time(),
            $name,
            time() - 15 * MINUTE_IN_SECONDS
        ));
    }

    protected static function release($email_campaign_id)
    {
        global $wpdb;

        $wpdb->delete($wpdb->options, ['option_name' => self::claim_name($email_campaign_id)]);
    }

    /* ---------------------------------------------------------------------------------------------
     * Before sending
     * ------------------------------------------------------------------------------------------ */

    /**
     * How many people a broadcast to a built-in list goes to now.
     *
     * @return int|\WP_Error|null null for other connections, which count their own lists
     */
    /** @var array|null counts kept for the rest of the request, or null when counts aren't kept */
    protected static $counts = null;

    /**
     * Keep recipient counts for the rest of the request. A screen that shows the count in several
     * places (the checks, the audience, the review) then counts a large list once, not each time.
     * Only for rendering: anything that changes subscribers afterwards would read a stale count.
     */
    public static function keep_recipient_counts($keep = true)
    {
        self::$counts = $keep ? (self::$counts ?? []) : null;
    }

    public static function recipients_count($email_campaign_id)
    {
        if ( ! is_array(self::$counts)) return self::count_recipients($email_campaign_id);

        // Keyed by the settings the count depends on, so a change to the audience is counted afresh.
        $filters = SegmentsRepository::campaign_filters($email_campaign_id);

        if (is_wp_error($filters)) return self::count_recipients($email_campaign_id);

        $key = md5(wp_json_encode([
            absint($email_campaign_id),
            self::get($email_campaign_id, 'connection_service'),
            self::get($email_campaign_id, 'connection_email_list'),
            $filters,
            \MailOptin\Core\Audience\Sources\Sources::campaign_audience($email_campaign_id, $filters),
        ]));

        if ( ! array_key_exists($key, self::$counts)) self::$counts[$key] = self::count_recipients($email_campaign_id);

        return self::$counts[$key];
    }

    protected static function count_recipients($email_campaign_id)
    {
        if ('MailOptinConnect' !== self::get($email_campaign_id, 'connection_service')) return null;

        $list_id = absint(self::get($email_campaign_id, 'connection_email_list'));

        $filters = SegmentsRepository::campaign_filters($email_campaign_id);

        if (is_wp_error($filters)) return $filters;

        $audience = \MailOptin\Core\Audience\Sources\Sources::campaign_audience($email_campaign_id, $filters);

        if (empty($audience['selection'])) return $list_id ? SubscribersRepository::count_list_recipients($list_id, $filters) : 0;

        // Someone on the list who's also a customer is counted once.
        return \MailOptin\Core\Audience\Sources\Sources::count_union(
            $audience['selection'],
            $audience['narrow'],
            $list_id ? SubscribersRepository::list_recipients_email_sql($list_id, $filters) : null
        );
    }

    /**
     * @return array checks, each label, ok (bool) and blocking (whether it stops sending)
     */
    /**
     * @param bool $content also the editor's content warnings (alt text, links...): for showing;
     *                      deciding whether it can be sent needs only the blocking checks
     */
    public static function checks($email_campaign_id, $content = true)
    {
        $count = self::recipients_count($email_campaign_id);
        $html  = (string)(new NewsletterTemplatePreview($email_campaign_id))->forge();

        $checks = [
            ['label' => __('Subject', 'mailoptin'), 'ok' => '' !== trim(self::subject($email_campaign_id)), 'blocking' => true],
            ['label' => __('Sender address', 'mailoptin'), 'ok' => is_email(Settings::instance()->from_email()), 'blocking' => true],
            ['label' => __('Who it goes to', 'mailoptin'), 'ok' => self::has_recipients_set($email_campaign_id), 'blocking' => true],
        ];

        // A chosen role, level or plugin that's gone: it's left out, so say so rather than send to fewer people.
        if ('MailOptinConnect' === self::get($email_campaign_id, 'connection_service')) {
            foreach (\MailOptin\Core\Audience\Sources\Sources::unusable_choices(self::get($email_campaign_id, \MailOptin\Core\Audience\Sources\Sources::CAMPAIGN_SETTING)) as $problem) {
                $checks[] = ['label' => $problem, 'ok' => false, 'blocking' => true];
            }
        }

        if (null !== $count) {
            $checks[] = [
                'label'    => is_wp_error($count) ? $count->get_error_message() : sprintf(_n('Audience: %s person', 'Audience: %s people', $count, 'mailoptin'), number_format_i18n($count)),
                'ok'       => ! is_wp_error($count) && $count > 0,
                'blocking' => true,
            ];
        }

        $checks[] = ['label' => __('Unsubscribe link in the design', 'mailoptin'), 'ok' => false !== strpos($html, '{{unsubscribe}}'), 'blocking' => false];
        // The editor's checks on the content (alt text, links, placeholders, size): warnings only.
        if ($content && \MailOptin\Core\Admin\EmailEditor\EmailEditor::edits($email_campaign_id)) {
            $state = \MailOptin\Core\Admin\EmailEditor\EmailEditor::state($email_campaign_id);
            foreach (\MailOptin\Core\Admin\EmailEditor\EmailEditor::checks($email_campaign_id, $state, $html) as $check) {
                if ( ! $check['ok'] && in_array($check['kind'], ['element', 'placeholder', 'size'], true)) {
                    $checks[] = ['label' => $check['text'], 'ok' => false, 'blocking' => false];
                }
            }
        }

        $checks[] = ['label' => __('Test email sent', 'mailoptin'), 'ok' => (bool)EmailCampaignMeta::get_meta_data($email_campaign_id, self::TEST_META), 'blocking' => false];

        return $checks;
    }

    /**
     * Whether customers, users or members are chosen, as well as or instead of a list.
     */
    public static function has_sources($email_campaign_id)
    {
        return 'MailOptinConnect' === self::get($email_campaign_id, 'connection_service')
            && ! empty(\MailOptin\Core\Audience\Sources\Sources::campaign_selection(self::get($email_campaign_id, \MailOptin\Core\Audience\Sources\Sources::CAMPAIGN_SETTING)));
    }

    /**
     * A connection, and a list unless the connection has none (WordPress users, for one).
     */
    protected static function has_recipients_set($email_campaign_id)
    {
        $connection = (string)self::get($email_campaign_id, 'connection_service');

        if ('' === $connection) return false;

        // Customers, users or members instead of (or as well as) a list.
        if (self::has_sources($email_campaign_id)) return true;

        return '' !== (string)self::get($email_campaign_id, 'connection_email_list') || ! self::connection_has_lists($connection);
    }

    /**
     * Whether a connection sends to a list chosen for the broadcast. WordPress users, Lead Bank and the
     * integrations built on the WordPress users one (WooCommerce, MemberPress, LearnDash and so on)
     * send to the people they have instead. A list fetch that failed comes back empty too, so an
     * empty list alone doesn't mean a connection has none.
     */
    public static function connection_has_lists($connection)
    {
        if (in_array($connection, self::CONNECTIONS_WITHOUT_LISTS, true)) return false;

        $class = sprintf('\\MailOptin\\%s\\Connect', $connection);

        return ! (class_exists($class) && is_subclass_of($class, '\\MailOptin\\RegisteredUsersConnect\\Connect'));
    }

    /**
     * Whether a broadcast went out (or is going out), so its settings are only a record now.
     */
    public static function is_done($email_campaign_id)
    {
        return ER::is_newsletter($email_campaign_id) && in_array(self::status($email_campaign_id)['status'], [self::STATUS_SENDING, self::STATUS_SENT], true);
    }

    public static function can_send($email_campaign_id)
    {
        foreach (self::checks($email_campaign_id, false) as $check) {
            if ($check['blocking'] && ! $check['ok']) return false;
        }

        return true;
    }

    /**
     * Send a test of the broadcast. Merge tags use the subscriber with that address, if there is
     * one, or their fallbacks; links that only work for real recipients point nowhere.
     *
     * @return bool
     */
    public static function send_test($email_campaign_id, $email)
    {
        if ( ! is_email($email)) return false;

        $subscriber = SubscribersRepository::get_by_email($email) ?: [];
        $subject    = Misc::parse_email_subject(self::subject($email_campaign_id));
        $html       = (string)(new NewsletterTemplatePreview($email_campaign_id))->forge();
        $blank      = ['{{unsubscribe}}' => '#', '{{webversion}}' => '#', '{{preferences}}' => '#', '{{list.name}}' => ''];

        $html    = CampaignRenderer::replace_tags(CampaignRenderer::replace_fallback_tags($html, $subscriber, true), $blank + self::subscriber_tags($subscriber), true);
        $subject = CampaignRenderer::replace_tags(CampaignRenderer::replace_fallback_tags($subject, $subscriber, false), self::subscriber_tags($subscriber), false);

        $sent = true === \MailOptin\Core\SendQueue\Mailer::send($email, sprintf(__('[Test] %s', 'mailoptin'), $subject), $html, \MailOptin\Core\SendQueue\WpMailSender::default_headers());

        if ($sent) EmailCampaignMeta::update_meta_data($email_campaign_id, self::TEST_META, gmdate('Y-m-d H:i:s'));

        return (bool)$sent;
    }

    protected static function subscriber_tags($subscriber)
    {
        return [
            '{{subscriber.email}}'      => $subscriber['email'] ?? '',
            '{{subscriber.first_name}}' => $subscriber['first_name'] ?? '',
            '{{subscriber.last_name}}'  => $subscriber['last_name'] ?? '',
        ];
    }

    /**
     * @return Broadcasts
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
