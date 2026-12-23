<?php

namespace MailOptin\Core\Admin\SettingsPage;

use MailOptin\Core\Core;
use MailOptin\Core\Repositories\EmailCampaignMeta;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;

if ( ! class_exists('WP_List_Table')) {
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}

class Email_Campaign_List extends \WP_List_Table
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
        $this->table = $this->wpdb->prefix . Core::email_campaigns_table_name;
        parent::__construct(array(
                'singular' => __('email_campaign', 'mailoptin'), //singular name of the listed records
                'plural'   => __('email_campaigns', 'mailoptin'), //plural name of the listed records
                'ajax'     => false //does this table support ajax?
            )
        );
    }

    /**
     * Retrieve campaigns data from the database
     *
     * @param int $per_page
     * @param int $current_page
     * @param string $campaign_type
     *
     * @return mixed
     */
    public function get_email_campaigns($per_page, $current_page = 1, $campaign_type = '')
    {
        $per_page     = absint($per_page);
        $current_page = absint($current_page);

        $offset = ($current_page - 1) * $per_page;
        $sql    = "SELECT * FROM {$this->table}";
        $args   = [];

        if ( ! empty($campaign_type)) {
            $sql    .= "  WHERE campaign_type = %s";
            $args[] = sanitize_text_field($campaign_type);

        } else {
            $sql .= sprintf("  WHERE campaign_type IN ('%s', '%s')",
                ER::NEW_PUBLISH_POST,
                ER::POSTS_EMAIL_DIGEST
            );
        }

        $sql .= "  ORDER BY id DESC";

        $sql .= " LIMIT %d";

        $args[] = $per_page;

        if ($current_page > 1) {
            $sql    .= "  OFFSET %d";
            $args[] = $offset;
        }

        return $this->wpdb->get_results(
            $this->wpdb->prepare($sql, $args),
            'ARRAY_A'
        );
    }


    /**
     * Delete a campaign record.
     *
     * @param int $email_campaign_id campaign ID
     */
    public function delete_email_campaign($email_campaign_id)
    {
        ER::delete_campaign_by_id($email_campaign_id);

        // remove the campaign meta data.
        ER::delete_settings_by_id($email_campaign_id);

        EmailCampaignMeta::delete_all_meta_data($email_campaign_id);
    }

    /**
     * Returns the count of records in the database.
     *
     * @return null|string
     */
    public function record_count($campaign_type)
    {
        global $wpdb;
        $sql = "SELECT COUNT(*) FROM $this->table";
        if ( ! empty($campaign_type)) {
            $campaign_type = esc_sql($campaign_type);
            $sql           .= "  WHERE campaign_type = '$campaign_type'";
        } else {
            $campaign_type = esc_sql($campaign_type);
            $sql           .= sprintf("  WHERE campaign_type IN ('%s', '%s')",
                ER::NEW_PUBLISH_POST,
                ER::POSTS_EMAIL_DIGEST
            );
        }

        return $wpdb->get_var($sql);
    }

    /**
     * Generate URL to delete email campaign.
     *
     * @param int $item_id
     *
     * @return string
     */
    public static function _campaign_delete_url($item_id)
    {
        $delete_nonce = wp_create_nonce('mailoptin_delete_email_campaign');

        return add_query_arg(
            [
                'action'            => 'delete',
                'email-campaign-id' => absint($item_id),
                '_wpnonce'          => $delete_nonce
            ],
            MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * Generate URL to clone email campaign.
     *
     * @param int $item_id
     *
     * @return string
     */
    public static function _campaign_clone_url($item_id)
    {
        $clone_nonce = wp_create_nonce('mailoptin_clone_email_campaign');

        return add_query_arg(
            [
                'action'            => 'clone',
                'email-campaign-id' => absint($item_id),
                '_wpnonce'          => $clone_nonce
            ],
            MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * Generate URL to customize email campaign.
     *
     * @param int $item_id
     *
     * @return string
     */
    public static function _campaign_customize_url($item_id)
    {
        return add_query_arg(
            apply_filters('mo_email_campaign_customize_url', array(
                    'mailoptin_email_campaign_id' => $item_id,
                )
            ),
            admin_url('customize.php')
        );
    }

    /**
     * Whether the list shows its first screen instead of the table: nothing in it at all.
     */
    public function shows_empty_state()
    {
        return 0 === (int)$this->record_count('');
    }

    /**
     * With no post notifications at all, a first screen with the two kinds to start from.
     */
    public function display()
    {
        if ($this->shows_empty_state()) {
            echo self::empty_state();

            return;
        }

        parent::display();
    }

    public static function empty_state()
    {
        $url = function ($type) {
            return add_query_arg(['view' => 'add-new-email-automation', 'type' => $type], MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_PAGE);
        };

        return \MailOptin\Core\Admin\EmptyState::render([
            'icon'  => 'email',
            'title' => __('Email subscribers when you publish', 'mailoptin'),
            'text'  => __('Send each new post as it goes live, or a round-up of new posts every day, week or month.', 'mailoptin'),
            'cards' => [
                ['label' => __('New post alert', 'mailoptin'), 'sub' => __('One email per post', 'mailoptin'), 'url' => $url(ER::NEW_PUBLISH_POST)],
                [
                    'label' => __('Posts digest', 'mailoptin'),
                    'sub'   => __('A round-up on a schedule', 'mailoptin'),
                    'url'   => $url(ER::POSTS_EMAIL_DIGEST),
                    'pro'   => apply_filters('mailoptin_enable_post_email_digest', false) ? false : \MailOptin\Core\Admin\UI::upgrade_badge(),
                ],
            ],
        ]);
    }

    /** Text displayed when no email campaign is available */
    public function no_items()
    {
        printf(
            __('No email automation is currently available. %sConsider creating one%s', 'mailoptin'),
            '<a href="' . add_query_arg('view', 'add-new-email-automation', MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_PAGE) . '">',
            '</a>'
        );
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
            '<input type="checkbox" name="email_campaign_ids[]" value="%s" />', esc_attr($item['id'])
        );
    }

    /**
     * Method for name column
     *
     * @param array $item an array of DB data
     *
     * @return string
     */
    function column_name($item)
    {
        $email_campaign_id = absint($item['id']);

        $customize_url = self::_campaign_customize_url($email_campaign_id);

        $name = sprintf('<strong><a class="row-title" href="%s">%s</a></strong>', esc_url($customize_url), esc_html($item['name']));

        // Edit first, Delete last, as in WordPress's own lists; they used to be three coloured icon buttons.
        $actions = [
            'edit'   => sprintf('<a href="%s">%s</a>', esc_url($customize_url), esc_html__('Edit', 'mailoptin')),
            'clone'  => sprintf('<a href="%s">%s</a>', esc_url(self::_campaign_clone_url($email_campaign_id)), esc_html__('Duplicate', 'mailoptin')),
            'delete' => sprintf('<a class="mo-delete-prompt" href="%s">%s</a>', esc_url(self::_campaign_delete_url($email_campaign_id)), esc_html__('Delete', 'mailoptin')),
        ];

        if (ER::POSTS_EMAIL_DIGEST === ($item['campaign_type'] ?? '') && Digest_Send_Page::is_enabled()) {
            $actions = ['send_now' => sprintf('<a href="%s">%s</a>', esc_url(Digest_Send_Page::url($email_campaign_id)), __('Send now', 'mailoptin'))] + $actions;
        }

        return $name . $this->row_actions($actions);
    }

    /**
     * Method for activated column
     *
     * @param array $item an array of DB data
     *
     * @return string
     */
    public function column_activated($item)
    {
        $email_campaign_id = absint($item['id']);

        $input_value = ER::is_campaign_active($email_campaign_id) ? 'yes' : 'no';
        $checked     = ($input_value == 'yes') ? 'checked="checked"' : null;

        $switch = sprintf(
            '<input data-mo-automation-id="%1$s" id="mo-automation-activate-switch-%1$s" type="checkbox" class="mo-automation-activate-switch tgl tgl-light" value="%2$s" %3$s />',
            $email_campaign_id,
            $input_value,
            $checked
        );

        $switch .= sprintf(
            '<label for="mo-automation-activate-switch-%1$s" style="margin:auto;" class="tgl-btn"><span class="screen-reader-text">%2$s</span></label>',
            $email_campaign_id,
            esc_html(sprintf(__('Send "%s"', 'mailoptin'), $item['name']))
        );

        return $switch;
    }

    /**
     * When a digest next goes out, and how many posts it would carry now.
     */
    public function column_next_send($item)
    {
        if (ER::POSTS_EMAIL_DIGEST !== ($item['campaign_type'] ?? '')) return '&mdash;';

        $email_campaign_id = absint($item['id']);

        // Without the plan for it, digests don't go out: say so, where the date was.
        if ( ! Digest_Send_Page::is_enabled()) {
            $name = \MailOptin\Core\Admin\UI::upgrade_name();

            return \MailOptin\Core\Admin\UI::badge(ER::is_campaign_active($email_campaign_id) ? __('Paused', 'mailoptin') : __('Not activated', 'mailoptin'), 'warn') . '<br>' .
                   sprintf(
                       esc_html__('Posts digests need %s.', 'mailoptin'),
                       '<a target="_blank" href="' . esc_url('https://mailoptin.io/pricing/?utm_source=wp_dashboard&utm_medium=upgrade&utm_campaign=digest_paused') . '">' . esc_html($name) . '</a>'
                   );
        }

        $digest            = \MailOptin\Core\EmailCampaigns\PostsEmailDigest\PostsEmailDigest::get_instance();
        $waiting           = Digest_Send_Page::waiting_count($email_campaign_id);
        $waiting_html      = \MailOptin\Core\Admin\UI::badge(sprintf(_n('%s post waiting', '%s posts waiting', $waiting, 'mailoptin'), number_format_i18n($waiting)), $waiting ? 'info' : '');

        if ($digest->is_manual_only($email_campaign_id)) {
            return esc_html__('When you send it', 'mailoptin') . '<br>' . $waiting_html;
        }

        if ( ! ER::is_campaign_active($email_campaign_id)) {
            return esc_html__('Not activated', 'mailoptin') . '<br>' . $waiting_html;
        }

        $next = $digest->next_unskipped_at($email_campaign_id);

        if ( ! $next) return '&mdash;';

        return esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next->getTimestamp())) . '<br>' . $waiting_html;
    }

    /**
     * Display campaign type data and any other data.
     *
     * @param object $item
     * @param string $column_name
     *
     * @return string
     */
    public function column_default($item, $column_name)
    {
        return ER::get_type_name(
            sanitize_text_field($item[$column_name])
        );
    }

    /**
     *  Associative array of columns
     *
     * @return array
     */
    /** The name WordPress folds the row under on phones. */
    protected function get_default_primary_column_name()
    {
        return 'name';
    }

    public function get_columns()
    {
        $columns = array(
            'cb'            => '<input type="checkbox">',
            'name'          => __('Email', 'mailoptin'),
            'campaign_type' => __('Type', 'mailoptin'),
            'next_send'     => __('Next send', 'mailoptin'),
            'activated'     => __('Status', 'mailoptin'),
        );

        return $columns;
    }

    /**
     * Returns an associative array containing the bulk action
     *
     * @return array
     */
    public function get_bulk_actions()
    {
        $actions = array(
            'bulk-delete' => __('Delete', 'mailoptin'),
        );

        return $actions;
    }

    /**
     * Handles data query and filter, sorting, and pagination.
     */
    public function prepare_items()
    {
        /** Process bulk action */
        $this->process_actions();

        $campaign_type = isset($_GET['page']) && $_GET['page'] == MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_SLUG && ! empty($_GET['type']) ? sanitize_text_field($_GET['type']) : '';

        if (isset($_POST['mo_email_automations_filter'])) {
            check_admin_referer('wp-csa-nonce', 'wp_csa_nonce');
            $campaign_type = sanitize_text_field($_POST['mo_email_automations_filter']);
        }

        $this->_column_headers = $this->get_column_info();
        $per_page              = $this->get_items_per_page('email_campaign_per_page', 15);
        $current_page          = $this->get_pagenum();
        $total_items           = $this->record_count($campaign_type);
        $this->set_pagination_args(array(
                'total_items' => $total_items, //WE have to calculate the total number of items
                'per_page'    => $per_page //WE have to determine how many items to show on a page
            )
        );

        $this->items = $this->get_email_campaigns($per_page, $current_page, $campaign_type);
    }

    public function extra_tablenav($which)
    {
        if ($which != 'top') return;
        $selected_option = isset($_POST['mo_email_automations_filter']) ? sanitize_text_field($_POST['mo_email_automations_filter']) : '';
        ?>
        <div class="alignleft actions bulkactions">
            <label for="mo-listing-filter" class="screen-reader-text">
                <?php _e('Filter email automation by', 'mailoptin'); ?>
            </label>
            <select name="mo_email_automations_filter" id="mo-listing-filter">
                <option value="">
                    <?php _e('All types', 'mailoptin'); ?>
                </option>
                <option value="<?= ER::NEW_PUBLISH_POST; ?>" <?php selected(ER::NEW_PUBLISH_POST, $selected_option); ?>>
                    <?= ER::get_type_name(ER::NEW_PUBLISH_POST) ?>
                </option>
                <option value="<?= ER::POSTS_EMAIL_DIGEST; ?>" <?php selected(ER::POSTS_EMAIL_DIGEST, $selected_option); ?>>
                    <?= ER::get_type_name(ER::POSTS_EMAIL_DIGEST) ?>
                </option>
            </select>
            <input type="submit" class="button action" value="<?php esc_attr_e('Filter', 'mailoptin'); ?>">
        </div>
        <?php
    }

    public function process_actions($email_type = '')
    {
        // bail if user is not an admin or without admin privileges.
        if ( ! \MailOptin\Core\current_user_has_privilege()) {
            return;
        }

        $redirect_url = MAILOPTIN_EMAIL_CAMPAIGNS_SETTINGS_PAGE;

        $email_campaign_id   = @absint($_GET['email-campaign-id']);
        $email_campaign_type = ER::get_email_campaign_type($email_campaign_id);

        if ($email_campaign_type == ER::NEWSLETTER) {
            $redirect_url = add_query_arg('view', MAILOPTIN_EMAIL_NEWSLETTERS_SETTINGS_SLUG, $redirect_url);
        }

        if ('delete' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = esc_attr($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_delete_email_campaign')) {
                wp_nonce_ays('mailoptin_delete_email_campaign');
            } else {
                self::delete_email_campaign($email_campaign_id);
                // esc_url_raw() is used to prevent converting ampersand in url to "#038;"
                // add_query_arg() return the current url
                \MailOptin\Core\do_admin_redirect(esc_url_raw($redirect_url));
            }
        }

        if ('clone' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = esc_attr($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_clone_email_campaign')) {
                wp_nonce_ays('mailoptin_clone_email_campaign');
            } else {
                (new CloneEmailCampaign($email_campaign_id))->forge();
                \MailOptin\Core\do_admin_redirect(esc_url_raw($redirect_url));
            }
        }

        if ('bulk-delete' === $this->current_action()) {
            $action = 'email_campaigns';
            if ($email_type == ER::NEWSLETTER) {
                $action = 'newsletters';
            }
            check_admin_referer('bulk-' . $action);
            $delete_ids = array_map('absint', (array)($_POST['email_campaign_ids'] ?? []));
            // loop over the array of record IDs and delete them
            foreach ($delete_ids as $id) {
                self::delete_email_campaign($id);
            }
            \MailOptin\Core\do_admin_redirect(esc_url_raw(add_query_arg()));
        }
    }

    /**
     * @return Email_Campaign_List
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