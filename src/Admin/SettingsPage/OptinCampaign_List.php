<?php

namespace MailOptin\Core\Admin\SettingsPage;

use MailOptin\Core\Admin\UI;

use MailOptin\Core\Core;
use MailOptin\Core\Repositories\OptinCampaignMeta;
use MailOptin\Core\Repositories\OptinCampaignsRepository;
use MailOptin\Core\Repositories\OptinCampaignStat;
use MailOptin\Core\Repositories\OptinThemesRepository;

if ( ! class_exists('WP_List_Table')) {
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}

class OptinCampaign_List extends \WP_List_Table
{
    private $table;

    /** @var \wpdb */
    private $wpdb;

    /** @var array */
    private $lite_optin_types_support;

    /** @var array */
    private $lite_themes;

    /** @var array */
    private $fqn_lite_themes;

    /**
     * Class constructor
     */
    public function __construct($wpdb)
    {
        $this->lite_themes = OptinThemesRepository::free_themes();

        $this->lite_optin_types_support = array_unique(array_reduce($this->lite_themes, function ($carry, $item) {
            $carry[] = $item['optin_type'];

            return $carry;
        }));

        foreach ($this->lite_themes as $lite_theme) {
            $this->fqn_lite_themes[] = $lite_theme['optin_type'] . '/' . $lite_theme['optin_class'];
        }

        $this->wpdb  = $wpdb;
        $this->table = $this->wpdb->prefix . Core::optin_campaigns_table_name;
        parent::__construct(array(
                'singular' => __('optin_form', 'mailoptin'), //singular name of the listed records
                'plural'   => __('optin_forms', 'mailoptin'), //plural name of the listed records
                'ajax'     => false //does this table support ajax?
            )
        );
    }

    public function get_optin_classes_by_type($optin_type)
    {
        return array_reduce($this->lite_themes, function ($carry, $item) use ($optin_type) {
            if ($item['optin_type'] == $optin_type) {
                $carry[] = $item['optin_class'];
            }

            return $carry;
        });
    }

    /**
     * Retrieve optin forms data from the database
     *
     * @param int $per_page
     * @param int $current_page
     * @param string $optin_type
     *
     * @return mixed
     */
    public function get_optin_campaign($per_page, $current_page = 1, $optin_type = '')
    {
        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM') && ! empty($optin_type) && ! in_array($optin_type, $this->lite_optin_types_support)) {
            return [];
        }

        $per_page     = absint($per_page);
        $current_page = absint($current_page);
        $optin_type   = sanitize_text_field($optin_type);

        $offset = ($current_page - 1) * $per_page;
        $sql    = "SELECT * FROM $this->table WHERE " . $this->not_a_variant();
        $args   = [];

        if ( ! empty($optin_type)) {
            $sql    .= " AND optin_type = %s";
            $args[] = $optin_type;

            // if this is lite and ofcourse $optin_type is specified.
            if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM')) {
                $_lite_optin_classes = "('" . implode("','", $this->get_optin_classes_by_type($optin_type)) . "')";
                $sql                 .= " AND optin_class IN $_lite_optin_classes";
            }
        }

        // if this is lite and $optin_type is not specified. That is "All" optin needed to be fetched regardless of type.
        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM') && empty($optin_type)) {
            $_lite_themes = "('" . implode("','", $this->fqn_lite_themes) . "')";

            $sql .= " AND CONCAT_WS('/', optin_type,optin_class) IN $_lite_themes";
        }

        $sql .= " ORDER BY id DESC";

        $args[] = $per_page;

        $sql .= " LIMIT %d";
        if ($current_page > 1) {
            $args[] = $offset;
            $sql    .= "  OFFSET %d";
        }

        return $this->wpdb->get_results(
            $this->wpdb->prepare($sql, $args),
            'ARRAY_A'
        );
    }

    /** The other versions in a split test are listed under their campaign, and not counted. */
    protected function not_a_variant()
    {
        return "id NOT IN (SELECT optin_campaign_id FROM {$this->wpdb->prefix}mo_optin_campaignmeta WHERE meta_key = 'split_test_parent' AND meta_value > 0)";
    }

    /**
     * How many campaigns each type tab lists, counted the way get_optin_campaign() lists them
     * (on Lite, only campaigns on Lite templates). One query for all tabs.
     *
     * @return int[] ['' => all, 'lightbox' => n, ...]
     */
    public function type_counts()
    {
        $rows = (array)$this->wpdb->get_results("SELECT optin_type, optin_class, COUNT(*) AS n FROM $this->table WHERE " . $this->not_a_variant() . " GROUP BY optin_type, optin_class", 'ARRAY_A');

        $counts = ['' => 0];
        foreach ($rows as $row) {
            if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM') && ! in_array($row['optin_type'] . '/' . $row['optin_class'], $this->fqn_lite_themes, true)) continue;

            $counts['']                 += (int)$row['n'];
            $counts[$row['optin_type']] = (isset($counts[$row['optin_type']]) ? $counts[$row['optin_type']] : 0) + (int)$row['n'];
        }

        return $counts;
    }

    /**
     * Returns the count of records in the database.
     *
     * @param string $optin_type
     *
     * @return null|string
     */
    public function record_count($optin_type = '')
    {
        global $wpdb;

        $optin_type = sanitize_text_field($optin_type);

        $sql = "SELECT COUNT(*) FROM $this->table";
        if ( ! empty($optin_type)) {
            $optin_type = esc_sql($optin_type);
            $sql        .= "  WHERE optin_type = %s";
            $sql = $wpdb->prepare($sql, $optin_type);
        }

        return $wpdb->get_var($sql);
    }

    /**
     * Clear browser cookie of an optin campaign.
     *
     * @param $optin_campaign_id
     */
    public static function clear_cookie($optin_campaign_id)
    {
        $optin_campaign_uuid = OptinCampaignsRepository::get_optin_campaign_uuid($optin_campaign_id);
        // on multisite COOKIE_DOMAIN is prefixed with . eg .mailoptin.io
        // js cookie set cookie with the domain name eg mailoptin.io hence this
        $cookie_domain = COOKIE_DOMAIN;
        if (substr($cookie_domain, 0, 1) == '.') {
            $cookie_domain = substr($cookie_domain, 1);
        }

        setcookie("mo_$optin_campaign_uuid", '', 1, COOKIEPATH, $cookie_domain, false);
        setcookie("mo_success_$optin_campaign_uuid", '', 1, COOKIEPATH, $cookie_domain, false);

        do_action('mo_optin_after_clear_cookie', $optin_campaign_id, $optin_campaign_uuid);
    }

    /**
     * Generate URL to delete optin campaign.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function _optin_campaign_delete_url($optin_campaign_id)
    {
        $delete_nonce = wp_create_nonce('mailoptin_delete_optin_campaign');

        return add_query_arg(
            [
                'action'         => 'delete',
                'optin-campaign' => absint($optin_campaign_id),
                '_wpnonce'       => $delete_nonce
            ],
            MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * Generate URL to enable optin campaign test mode.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function _optin_campaign_enable_test_mode($optin_campaign_id)
    {
        $enable_test_mode_nonce = wp_create_nonce('mailoptin_enable_test_mode');

        return add_query_arg(
            [
                'action'         => 'enable_test_mode',
                'optin-campaign' => absint($optin_campaign_id),
                '_wpnonce'       => $enable_test_mode_nonce
            ],
            MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * Generate URL to disable optin campaign test mode.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function _optin_campaign_disable_test_mode($optin_campaign_id)
    {
        $disable_test_mode_nonce = wp_create_nonce('mailoptin_disable_test_mode');

        return add_query_arg(
            [
                'action'         => 'disable_test_mode',
                'optin-campaign' => absint($optin_campaign_id),
                '_wpnonce'       => $disable_test_mode_nonce
            ],
            MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * Generate URL to clear cookies
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function _optin_campaign_clear_cookies_url($optin_campaign_id)
    {
        $nonce = wp_create_nonce('mailoptin_clear_cookies');

        return add_query_arg(
            [
                'action'         => 'clear_cookies',
                'optin-campaign' => absint($optin_campaign_id),
                '_wpnonce'       => $nonce
            ],
            MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * Generate URL to optin campaign statistic.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function _optin_campaign_reset_stat_url($optin_campaign_id)
    {
        $nonce = wp_create_nonce('mailoptin_reset_stat_campaign');

        return add_query_arg(
            [
                'action'         => 'reset_stat',
                'optin-campaign' => absint($optin_campaign_id),
                '_wpnonce'       => $nonce
            ],
            MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * URL to clone optin campaign
     *
     * @param int $optin_campaign_id
     *
     * @return mixed
     */
    public static function _optin_campaign_clone_url($optin_campaign_id)
    {
        $nonce = wp_create_nonce('mailoptin_clone_optin_campaign');

        return add_query_arg(
            [
                'action'         => 'clone',
                'optin-campaign' => absint($optin_campaign_id),
                '_wpnonce'       => $nonce
            ],
            MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE
        );
    }

    /**
     * URL to customize optin campaign
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function _optin_campaign_customize_url($optin_campaign_id)
    {
        return add_query_arg(
            apply_filters('mo_optin_campaign_customize_url', ['mailoptin_optin_campaign_id' => $optin_campaign_id]),
            admin_url('customize.php')
        );
    }

    /**
     * Whether the list shows its first screen instead of the table: nothing in it at all. On the free
     * plan, Premium-type optins left from an earlier licence aren't listed, so they don't count.
     */
    public function shows_empty_state()
    {
        global $wpdb;

        if ( ! empty($_GET['optin-type'])) return false;

        if (defined('MAILOPTIN_DETACH_LIBSODIUM')) return 0 === (int)$this->record_count();

        $in = implode(',', array_fill(0, count($this->fqn_lite_themes), '%s'));

        return 0 === (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $this->table WHERE CONCAT_WS('/', optin_type, optin_class) IN ($in)", array_values($this->fqn_lite_themes)));
    }

    /**
     * With no optins at all, a first screen saying what optins are and how to start, instead of an empty
     * table. A type filter with nothing in it keeps the table and its short message.
     */
    public function display()
    {
        if ($this->shows_empty_state()) {
            echo self::empty_state($this->lite_optin_types_support);

            return;
        }

        parent::display();
    }

    /**
     * @param string[] $free_types optin types available without Premium
     */
    public static function empty_state($free_types)
    {
        $premium = defined('MAILOPTIN_DETACH_LIBSODIUM');
        $url     = function ($type) {
            return add_query_arg(['view' => 'add-new-optin', 'optin-type' => $type], MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE);
        };

        $cards = [];
        foreach (
            [
                'lightbox' => __('Lightbox popup', 'mailoptin'),
                'inpost'   => __('In-post form', 'mailoptin'),
                'sidebar'  => __('Sidebar form', 'mailoptin'),
                'slidein'  => __('Slide-in', 'mailoptin'),
                'bar'      => __('Notification bar', 'mailoptin'),
            ] as $type => $label
        ) {
            $cards[] = ['label' => $label, 'url' => $url($type), 'shape' => $type, 'pro' => ! $premium && ! in_array($type, (array)$free_types, true)];
        }

        return \MailOptin\Core\Admin\EmptyState::render([
            'icon'    => 'optin',
            'title'   => __('Start collecting email addresses', 'mailoptin'),
            'text'    => __('Optins are the popups, slide-ins, bars and forms that ask visitors to subscribe. Pick a type to start; you can change everything after.', 'mailoptin'),
            'cards'   => $cards,
            'buttons' => [['label' => __('Create an optin', 'mailoptin'), 'url' => add_query_arg('view', 'add-new-optin', MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE), 'primary' => true]],
        ]);
    }

    /**
     * Text displayed when no email optin form is available
     */
    public function no_items()
    {
        $optin_type = isset($_GET['optin-type']) ? sanitize_text_field($_GET['optin-type']) : '';

        if (empty($optin_type)) {
            printf(
                __('No campaign is currently available. %sConsider creating one%s', 'mailoptin'),
                '<a href="' . add_query_arg('view', 'add-new-optin', MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE) . '">',
                '</a>'
            );

            return;
        }

        if (defined('MAILOPTIN_DETACH_LIBSODIUM') || in_array($optin_type, $this->lite_optin_types_support)) {
            printf(
                __('No campaign is currently available for this optin type. %sConsider creating one%s', 'mailoptin'),
                '<a href="' . add_query_arg('view', 'add-new-optin', MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE) . '">',
                '</a>'
            );

            return;
        }

        $optin_type = \MailOptin\Core\Admin\UI::optin_type_label($optin_type);

        printf(
            /* translators: 1: a campaign type, e.g. "Slide-in", 2: link to MailOptin Premium */
            __('%1$s campaigns need %2$s.', 'mailoptin'),
            esc_html($optin_type),
            '<a href="https://mailoptin.io/pricing/?utm_source=wp_dashboard&utm_medium=upgrade&utm_campaign=optin_themes_not_found" target="_blank">MailOptin Premium</a>'
        );
    }

    /**
     * Generates content for a single row of the table
     *
     * @param object $item The current item
     */
    public function single_row($item)
    {
        $optin_campaign_id = absint($item['id']);

        // if this optin has a child optin as ab split test variant, add them beneath the parent.
        $variant_ids = OptinCampaignsRepository::get_split_test_variant_ids($optin_campaign_id);

        $class = OptinCampaignsRepository::is_test_mode($optin_campaign_id) ? 'mo-test-mode' : '';

        echo "<tr class='$class'>";
        $this->single_row_columns($item);
        echo '</tr>';

        if ( ! empty($variant_ids)) {
            foreach ($variant_ids as $variant_id) {
                $item = OptinCampaignsRepository::get_optin_campaign_by_id($variant_id);
                echo "<tr class='$class mo-is-split-test'>";
                $this->single_row_columns($item);
                echo '</tr>';
            }

            $this->split_test_actions_row($optin_campaign_id);
        }
    }

    public function split_test_actions_row($optin_campaign_id)
    {
        $pause_class = '';
        if (OptinCampaignsRepository::is_split_test_active($optin_campaign_id)) {
            $pause_start_label  = __('Pause Test', 'mailoptin');
            $pause_start_action = 'pause';
        } else {
            $pause_start_label  = __('Start Test', 'mailoptin');
            $pause_start_action = 'start';
            $pause_class        = ' mo-split-test-action-paused ';
        }
        ?>
        <tr class="mo-split-test-actions">
            <td></td>
            <td class="colspanchange" colspan="<?php echo max(1, $this->get_column_count() - 1); ?>">
                <div class="mo-split-test-buttons">
                    <a href="#" class="mo-split-test-add-variant mo-split-test-action-button" data-parent-optin-id="<?php echo $optin_campaign_id; ?>"><?php _e('Add Variant', 'mailoptin'); ?></a>
                    <a href="#" class="mo-split-test-pause-start mo-split-test-action-button<?php echo $pause_class; ?>" data-split-test-action="<?php echo $pause_start_action; ?>" data-parent-id="<?php echo $optin_campaign_id; ?>"><?php echo $pause_start_label; ?></a>
                    <img class="mo-spinner" id="mo-split-pause-spinner" style="display:none" alt="" src="<?php echo admin_url('images/spinner.gif'); ?>"/>
                    <a href="#" class="mo-split-test-end-select-winner mo-split-test-action-button" data-parent-id="<?php echo $optin_campaign_id; ?>"><?php _e('End & Pick Winner', 'mailoptin'); ?></a>
                    <img class="mo-spinner" id="mo-split-end-winner-spinner" style="display:none" alt="" src="<?php echo admin_url('images/spinner.gif'); ?>"/>
                </div>
            </td>
        </tr>
        <?php
    }

    /**
     *  Associative array of columns
     *
     * @return array
     */
    public function get_columns()
    {
        // The keys stay as they were, so add-ons that add or read columns keep working.
        $columns = array(
            'cb'         => '<input type="checkbox" />',
            'name'       => __('Campaign', 'mailoptin'),
            'activated'  => __('Status', 'mailoptin'),
            'impression' => __('Views', 'mailoptin'),
            'conversion' => __('Subscribers', 'mailoptin'),
            'percent'    => __('Rate', 'mailoptin'),
        );

        // Add-ons add columns here and fill them through mo_optin_campaign_column_value.
        return (array)apply_filters('mailoptin_optin_campaign_list_columns', $columns);
    }

    /** A class that doesn't depend on a translated string, for styling. */
    protected function get_table_classes()
    {
        return array_merge(parent::get_table_classes(), ['mo-optin-list']);
    }

    /** The name WordPress folds the row under on phones. */
    protected function get_default_primary_column_name()
    {
        return 'name';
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
            '<input type="checkbox" name="optin_campaign_id[]" value="%s" />', esc_attr($item['id'])
        );
    }

    /**
     * Method for name column
     *
     * @param array $item an array of DB data
     *
     * @return string
     */
    public function column_name($item)
    {
        $optin_campaign_id = absint($item['id']);
        $customize_url     = $this->_optin_campaign_customize_url($optin_campaign_id);

        // What it is, in muted text under the name: type, template and its ID for shortcodes.
        $meta = array_filter([
            UI::optin_type_label(isset($item['optin_type']) ? $item['optin_type'] : OptinCampaignsRepository::get_optin_campaign_type($optin_campaign_id)),
            self::template_name(isset($item['optin_class']) ? $item['optin_class'] : OptinCampaignsRepository::get_optin_campaign_class($optin_campaign_id)),
            sprintf(__('ID %s', 'mailoptin'), $item['uuid']),
        ]);

        $html = sprintf('<strong><a class="row-title" href="%s">%s</a></strong>', esc_url($customize_url), esc_html($item['name']));

        if (OptinCampaignsRepository::is_split_test_parent($optin_campaign_id)) {
            $html .= ' ' . UI::badge(__('A/B test', 'mailoptin'), 'info');
        }

        if (OptinCampaignsRepository::is_test_mode($optin_campaign_id)) {
            $html .= ' ' . UI::badge(__('Test mode', 'mailoptin'), 'warn');
        }
        if (OptinCampaignMeta::get_campaign_meta($optin_campaign_id, 'imported_from')) {
            $html .= ' ' . UI::badge(__('Imported', 'mailoptin'), 'info');
        }

        $html .= '<div class="mo-optin-meta">' . esc_html(implode(' · ', $meta)) . '</div>';

        return $html . $this->row_actions($this->row_action_links($optin_campaign_id, $customize_url));
    }

    /**
     * Edit first, Delete last; everything else from the old "…" menu in between, so the
     * mo_optin_popover_actions filter still adds to it.
     */
    protected function row_action_links($optin_campaign_id, $customize_url)
    {
        $links = ['edit' => sprintf('<a href="%s">%s</a>', esc_url($customize_url), esc_html__('Edit', 'mailoptin'))];

        foreach ($this->popover_actions($optin_campaign_id) as $key => $action) {
            $links[$key] = sprintf(
                '<a href="%s" class="%s" target="%s" data-optin-id="%d"%s>%s</a>',
                esc_url($action['href'], ['http', 'https', 'javascript']),
                esc_attr($action['class']),
                esc_attr($action['target']),
                $optin_campaign_id,
                '' !== $action['title'] ? ' title="' . esc_attr($action['title']) . '"' : '',
                esc_html($action['label'])
            );
        }

        $links['delete'] = sprintf(
            '<a class="mo-delete-prompt" href="%s">%s</a>',
            esc_url($this->_optin_campaign_delete_url($optin_campaign_id)),
            esc_html__('Delete', 'mailoptin')
        );

        return $links;
    }

    /** A template's display name from its class, e.g. "Hosta". */
    public static function template_name($optin_class)
    {
        static $names = null;

        if (null === $names) {
            $names = [];
            foreach ((array)OptinThemesRepository::get_all() as $theme) {
                if ( ! empty($theme['optin_class'])) $names[$theme['optin_class']] = $theme['name'];
            }
        }

        return isset($names[$optin_class]) ? $names[$optin_class] : '';
    }

    public function column_default($item, $column_name)
    {
        $optin_campaign_id = absint($item['id']);

        $stats = new OptinCampaignStat($optin_campaign_id);

        switch ($column_name) {
            case 'impression' :
                $value = $stats->get_impressions();
                break;
            case 'conversion' :
                $value = $stats->get_conversions();
                break;
            case 'percent' :
                $value = $stats->get_conversion_rate();
                break;
            default:
                $value = apply_filters('mo_optin_campaign_column_value', '', $item, $column_name);
                break;
        }

        return apply_filters('mo_optin_table_column', $value, $item, $column_name);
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
        $optin_campaign_id = absint($item['id']);

        if (OptinCampaignsRepository::is_split_test_variant($optin_campaign_id))
            return '';

        $input_value = OptinCampaignsRepository::is_activated($optin_campaign_id) ? 'yes' : 'no';
        $checked     = ($input_value == 'yes') ? 'checked="checked"' : null;

        $switch = sprintf(
            '<input data-mo-optin-id="%1$s" id="mo-optin-activate-switch-%1$s" type="checkbox" class="mo-optin-activate-switch tgl tgl-light" value="%3$s" %3$s />',
            $optin_campaign_id,
            $input_value,
            $checked
        );

        $switch .= sprintf(
            '<label for="mo-optin-activate-switch-%1$s" style="margin:auto;" class="tgl-btn"><span class="screen-reader-text">%2$s</span></label>',
            $optin_campaign_id,
            esc_html(sprintf(__('Show "%s" on the site', 'mailoptin'), $item['name']))
        );

        return $switch;
    }

    /** The "more" actions for a campaign, after the mo_optin_popover_actions filter. */
    public function popover_actions($optin_campaign_id)
    {
        if (OptinCampaignsRepository::is_test_mode($optin_campaign_id)) {
            $test_mode_url   = $this->_optin_campaign_disable_test_mode($optin_campaign_id);
            $test_mode_label = __('Turn off test mode', 'mailoptin');
        } else {
            $test_mode_url   = $this->_optin_campaign_enable_test_mode($optin_campaign_id);
            $test_mode_label = __('Test mode', 'mailoptin');
        }

        $actions = apply_filters('mo_optin_popover_actions', [
            'clone'         => [
                'href'  => self::_optin_campaign_clone_url($optin_campaign_id),
                'label' => __('Duplicate', 'mailoptin')
            ],
            'export'        => [
                'title' => __('Download it as a file you can import on another site', 'mailoptin'),
                'href'  => OptinCampaignImport::export_url($optin_campaign_id),
                'label' => __('Export', 'mailoptin')
            ],
            'split_test'    => [
                'title' => __('Test another version against this one', 'mailoptin'),
                'href'  => 'javascript:;',
                'label' => __('A/B test', 'mailoptin'),
                'class' => 'mo-split-test'
            ],
            'test_mode'     => [
                'title' => __('Only logged-in admins see it', 'mailoptin'),
                'href'  => $test_mode_url,
                'label' => $test_mode_label
            ],
            'reset_stat'    => [
                'title' => __('Set views and subscribers back to zero', 'mailoptin'),
                'href'  => self::_optin_campaign_reset_stat_url($optin_campaign_id),
                'label' => __('Reset stats', 'mailoptin'),
                'class' => 'mo-delete-prompt'
            ],
            'clear_cookies' => [
                'title' => __('Show it again in this browser, as if you had never closed it', 'mailoptin'),
                'href'  => self::_optin_campaign_clear_cookies_url($optin_campaign_id),
                'label' => __('Clear cookies', 'mailoptin')
            ],
        ], $optin_campaign_id);

        if (OptinCampaignsRepository::is_split_test_variant($optin_campaign_id)) {
            unset($actions['split_test']);
            unset($actions['clone']);
        }

        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM') && isset($actions['split_test'])) {
            $actions['split_test'] = [
                'title'  => __('A/B tests are part of MailOptin Premium', 'mailoptin'),
                'href'   => 'https://mailoptin.io/pricing/?utm_source=wp_dashboard&utm_medium=upgrade&utm_campaign=ab_test_popover',
                'label'  => __('A/B test', 'mailoptin'),
                'target' => '_blank',
                'class'  => 'mo-split-test-upgrade'
            ];
        }

        foreach ($actions as $key => $action) {
            $actions[$key] = wp_parse_args($action, ['href' => '', 'title' => '', 'target' => '_self', 'label' => '', 'class' => '']);
        }

        return $actions;
    }

    /** @deprecated The list shows these as row actions now; kept for add-ons that call it. */
    public function popover_action_links($optin_campaign_id)
    {
        $structure = '<ul>';
        foreach ($this->popover_actions($optin_campaign_id) as $action) {
            $structure .= sprintf(
                '<li><a href="%s" class="%s" target="%s" data-optin-id="%d" title="%s">%s</a></li>',
                esc_attr($action['href']),
                esc_attr($action['class']),
                esc_attr($action['target']),
                $optin_campaign_id,
                esc_attr($action['title']),
                esc_html($action['label'])
            );
        }

        return $structure . '</ul>';
    }

    /**
     * Returns an associative array containing the bulk action
     *
     * @return array
     */
    public function get_bulk_actions()
    {
        $actions = array(
            'bulk-export'        => __('Export', 'mailoptin'),
            'bulk-delete'        => __('Delete', 'mailoptin'),
            'bulk-clear-cookies' => __('Clear Local Cookies', 'mailoptin'),
        );

        return $actions;
    }

    /**
     * Handles data query and filter, sorting, and pagination.
     */
    public function prepare_items()
    {
        if (isset($_GET['page']) && $_GET['page'] == MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_SLUG && ! empty($_GET['optin-type'])) {
            $optin_type = sanitize_text_field($_GET['optin-type']);
        } else {
            $optin_type = '';
        }

        $this->_column_headers = $this->get_column_info();
        /** Process bulk action */
        $this->process_actions();
        $per_page     = $this->get_items_per_page('optin_forms_per_page', 15);
        $current_page = $this->get_pagenum();
        // The same count the type tabs show, so the total and pages match what the list can list (Lite included).
        $counts      = $this->type_counts();
        $total_items = isset($counts[$optin_type]) ? $counts[$optin_type] : 0;
        $this->set_pagination_args(array(
                'total_items' => $total_items, //WE have to calculate the total number of items
                'per_page'    => $per_page //WE have to determine how many items to show on a page
            )
        );

        $this->items = $this->get_optin_campaign($per_page, $current_page, $optin_type);
    }

    public function process_actions()
    {
        // Bail if user is not an admin or without admin privileges.

        if ( ! \MailOptin\Core\current_user_has_privilege()) {
            return;
        }

        $optin_campaign_id = ! empty($_GET['optin-form']) ? absint($_GET['optin-form']) : absint($_GET['optin-campaign'] ?? '');

        // Detect when a bulk action is being triggered...
        if ('delete' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_delete_optin_campaign')) {
                wp_nonce_ays('mailoptin_delete_optin_campaign');
            } else {
                OptinCampaignsRepository::delete_optin_campaign($optin_campaign_id);
                // esc_url_raw() is used to prevent converting ampersand in url to "#038;"
                // add_query_arg() return the current url
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        // Clone when the current action is clone.
        if ('clone' === $this->current_action()) {

            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_clone_optin_campaign')) {
                wp_nonce_ays('mailoptin_clone_optin_campaign');
            } else {
                (new CloneOptinCampaign($optin_campaign_id))->forge();
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        // Activate optin campaign.
        if ('activate' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_activate_optin_campaign')) {
                wp_nonce_ays('mailoptin_activate_optin_campaign');
            } else {
                OptinCampaignsRepository::activate_campaign($optin_campaign_id);
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        // Deactivate optin campaign.
        if ('deactivate' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_deactivate_optin_campaign')) {
                wp_nonce_ays('mailoptin_deactivate_optin_campaign');
            } else {
                OptinCampaignsRepository::deactivate_campaign($optin_campaign_id);
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        // Refresh optin campaign stat.
        if ('reset_stat' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_reset_stat_campaign')) {
                wp_nonce_ays('mailoptin_reset_stat_campaign');
            } else {
                (new OptinCampaignStat($optin_campaign_id))->reset_stat();
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        // Enable test mode for optin campaign.
        if ('enable_test_mode' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_enable_test_mode')) {
                wp_nonce_ays('mailoptin_enable_test_mode');
            } else {
                OptinCampaignsRepository::enable_test_mode($optin_campaign_id);
                OptinCampaignsRepository::burst_cache($optin_campaign_id);
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        // Disable test mode for optin campaign.
        if ('disable_test_mode' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_disable_test_mode')) {
                wp_nonce_ays('mailoptin_disable_test_mode');
            } else {
                OptinCampaignsRepository::disable_test_mode($optin_campaign_id);
                OptinCampaignsRepository::burst_cache($optin_campaign_id);
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        if ('clear_cookies' === $this->current_action()) {
            // In our file that handles the request, verify the nonce.
            $nonce = sanitize_text_field($_REQUEST['_wpnonce']);
            if ( ! wp_verify_nonce($nonce, 'mailoptin_clear_cookies')) {
                wp_nonce_ays('mailoptin_clear_cookies');
            } else {
                self::clear_cookie($optin_campaign_id);
                \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
            }
        }

        if ('bulk-delete' === $this->current_action()) {
            check_admin_referer('bulk-optin_forms');
            $delete_ids = array_map('absint', (array)($_POST['optin_campaign_id'] ?? []));
            // loop over the array of record IDs and delete them
            foreach ($delete_ids as $id) {
                OptinCampaignsRepository::delete_optin_campaign($id);
            }

            do_action('mo_optin_after_bulk_delete', $delete_ids);

            \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
        }

        if ('bulk-clear-cookies' === $this->current_action()) {
            check_admin_referer('bulk-optin_forms');
            $ids = array_map('absint', (array)($_POST['optin_campaign_id'] ?? []));
            // loop over the array of campaign IDs and deactivate them
            foreach ($ids as $id) {
                self::clear_cookie($id);
            }
            \MailOptin\Core\do_admin_redirect(esc_url_raw(MAILOPTIN_OPTIN_CAMPAIGNS_SETTINGS_PAGE));
        }
    }

    /**
     * @return OptinCampaign_List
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