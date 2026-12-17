<?php

namespace MailOptin\MailOptinConnect;

use MailOptin\Core\AsyncHandler\AsyncHandler;
use MailOptin\Core\Audience\CampaignRenderer;
use MailOptin\Core\Audience\Consent;
use MailOptin\Core\Audience\Subscription;
use MailOptin\Core\Audience\Sources\Sources;
use MailOptin\Core\Connections\AbstractConnect;
use MailOptin\Core\Connections\ConnectionInterface;
use MailOptin\Core\Repositories\AbstractCampaignLogMeta;
use MailOptin\Core\Repositories\CustomFieldsRepository;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SegmentsRepository;
use MailOptin\Core\Repositories\SendQueueRepository;
use MailOptin\Core\Repositories\SubscribersRepository;
use MailOptin\Core\Repositories\TagsRepository;
use MailOptin\Core\SendQueue\QueueRunner;

/**
 * Built-in lists: subscribers are stored in this WordPress site and emailed through the send queue.
 */
class Connect extends AbstractConnect implements ConnectionInterface
{
    /**
     * @var string key of connection service. its important all connection name ends with "Connect"
     */
    public static $connectionName = 'MailOptinConnect';

    const ENQUEUE_BATCH_SIZE = 1000;

    // Campaign log meta: every recipient was queued.
    const ENQUEUED_META = 'mo_audience_enqueued';

    // Campaign log meta while queueing is under way: the last list subscriber ID queued, and how many
    // of the customers, users and members selections are done. A retry picks up from them.
    const ENQUEUE_AFTER_META = 'mo_audience_enqueue_after';
    const ENQUEUE_SOURCES_META = 'mo_audience_enqueue_sources';

    // Queueing that runs out of time carries on in a background request, with a cron event as backup.
    const ENQUEUE_ASYNC_ACTION = 'mo_audience_enqueue';
    const ENQUEUE_CRON_HOOK = 'mo_audience_enqueue_continue';

    public function __construct()
    {
        add_filter('mailoptin_registered_connections', [$this, 'register_connection']);
        add_filter('mo_optin_form_integrations_default', [$this, 'integration_customizer_settings']);
        add_filter('mo_optin_integrations_controls_after', [$this, 'integration_customizer_controls']);
        add_action('mo_tag_merged', [$this, 'replace_tag_in_forms'], 10, 2);
        add_action('mo_tag_deleted', [$this, 'replace_tag_in_forms']);
        add_action('mailoptin_async_handler_job', [$this, 'enqueue_async_job'], 10, 2);
        add_action(self::ENQUEUE_CRON_HOOK, [$this, 'continue_enqueue'], 10, 2);

        new CampaignAudience();

        parent::__construct();
    }

    public static function features_support()
    {
        $features = [self::OPTIN_CAMPAIGN_SUPPORT, self::EMAIL_CAMPAIGN_SUPPORT];

        if (self::has_custom_form_fields()) $features[] = self::OPTIN_CUSTOM_FIELD_SUPPORT;

        return $features;
    }

    /**
     * Saving form fields into custom fields is a premium feature, like custom form fields themselves.
     */
    public static function has_custom_form_fields()
    {
        return defined('MAILOPTIN_DETACH_LIBSODIUM');
    }

    public static function is_connected()
    {
        return true;
    }

    public function register_connection($connections)
    {
        $connections[self::$connectionName] = __('MailOptin (built-in)', 'mailoptin');

        return $connections;
    }

    /**
     * {@unsubscribe}, {{webversion}} and subscriber merge tags are left for per-recipient rendering.
     *
     * {@inheritdoc}
     */
    public function replace_placeholder_tags($content, $type = 'html')
    {
        return $this->replace_footer_placeholder_tags($content);
    }

    public function get_email_list()
    {
        $lists = [];

        foreach (ListsRepository::get_all() as $list) {
            $lists[$list['id']] = $list['name'];
        }

        return $lists;
    }

    /**
     * Custom fields are shared by all lists, so every list offers all of them for mapping.
     *
     * @return array merge key => label
     */
    public function get_optin_fields($list_id = '')
    {
        if ( ! TagsRepository::is_ready() || ! self::has_custom_form_fields()) return [];

        return array_map('esc_html', wp_list_pluck(CustomFieldsRepository::all(), 'label', 'merge_key'));
    }

    public function integration_customizer_settings($settings)
    {
        $settings['MailOptinConnect_lead_tags'] = [];

        return $settings;
    }

    public function integration_customizer_controls($controls)
    {
        if ( ! TagsRepository::is_ready()) return $controls;

        $tags_url = \MailOptin\Core\Admin\SettingsPage\Subscribers_Page::page_url('tags');
        $tags     = array_map('esc_html', TagsRepository::names());

        if (empty($tags)) {
            $controls[] = [
                'field'   => 'custom_content',
                'name'    => 'MailOptinConnect_lead_tags',
                'content' => '<p class="description customize-control-description">' . sprintf(
                        esc_html__('Tag subscribers who sign up with this form. %sCreate a tag%s first.', 'mailoptin'),
                        '<a target="_blank" href="' . esc_url($tags_url) . '">',
                        '</a>'
                    ) . '</p>',
            ];
        } else {
            $controls[] = [
                'field'       => 'chosen_select',
                'name'        => 'MailOptinConnect_lead_tags',
                'choices'     => $tags,
                'label'       => __('Tags', 'mailoptin'),
                'description' => sprintf(
                    esc_html__('Added to everyone who signs up with this form: on a list that asks them to confirm, once they do. %sManage tags%s', 'mailoptin'),
                    '<a target="_blank" href="' . esc_url($tags_url) . '">',
                    '</a>'
                ),
            ];
        }

        if ( ! self::has_custom_form_fields()) {
            $controls[] = [
                'field'   => 'custom_content',
                'name'    => 'MailOptinConnect_upgrade_notice',
                'content' => '<p class="description customize-control-description">' . sprintf(
                        esc_html__('%sMailOptin Premium%s adds custom fields to your forms and saves what people enter into their subscriber profile, for filtering and merge tags.', 'mailoptin'),
                        '<a target="_blank" href="https://mailoptin.io/pricing/?utm_source=wp_dashboard&utm_medium=upgrade&utm_campaign=builtin_custom_fields">',
                        '</a>'
                    ) . '</p>',
            ];
        }

        return $controls;
    }

    /**
     * Keep forms' Tags settings pointing at tags that exist after a merge or delete.
     *
     * @param int $tag_id
     * @param int $into_id the tag it was merged into; 0 when it was deleted
     */
    public function replace_tag_in_forms($tag_id, $into_id = 0)
    {
        $settings = \MailOptin\Core\Repositories\OptinCampaignsRepository::get_settings();
        $changed  = [];

        foreach ((array)$settings as $optin_campaign_id => $optin_settings) {
            $integrations = json_decode((string)($optin_settings['integrations'] ?? ''), true);

            if ( ! is_array($integrations)) continue;

            foreach ($integrations as $index => $integration) {
                $tags = $integration['MailOptinConnect_lead_tags'] ?? null;

                if (($integration['connection_service'] ?? '') !== 'MailOptinConnect' || ! is_array($tags) || ! in_array((string)$tag_id, array_map('strval', $tags), true)) continue;

                $tags = array_diff(array_map('strval', $tags), [(string)$tag_id]);
                if ($into_id) $tags[] = (string)$into_id;

                $integrations[$index]['MailOptinConnect_lead_tags'] = array_values(array_unique($tags));
                $changed[] = $optin_campaign_id;
            }

            if (in_array($optin_campaign_id, $changed, true)) $settings[$optin_campaign_id]['integrations'] = wp_json_encode($integrations);
        }

        foreach (array_unique($changed) as $optin_campaign_id) {
            \MailOptin\Core\Repositories\OptinCampaignsRepository::update_settings_by_id($optin_campaign_id, ['integrations' => $settings[$optin_campaign_id]['integrations']]);
            \MailOptin\Core\Repositories\OptinCampaignsRepository::burst_cache($optin_campaign_id);
        }
    }

    /**
     * Values of form fields mapped to custom fields.
     *
     * @return array merge key => raw value
     */
    protected function mapped_field_values()
    {
        // Submissions made in code (not from a form) have no mappings.
        if ( ! isset($this->extras['form_custom_field_mappings']) && empty($this->extras['optin_campaign_id'])) return [];

        $mappings = $this->form_custom_field_mappings();
        $values   = [];

        if ( ! is_array($mappings)) return $values;

        foreach ($mappings as $merge_key => $form_field_id) {
            if ('' === (string)$form_field_id || ! isset($this->extras[$form_field_id])) continue;

            $value = $this->extras[$form_field_id];

            // Validated and cleaned by the field's type when saved.
            $values[$merge_key] = is_array($value) ? array_values(array_filter($value, 'is_scalar')) : (string)$value;
        }

        return $values;
    }

    /**
     * @return array tag IDs or names
     */
    protected function form_tags()
    {
        if (empty($this->extras['optin_campaign_id']) && empty($this->extras['integration_data']) && empty($this->extras['form_tags'])) return [];

        // Page builder and third-party forms pass tag names, sometimes as comma separated text.
        if ( ! empty($this->extras['form_tags'])) {
            $names = $this->extras['form_tags'];
            if (is_string($names)) $names = explode(',', $names);

            return array_values(array_filter(array_map('trim', array_map('strval', array_filter((array)$names, 'is_scalar'))), 'strlen'));
        }

        // The form's own Tags setting holds tag IDs.
        return array_values(array_filter(array_map('absint', array_filter((array)$this->get_integration_data('MailOptinConnect_lead_tags'), 'is_scalar'))));
    }

    public function subscribe($email, $name, $list_id, $extras = null)
    {
        $this->extras = is_array($extras) ? $extras : [];

        $names = self::get_first_last_names($name);

        $consent = Consent::from_form(absint($this->extras['optin_campaign_id'] ?? 0), $this->extras);

        $response = Subscription::subscribe($email, absint($list_id), [
            'consent_text'    => $consent['consent_text'],
            'consent_method'  => $consent['consent_method'],
            'first_name'      => $names[0] ?? '',
            'last_name'       => $names[1] ?? '',
            'source'          => 'form',
            'source_optin_id' => absint($this->extras['optin_campaign_id'] ?? 0),
            'ip_address'      => $this->extras['mo_ip_address'] ?? '',
            'fields'          => TagsRepository::is_ready() && self::has_custom_form_fields() ? $this->mapped_field_values() : [],
            'tags'            => TagsRepository::is_ready() ? $this->form_tags() : [],
            'meta'            => array_filter([
                'form'            => $this->extras['mo_campaign_name'] ?? '',
                'conversion_page' => esc_url_raw($this->extras['conversion_page'] ?? ''),
                'referrer'        => esc_url_raw($this->extras['referrer'] ?? ''),
            ]),
        ]);

        if (is_wp_error($response)) {
            self::save_optin_error_log(
                $response->get_error_message(),
                'mailoptin',
                $this->extras['optin_campaign_id'] ?? null,
                $this->extras['optin_campaign_type'] ?? null
            );

            return parent::ajax_failure();
        }

        return parent::ajax_success();
    }

    /**
     * Queues every subscribed member of the campaign's list. The queue marks the campaign log
     * processed when it has sent to everyone, so this returns status "sending".
     *
     * {@inheritdoc}
     */
    public function send_newsletter($email_campaign_id, $campaign_log_id, $subject, $content_html, $content_text)
    {
        // Resending a campaign that was queued retries its failed recipients, and only them: people who
        // joined or started matching since weren't part of it. Its list or segment may have changed or
        // gone since; that mustn't mark a campaign that went out, or is still going out, as failed.
        if (AbstractCampaignLogMeta::get_campaignlog_meta($campaign_log_id, self::ENQUEUED_META)) {
            SendQueueRepository::retry_failed($campaign_log_id);

            QueueRunner::get_instance()->start($campaign_log_id, $email_campaign_id, []);

            return ['success' => true, 'status' => QueueRunner::LOG_STATUS_SENDING];
        }

        $audience = $this->campaign_audience($email_campaign_id, $campaign_log_id);

        if ( ! $audience) return ['success' => false];

        // A retry of a send whose queueing was cut short carries on where it stopped.
        if ( ! $this->enqueue_started($campaign_log_id)) {
            CampaignRenderer::save_campaign_content($campaign_log_id, $audience['list_id'], $content_html, $content_text);
        }

        // An earlier attempt that failed may have left recipients to retry.
        SendQueueRepository::retry_failed($campaign_log_id);

        if ($this->lock_enqueue($campaign_log_id)) {
            try {
                $this->enqueue_audience($email_campaign_id, $campaign_log_id, $audience);
            } finally {
                $this->unlock_enqueue($campaign_log_id);
            }
        } else {
            // Another request is queueing it. Check back in case that request has died.
            $this->enqueue_later($email_campaign_id, $campaign_log_id, false);
        }

        // Still queueing: it goes on in the background and sending starts when it finishes. The log
        // stays a draft until then, which the broadcast page shows as being queued.
        return ['success' => true, 'status' => QueueRunner::LOG_STATUS_SENDING];
    }

    /**
     * The campaign's list, segment and other audiences, or null (with the error logged) when it
     * can't be sent: the segment is broken, the list is gone or nobody was chosen.
     *
     * @return array|null list_id, filters, sources (Sources::campaign_audience())
     */
    protected function campaign_audience($email_campaign_id, $campaign_log_id)
    {
        $list_id = absint($this->get_email_campaign_list_id($email_campaign_id));

        // The segment is applied now, not when it was chosen, so recent matches are included.
        $filters = SegmentsRepository::campaign_filters($email_campaign_id);

        if (is_wp_error($filters)) {
            self::save_campaign_error_log($filters->get_error_message(), $campaign_log_id, $email_campaign_id);

            return null;
        }

        // Customers, users and members chosen as well as, or instead of, a list.
        $sources = Sources::campaign_audience($email_campaign_id, $filters);

        if (($list_id && ! ListsRepository::get($list_id)) || ( ! $list_id && empty($sources['selection']))) {
            self::save_campaign_error_log(
                $list_id ? __('The selected list no longer exists.', 'mailoptin') : __('Choose a list, or customers, users or members, to send to.', 'mailoptin'),
                $campaign_log_id,
                $email_campaign_id
            );

            return null;
        }

        return ['list_id' => $list_id, 'filters' => $filters, 'sources' => $sources];
    }

    protected function enqueue_started($campaign_log_id)
    {
        return '' !== (string)AbstractCampaignLogMeta::get_campaignlog_meta($campaign_log_id, self::ENQUEUE_AFTER_META);
    }

    /**
     * Seconds one request spends queueing before handing the rest to a background request. Segments
     * on opens and clicks make each batch slower to read, and a 180k list can take minutes. Each
     * request queues at least one batch, so 0 means one batch per request.
     */
    protected static function enqueue_time_budget()
    {
        return max(0, (int)apply_filters('mo_audience_enqueue_time_budget', 20));
    }

    /**
     * Queue the campaign's recipients, in batches, saving progress after each so a retry or the
     * continuation resumes rather than starting over. When everything is queued, sending starts.
     *
     * @return bool true when every recipient is queued
     */
    protected function enqueue_audience($email_campaign_id, $campaign_log_id, $audience)
    {
        $deadline = microtime(true) + self::enqueue_time_budget();
        $batch    = max(1, (int)apply_filters('mo_audience_enqueue_batch_size', self::ENQUEUE_BATCH_SIZE));
        $worked   = false;
        $list_id  = $audience['list_id'];
        $after_id = absint(AbstractCampaignLogMeta::get_campaignlog_meta($campaign_log_id, self::ENQUEUE_AFTER_META));
        $done     = absint(AbstractCampaignLogMeta::get_campaignlog_meta($campaign_log_id, self::ENQUEUE_SOURCES_META));
        $list_done = ! $list_id || $done > 0;

        if ( ! $this->enqueue_started($campaign_log_id)) {
            AbstractCampaignLogMeta::update_campaignlog_meta($campaign_log_id, self::ENQUEUE_AFTER_META, 0);
        }

        while ( ! $list_done) {
            if ($worked && microtime(true) >= $deadline) return $this->enqueue_later($email_campaign_id, $campaign_log_id);

            $worked = true;

            list($recipients, $next_after) = SubscribersRepository::get_list_recipients_window($list_id, $after_id, $batch, $audience['filters']);

            if ( ! empty($recipients)) {
                SendQueueRepository::enqueue($campaign_log_id, $email_campaign_id, array_map(function ($recipient) {
                    return [
                        'email'          => $recipient['email'],
                        'recipient_type' => CampaignRenderer::RECIPIENT_TYPE,
                        'recipient_id'   => $recipient['id'],
                    ];
                }, $recipients));

            }

            $list_done = null === $next_after;

            if ( ! $list_done) {
                $after_id = $next_after;
                AbstractCampaignLogMeta::update_campaignlog_meta($campaign_log_id, self::ENQUEUE_AFTER_META, $after_id);
            }
        }

        // List subscribers first: someone who's also a customer is queued once, as a subscriber
        // of the list (the queue ignores the same address and subscriber again). Selection n is
        // recorded as done by storing n + 1, so 1 also marks the list itself as done.
        $selection = array_values($audience['sources']['selection']);

        for ($i = max(0, $done - 1); $i < count($selection); $i++) {
            if ($worked && microtime(true) >= $deadline) {
                AbstractCampaignLogMeta::update_campaignlog_meta($campaign_log_id, self::ENQUEUE_SOURCES_META, $i + 1);

                return $this->enqueue_later($email_campaign_id, $campaign_log_id);
            }

            $worked = true;
            $source = Sources::get($selection[$i]['source']);

            if ($source) {
                Sources::enqueue($campaign_log_id, $email_campaign_id, $source, $selection[$i]['option'], $audience['sources']['narrow']);
            }

            AbstractCampaignLogMeta::update_campaignlog_meta($campaign_log_id, self::ENQUEUE_SOURCES_META, $i + 2);
        }

        AbstractCampaignLogMeta::update_campaignlog_meta($campaign_log_id, self::ENQUEUED_META, 1);
        AbstractCampaignLogMeta::delete_campaignlog_meta($campaign_log_id, self::ENQUEUE_AFTER_META);
        AbstractCampaignLogMeta::delete_campaignlog_meta($campaign_log_id, self::ENQUEUE_SOURCES_META);
        wp_clear_scheduled_hook(self::ENQUEUE_CRON_HOOK, [absint($campaign_log_id), absint($email_campaign_id)]);

        QueueRunner::get_instance()->start($campaign_log_id, $email_campaign_id, []);

        return true;
    }

    /**
     * Carry on queueing in a background request, with a cron event in case that request never runs.
     *
     * @param bool $now false for the cron event alone
     *
     * @return bool false: queueing isn't finished
     */
    protected function enqueue_later($email_campaign_id, $campaign_log_id, $now = true)
    {
        $args = [absint($campaign_log_id), absint($email_campaign_id)];

        if ($now) {
            AsyncHandler::push_to_queue(self::ENQUEUE_ASYNC_ACTION, ['campaign_log_id' => $args[0], 'email_campaign_id' => $args[1]]);
        }

        if ( ! wp_next_scheduled(self::ENQUEUE_CRON_HOOK, $args)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::ENQUEUE_CRON_HOOK, $args);
        }

        return false;
    }

    /**
     * One request queues a campaign at a time. A lock older than a few minutes belongs to a request
     * that died.
     */
    protected function lock_enqueue($campaign_log_id)
    {
        $lock = 'mo_audience_enqueue_lock_' . absint($campaign_log_id);

        if (add_option($lock, time(), '', 'no')) return true;

        if ((int)get_option($lock) > time() - max(5 * MINUTE_IN_SECONDS, 3 * self::enqueue_time_budget())) return false;

        update_option($lock, time(), false);

        return true;
    }

    protected function unlock_enqueue($campaign_log_id)
    {
        delete_option('mo_audience_enqueue_lock_' . absint($campaign_log_id));
    }

    public function enqueue_async_job($action, $item)
    {
        if (self::ENQUEUE_ASYNC_ACTION !== $action || empty($item['campaign_log_id'])) return;

        $this->continue_enqueue($item['campaign_log_id'], $item['email_campaign_id'] ?? 0);
    }

    /**
     * Resume queueing a campaign that ran out of time. One request at a time: a background request
     * and the backup cron event can both arrive.
     */
    public function continue_enqueue($campaign_log_id, $email_campaign_id)
    {
        $campaign_log_id   = absint($campaign_log_id);
        $email_campaign_id = absint($email_campaign_id);

        if ( ! $campaign_log_id || AbstractCampaignLogMeta::get_campaignlog_meta($campaign_log_id, self::ENQUEUED_META)) return;

        // Only a send that started queueing and was cut short, not any log ID.
        if ( ! $this->enqueue_started($campaign_log_id)) return;

        // Another request is queueing it. Check again later in case that request dies part way.
        if ( ! $this->lock_enqueue($campaign_log_id)) {
            $this->enqueue_later($email_campaign_id, $campaign_log_id, false);

            return;
        }

        try {
            $audience = $this->campaign_audience($email_campaign_id, $campaign_log_id);

            if ( ! $audience) {
                AbstractCampaignLogMeta::delete_campaignlog_meta($campaign_log_id, self::ENQUEUE_AFTER_META);
                AbstractCampaignLogMeta::delete_campaignlog_meta($campaign_log_id, self::ENQUEUE_SOURCES_META);
                \MailOptin\Core\Logging\CampaignLogRepository::instance()->updateStatus($campaign_log_id, 'failed');

                return;
            }

            $this->enqueue_audience($email_campaign_id, $campaign_log_id, $audience);
        } finally {
            $this->unlock_enqueue($campaign_log_id);
        }
    }

    /**
     * @return Connect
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
