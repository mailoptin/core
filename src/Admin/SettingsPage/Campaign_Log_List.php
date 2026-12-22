<?php

namespace MailOptin\Core\Admin\SettingsPage;

use MailOptin\Core\Connections\AbstractConnect;
use MailOptin\Core\Core;
use MailOptin\Core\EmailCampaigns\NewPublishPost\NewPublishPost;
use MailOptin\Core\EmailCampaigns\Newsletter\Newsletter as NL;
use MailOptin\Core\EmailCampaigns\PostsEmailDigest\PostsEmailDigest;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use MailOptin\Core\Repositories\EmailCampaignRepository;
use MailOptin\Core\Repositories\AbstractCampaignLogMeta;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SendQueueRepository;
use MailOptin\Core\SendQueue\QueueRunner;

if ( ! class_exists('WP_List_Table')) {
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}

class Campaign_Log_List extends \WP_List_Table
{
    private $table;

    /** @var \wpdb */
    private $wpdb;

    /**
     * Class constructor
     */
    public function __construct($wpdb)
    {
        $this->wpdb  = $wpdb;
        $this->table = $this->wpdb->prefix . Core::campaign_log_table_name;
        parent::__construct(array(
            'singular' => __('campaign_log', 'mailoptin'), //singular name of the listed records
            'plural'   => __('campaign_logs', 'mailoptin'), //plural name of the listed records
            'ajax'     => false //does this table support ajax?
        ));
    }

    /**
     * Retrieve campaign log data from the database
     *
     * @param int $per_page
     * @param int $current_page
     *
     * @return mixed
     */
    public function get_campaign_log($per_page, $current_page = 1)
    {
        $replacement = [$per_page];
        $offset      = ($current_page - 1) * $per_page;
        $sql         = "SELECT * FROM {$this->table}";
        $sql         .= " ORDER BY id DESC";
        $sql         .= " LIMIT %d";
        if ($current_page > 1) {
            $sql           .= "  OFFSET %d";
            $replacement[] = $offset;
        }

        $result = $this->wpdb->get_results(
            $this->wpdb->prepare($sql, $replacement), 'ARRAY_A'
        );

        return $result;
    }

    /**
     * Resend failed email campaign.
     *
     * @param int $campaign_log_id
     */
    public function resend_email_campaign($campaign_log_id)
    {
        // A list's welcome email has no email campaign; resending retries its failed recipients.
        if (AbstractCampaignLogMeta::get_campaignlog_meta($campaign_log_id, 'mo_welcome_list_id')) {
            if (SendQueueRepository::retry_failed($campaign_log_id) > 0) {
                QueueRunner::get_instance()->start($campaign_log_id, 0, []);
            }

            \MailOptin\Core\do_admin_redirect(add_query_arg('failed-campaign', 'retried', MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE));

            return;
        }

        $email_campaign_id = $this->get_email_campaign_id_from_campaign_log($campaign_log_id);
        $campaign_type     = ER::get_email_campaign_type($email_campaign_id);

        if ($campaign_type == ER::NEW_PUBLISH_POST) {
            NewPublishPost::get_instance()->send_campaign($email_campaign_id, $campaign_log_id);
        }

        if ($campaign_type == ER::POSTS_EMAIL_DIGEST) {
            PostsEmailDigest::get_instance()->send_campaign($email_campaign_id, $campaign_log_id);
        }

        if ($campaign_type == ER::NEWSLETTER) {
            NL::get_instance()->send_campaign($email_campaign_id, $campaign_log_id);
        }

        \MailOptin\Core\do_admin_redirect(add_query_arg('failed-campaign', 'retried', MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE));
    }

    /**
     * Delete a campaign log record.
     *
     * @param int $id campaign_log ID
     *
     * @return false|int
     */
    public function delete_a_campaign_log($id)
    {
        SendQueueRepository::delete_campaign($id);
        if (\MailOptin\Core\Repositories\CampaignActivityRepository::is_ready()) \MailOptin\Core\Repositories\CampaignActivityRepository::delete_campaign($id);

        return $this->wpdb->delete(
            $this->table,
            array('id' => $id),
            array('%d')
        );
    }

    /**
     * Delete all campaign log record.
     *
     * @return false|int
     */
    public function delete_all_campaign_log()
    {
        $this->wpdb->query("DELETE FROM " . SendQueueRepository::table());
        if (\MailOptin\Core\Repositories\CampaignActivityRepository::is_ready()) \MailOptin\Core\Repositories\CampaignActivityRepository::delete_all();

        return $this->wpdb->query("DELETE FROM $this->table");
    }

    /**
     * Get email campaign ID from campaign log ID
     *
     * @param int $campaign_log_id
     *
     * @return null|int
     */
    public function get_email_campaign_id_from_campaign_log($campaign_log_id)
    {
        $result = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT email_campaign_id FROM $this->table WHERE id = %d",
                $campaign_log_id
            )
        );

        // cast to integer if result isn't null.
        return ! is_null($result) ? absint($result) : $result;
    }

    /**
     * Returns the count of records in the database.
     *
     * @return null|string
     */
    public function record_count()
    {
        $sql = "SELECT COUNT(*) FROM $this->table";

        return $this->wpdb->get_var($sql);
    }

    /**
     * Whether the list shows its first screen instead of the table: nothing in it at all.
     */
    public function shows_empty_state()
    {
        return 0 === (int)$this->record_count();
    }

    /**
     * Before anything has been sent: what this screen will show.
     */
    public function display()
    {
        if ($this->shows_empty_state()) {
            echo \MailOptin\Core\Admin\EmptyState::render([
                'title' => __('Nothing sent yet', 'mailoptin'),
                'text'  => __('Every email MailOptin sends shows here with its progress, opens and clicks, and any errors.', 'mailoptin'),
            ]);

            return;
        }

        parent::display();
    }

    /** Text displayed when no campaign log is available */
    public function no_items()
    {
        _e('No email campaign has been sent yet.', 'mailoptin');
    }


    /**
     *  Associative array of columns
     *
     * @return array
     */
    public function get_columns()
    {
        $columns = array(
            'cb'             => '<input type="checkbox" />',
            'subject'        => __('Subject', 'mailoptin'),
            'content_html'   => __('Preview', 'mailoptin'),
            'status'         => __('Status', 'mailoptin'),
            'engagement'     => __('Engagement', 'mailoptin'),
            'email_campaign' => __('Campaign', 'mailoptin'),
            'date_time'      => __('Date & Time', 'mailoptin'),
        );

        return $columns;
    }

    /**
     * Render the bulk edit checkbox
     *
     * @param array $item
     *
     * @return string
     */
    function column_cb($item)
    {
        return sprintf(
            '<input type="checkbox" name="bulk-delete[]" value="%s" />', $item['id']
        );
    }

    /**
     * Column for subject
     *
     * @param array $item an array of DB data
     *
     * @return string
     */
    function column_subject($item)
    {
        $name            = '<strong>' . esc_html($item['title']) . '</strong>';
        $campaign_log_id = absint($item['id']);

        $delete_href = add_query_arg(
            [
                'action'          => 'delete',
                'campaign-log-id' => $campaign_log_id,
                '_wpnonce'        => wp_create_nonce('mo_delete_campaign_log')
            ],
            MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE
        );

        $actions = [];

        if ($this->has_report($campaign_log_id)) {
            $actions['report'] = sprintf('<a href="%s">%s</a>', esc_url(Campaign_Report::url($campaign_log_id)), esc_html__('Report', 'mailoptin'));
        }

        $actions += [
            'delete' => sprintf(
                '<a class="mo-delete-prompt" href="%s">%s</a>',
                esc_url($delete_href), esc_html__('Delete', 'mailoptin')
            ),
        ];

        $resend_href = add_query_arg(
            [
                'action'          => 'resend',
                'campaign-log-id' => $campaign_log_id,
                '_wpnonce'        => wp_create_nonce('mo_resend_failed_campaign')
            ],
            MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE
        );

        $actions['resend'] = sprintf('<a href="%s">%s</a>', esc_url($resend_href), esc_html__('Resend', 'mailoptin'));

        if (QueueRunner::LOG_STATUS_SENDING === $item['status'] || QueueRunner::LOG_STATUS_PAUSED === $item['status']) {
            $queue_action = QueueRunner::LOG_STATUS_SENDING === $item['status'] ? 'pause' : 'resume';

            $actions[$queue_action] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(wp_nonce_url(
                    add_query_arg(['action' => $queue_action, 'campaign-log-id' => $campaign_log_id], MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE),
                    'mo_' . $queue_action . '_campaign_' . $campaign_log_id
                )),
                'pause' === $queue_action ? esc_html__('Pause', 'mailoptin') : esc_html__('Resume', 'mailoptin')
            );
        }

        return $name . $this->row_actions($actions);
    }

    /**
     * Column for HTML preview
     *
     * @param array $item
     *
     * @return mixed
     */
    public function column_content_html($item)
    {
        $campaign_id = intval($item['id']);

        // An import's confirmation emails are written per person, when they're sent.
        if (array_key_exists('content_html', $item) && '' === trim($item['content_html'] . ($item['content_text'] ?? ''))) return '<span aria-hidden="true">—</span>';

        // Both versions as labelled links (they were two columns of unlabelled eye icons).
        $link = function ($type, $label) use ($campaign_id) {
            return sprintf(
                '<a class="mo-open-link-fancybox" target="_blank" href="%s">%s</a>',
                esc_url(add_query_arg(['mailoptin' => 'preview-campaign', 'type' => $type, 'id' => $campaign_id], home_url())),
                esc_html($label)
            );
        };

        return $link('html', __('HTML', 'mailoptin')) . ' <span class="mo-muted" aria-hidden="true">·</span> ' . $link('text', __('Plain text', 'mailoptin'));
    }

    /**
     * Column for email campaign
     *
     * @param array $item
     *
     * @return mixed
     */
    public function column_email_campaign($item)
    {
        $welcome_list_id = absint(AbstractCampaignLogMeta::get_campaignlog_meta(absint($item['id']), 'mo_welcome_list_id'));

        if ($welcome_list_id) {
            $list = ListsRepository::get($welcome_list_id);

            return sprintf(
                '<a href="%s">%s</a>',
                esc_url(add_query_arg('welcome', $welcome_list_id, Subscribers_Page::page_url('lists'))),
                esc_html(sprintf(__('Welcome email · %s', 'mailoptin'), $list['name'] ?? __('Deleted list', 'mailoptin')))
            );
        }

        $email_campaign_id = absint($item['email_campaign_id']);

        if ( ! $email_campaign_id) return '<span aria-hidden="true">—</span>';

        $email_campaign_title = EmailCampaignRepository::get_email_campaign_name($email_campaign_id);

        $customize_url = Email_Campaign_List::_campaign_customize_url($email_campaign_id);

        return sprintf('<a href="%s">%s</a>', esc_url($customize_url), esc_html($email_campaign_title));
    }

    /**
     * Column for campaign status
     *
     * @param array $item
     *
     * @return mixed
     */
    public function column_status($item)
    {
        $campaign_log_id      = absint($item['id']);
        $email_campaign_id    = absint($item['email_campaign_id']);
        $error_log_filename   = AbstractConnect::campaign_error_log_filename($email_campaign_id, $campaign_log_id);

        $preview_url = add_query_arg(
            ['mailoptin' => 'preview-campaign-error-log', 'id' => $error_log_filename],
            home_url()
        );

        $log_file = MAILOPTIN_CAMPAIGN_ERROR_LOG . "{$error_log_filename}.log";

        $err_log = '';
        // only display the link to error log if error content isn't empty.
        if (file_exists($log_file) && file_get_contents($log_file) != '') {
            $err_log .= "<div><a target='_blank' class=\"mo-open-link-fancybox\" href=\"" . esc_url($preview_url) . "\">" . esc_html__('Error logs', 'mailoptin') . "</a></div>";
        }

        return $this->queue_progress_html($item) . $err_log;
    }

    /** @var array campaign log id => tracking totals, for the rows on this page */
    protected $tracking_stats = [];

    /**
     * Whether a campaign went to a built-in list, so it has opens and clicks to report.
     */
    protected function has_report($campaign_log_id)
    {
        return ($this->tracking_stats[(int)$campaign_log_id]['sent'] ?? 0) > 0;
    }

    public function column_engagement($item)
    {
        $campaign_log_id = absint($item['id']);

        if ( ! $this->has_report($campaign_log_id)) {
            return '<span class="description">&mdash;</span>';
        }

        $stats = $this->tracking_stats[$campaign_log_id];

        return sprintf(
            '<a href="%s"><strong>%s%%</strong> %s · <strong>%s%%</strong> %s</a>',
            esc_url(Campaign_Report::url($campaign_log_id)),
            esc_html(number_format_i18n($stats['openers'] / $stats['sent'] * 100, 1)),
            esc_html__('opened', 'mailoptin'),
            esc_html(number_format_i18n($stats['clickers'] / $stats['sent'] * 100, 1)),
            esc_html__('clicked', 'mailoptin')
        );
    }

    /**
     * Status, plus live progress for campaigns sent through the send queue.
     *
     * @param array $item
     *
     * @return string
     */
    protected function queue_progress_html($item)
    {
        $counts = SendQueueRepository::counts(absint($item['id']));
        $total  = array_sum($counts);

        // Nothing queued (older logs): the stored status, in words.
        if (0 === $total) {
            $words = ['processed' => __('Completed', 'mailoptin'), 'failed' => __('Failed', 'mailoptin'), 'draft' => __('Draft', 'mailoptin')];

            return esc_html(isset($words[$item['status']]) ? $words[$item['status']] : ucfirst((string)$item['status']));
        }

        $done    = $counts['sent'] + $counts['failed'] + $counts['skipped'];
        $percent = (int)floor($done / $total * 100);
        $labels  = [
            QueueRunner::LOG_STATUS_SENDING => sprintf(__('Sending · %d%%', 'mailoptin'), $percent),
            QueueRunner::LOG_STATUS_PAUSED  => sprintf(__('Paused · %d%%', 'mailoptin'), $percent),
            'processed'                     => __('Completed', 'mailoptin'),
        ];

        $details = sprintf(
            __('%1$s of %2$s sent', 'mailoptin'),
            number_format_i18n($counts['sent']),
            number_format_i18n($total)
        );

        if ($counts['failed'] > 0) $details .= ', ' . sprintf(_n('%s failed', '%s failed', $counts['failed'], 'mailoptin'), number_format_i18n($counts['failed']));
        if ($counts['skipped'] > 0) $details .= ', ' . sprintf(_n('%s skipped', '%s skipped', $counts['skipped'], 'mailoptin'), number_format_i18n($counts['skipped']));

        return sprintf(
            '<strong>%s</strong><div style="height:6px;background:#dcdcde;border-radius:3px;overflow:hidden;margin:4px 0;max-width:180px"><div style="height:100%%;width:%d%%;background:#00a32a"></div></div><span style="color:#646970">%s</span>',
            esc_html($labels[$item['status']] ?? $item['status']),
            $percent,
            esc_html($details)
        );
    }

    /**
     * Column for campaign status
     *
     * @param array $item
     *
     * @return mixed
     */
    public function column_date_time($item)
    {
        return $item['status_time'];
    }

    /**
     * Returns an associative array containing the bulk action
     *
     * @return array
     */
    public function get_bulk_actions()
    {
        $actions = array(
            'bulk-delete'     => __('Delete', 'mailoptin'),
            'bulk-delete-all' => __('Delete All Log', 'mailoptin'),
        );

        return $actions;
    }

    /**
     * Handles data query and filter, sorting, and pagination.
     */
    public function prepare_items()
    {
        $this->_column_headers = $this->get_column_info();
        /** Process bulk action */
        $this->process_bulk_action();
        $per_page     = $this->get_items_per_page('campaign_log_per_page', 10);
        $current_page = $this->get_pagenum();
        $total_items  = self::record_count();
        $this->set_pagination_args(array(
            'total_items' => $total_items, //WE have to calculate the total number of items
            'per_page'    => $per_page //WE have to determine how many items to show on a page
        ));

        $this->items = $this->get_campaign_log($per_page, $current_page);

        // One query for the page, not several per row.
        if (\MailOptin\Core\Repositories\CampaignActivityRepository::is_ready()) {
            $this->tracking_stats = \MailOptin\Core\Repositories\CampaignActivityRepository::stats_for(wp_list_pluck((array)$this->items, 'id'));
        }
    }


    /**
     * Process bulk action.
     */
    public function process_bulk_action()
    {
        // bail if user is not an admin or without admin privileges.
        if ( ! \MailOptin\Core\current_user_has_privilege()) return;

        if ('delete' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = esc_attr($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mo_delete_campaign_log')) {
                wp_nonce_ays('mo_delete_campaign_log');
            } else {
                self::delete_a_campaign_log(absint($_GET['campaign-log-id']));
                // esc_url_raw() is used to prevent converting ampersand in url to "#038;"
                // add_query_arg() return the current url
                \MailOptin\Core\do_admin_redirect(MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE);
            }
        }

        if ('resend' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = esc_attr($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mo_resend_failed_campaign')) {
                wp_nonce_ays('mo_resend_failed_campaign');
            } else {
                self::resend_email_campaign(absint($_GET['campaign-log-id']));
                // esc_url_raw() is used to prevent converting ampersand in url to "#038;"
                // add_query_arg() return the current url
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE));
            }
        }

        if (in_array($this->current_action(), ['pause', 'resume'], true)) {
            $campaign_log_id = absint($_GET['campaign-log-id'] ?? 0);

            check_admin_referer('mo_' . $this->current_action() . '_campaign_' . $campaign_log_id);

            'pause' === $this->current_action()
                ? QueueRunner::get_instance()->pause($campaign_log_id)
                : QueueRunner::get_instance()->resume($campaign_log_id);

            \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_CAMPAIGN_LOG_SETTINGS_PAGE));

            return;
        }

        /**
         * @see WP_List_Table::display_tablenav()
         */
        if ('bulk-delete' === $this->current_action()) {
            check_admin_referer('bulk-campaign_logs');
            $delete_ids = array_map('absint', $_POST['bulk-delete']);
            // loop over the array of record IDs and delete them
            foreach ($delete_ids as $id) {
                self::delete_a_campaign_log($id);
            }
            \MailOptin\Core\do_admin_redirect(esc_url_raw(add_query_arg()));
        }

        /**
         * @see WP_List_Table::display_tablenav()
         */
        if ('bulk-delete-all' === $this->current_action()) {
            check_admin_referer('bulk-campaign_logs');
            self::delete_all_campaign_log();
            \MailOptin\Core\do_admin_redirect(esc_url_raw(add_query_arg()));
        }
    }

    /**
     * @return Campaign_Log_List
     */
    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self($GLOBALS['wpdb']);
        }

        return $instance;
    }
}