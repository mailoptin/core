<?php

namespace MailOptin\Core\Admin\SettingsPage;

use MailOptin\Core\Repositories\CustomFieldsRepository as Fields;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;

if ( ! class_exists('WP_List_Table')) {
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}

class Subscribers_List extends \WP_List_Table
{
    /** @var array tag and custom field filters from the URL, see Subscriber_Filters */
    public $filters;

    public function __construct()
    {
        parent::__construct([
            'singular' => 'subscriber',
            'plural'   => 'subscribers',
            'ajax'     => false,
        ]);

        // Custom field columns start hidden; Screen Options turns them on.
        add_filter('default_hidden_columns', function ($hidden, $screen) {
            if ($this->screen && $screen->id === $this->screen->id) {
                $hidden = array_merge((array)$hidden, array_keys($this->field_columns()));
            }

            return $hidden;
        }, 10, 2);
    }

    /**
     * @return array column => field label
     */
    protected function field_columns()
    {
        if ( ! Subscribers_Tags_Fields::is_ready()) return [];

        $columns = [];
        foreach (Fields::all() as $field) {
            $columns['field_' . $field['id']] = $field['label'];
        }

        return $columns;
    }

    public function get_columns()
    {
        return [
            'cb'         => '<input type="checkbox" />',
            'email'      => __('Subscriber', 'mailoptin'),
            'status'     => __('Status', 'mailoptin'),
            'lists'      => __('Lists', 'mailoptin'),
        ] + (Subscribers_Tags_Fields::is_ready() ? ['tags' => __('Tags', 'mailoptin')] : []) + $this->field_columns() + [
            'source'     => __('Source', 'mailoptin'),
            'created_at' => __('Subscribed', 'mailoptin'),
        ];
    }

    protected function get_sortable_columns()
    {
        return [
            'email'      => ['email', false],
            'created_at' => ['created_at', true],
        ];
    }

    public function no_items()
    {
        if ( ! empty($_GET['s']) || ! empty($_GET['status']) || ! empty($_GET['list']) || Subscriber_Filters::is_active($this->filters)) {
            esc_html_e('No subscribers match these filters.', 'mailoptin');

            return;
        }

        esc_html_e('No subscribers yet. Connect a form to "MailOptin (built-in)" or add someone with Add New.', 'mailoptin');
    }

    public function prepare_items()
    {
        $per_page      = $this->get_items_per_page('mo_subscribers_per_page', 20);
        $this->filters = Subscriber_Filters::from_request($_GET);

        $result = Subscribers::query($this->filters + [
            'status'   => sanitize_key($_GET['status'] ?? ''),
            'list_id'  => absint($_GET['list'] ?? 0),
            'search'   => sanitize_text_field(wp_unslash($_GET['s'] ?? '')),
            'orderby'  => sanitize_key($_GET['orderby'] ?? ''),
            'order'    => sanitize_key($_GET['order'] ?? ''),
            'per_page' => $per_page,
            'page'     => $this->get_pagenum(),
        ]);

        $this->items = $result['items'];

        $this->field_values = [];
        $columns            = $this->get_column_info();
        $visible            = array_diff(array_keys($this->field_columns()), $columns[1]);

        if ( ! empty($visible) && ! empty($this->items)) {
            $this->field_values = Fields::values_for_subscribers(wp_list_pluck($this->items, 'id'), array_map(function ($column) {
                return (int)substr($column, 6);
            }, $visible));
        }

        $this->set_pagination_args([
            'total_items' => $result['total'],
            'per_page'    => $per_page,
        ]);

        $this->_column_headers = null;
        $this->_column_headers = $this->get_column_info();
    }

    /** @var array subscriber_id => [field_id => value row], for the visible field columns */
    protected $field_values = [];

    protected function get_views()
    {
        $counts  = Subscribers::count_by_status();
        $current = sanitize_key($_GET['status'] ?? '');
        $base    = remove_query_arg(['status', 'paged', 'mo_notice', 'mo_add_filter']);

        $labels = [
            ''                               => __('All', 'mailoptin'),
            Subscribers::STATUS_SUBSCRIBED   => __('Subscribed', 'mailoptin'),
            Subscribers::STATUS_PENDING      => __('Pending confirmation', 'mailoptin'),
            Subscribers::STATUS_UNSUBSCRIBED => __('Unsubscribed', 'mailoptin'),
            Subscribers::STATUS_BOUNCED      => __('Bounced', 'mailoptin'),
            Subscribers::STATUS_COMPLAINED   => __('Complained', 'mailoptin'),
        ];

        $views = [];

        foreach ($labels as $status => $label) {
            $count = '' === $status ? array_sum($counts) : $counts[$status];

            // Hide empty problem statuses so the row stays short.
            if (in_array($status, [Subscribers::STATUS_BOUNCED, Subscribers::STATUS_COMPLAINED], true) && 0 === $count) continue;

            $views[$status ?: 'all'] = sprintf(
                '<a href="%s"%s>%s <span class="count">%s</span></a>',
                esc_url('' === $status ? $base : add_query_arg('status', $status, $base)),
                $current === $status ? ' class="current" aria-current="page"' : '',
                esc_html($label),
                number_format_i18n($count)
            );
        }

        return $views;
    }

    protected function get_bulk_actions()
    {
        return (Subscribers_Tags_Fields::is_ready() ? Subscribers_Tags_Fields::bulk_actions() : []) + [
            'add_to_list'         => __('Add to list', 'mailoptin'),
            'remove_from_list'    => __('Remove from list', 'mailoptin'),
            'resend_confirmation' => __('Resend confirmation', 'mailoptin'),
            'unsubscribe'         => __('Unsubscribe', 'mailoptin'),
            'delete'              => __('Delete', 'mailoptin'),
        ];
    }

    protected function extra_tablenav($which)
    {
        if ('top' !== $which) return;

        $lists   = ListsRepository::get_all();
        $current = absint($_GET['list'] ?? 0);
        ?>
        <div class="alignleft actions">
            <label class="screen-reader-text" for="mo-bulk-list"><?php esc_html_e('List for "Add to list" and "Remove from list"', 'mailoptin'); ?></label>
            <select name="mo_bulk_list" id="mo-bulk-list">
                <option value=""><?php esc_html_e('List for bulk action…', 'mailoptin'); ?></option>
                <?php foreach ($lists as $list) : ?>
                    <option value="<?php echo absint($list['id']); ?>"><?php echo esc_html($list['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="alignleft actions">
            <label class="screen-reader-text" for="mo-filter-list"><?php esc_html_e('Filter by list', 'mailoptin'); ?></label>
            <select name="list" id="mo-filter-list">
                <option value=""><?php esc_html_e('All lists', 'mailoptin'); ?></option>
                <?php foreach ($lists as $list) : ?>
                    <option value="<?php echo absint($list['id']); ?>" <?php selected($current, (int)$list['id']); ?>><?php echo esc_html($list['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <?php submit_button(__('Filter', 'mailoptin'), '', 'mo_filter', false); ?>
        </div>
        <?php
        if (Subscribers_Tags_Fields::is_ready()) echo Subscribers_Tags_Fields::bulk_inputs_html();
    }

    protected function column_cb($item)
    {
        return sprintf('<input type="checkbox" name="subscriber_ids[]" value="%d" />', absint($item['id']));
    }

    protected function column_email($item)
    {
        $profile_url = add_query_arg('subscriber', absint($item['id']), Subscribers_Page::page_url());

        $actions = [
            'view' => sprintf('<a href="%s">%s</a>', esc_url($profile_url), esc_html__('View', 'mailoptin')),
        ];

        if ( ! in_array($item['status'], [Subscribers::STATUS_UNSUBSCRIBED], true)) {
            $actions['unsubscribe'] = sprintf(
                '<a class="mo-confirm" data-confirm="%s" href="%s">%s</a>',
                esc_attr(Subscribers_Page::unsubscribe_question()),
                esc_url(Subscribers_Page::action_url('unsubscribe', $item['id'])),
                esc_html__('Unsubscribe', 'mailoptin')
            );
        }

        $actions['delete'] = sprintf(
            '<a class="submitdelete mo-delete-prompt" href="%s">%s</a>',
            esc_url(Subscribers_Page::action_url('delete', $item['id'])),
            esc_html__('Delete', 'mailoptin')
        );

        // Two lines: the name (or the email when there is no name), then the email.
        $name = trim($item['first_name'] . ' ' . $item['last_name']);

        return sprintf(
                '<strong><a class="row-title" href="%s">%s</a></strong>%s',
                esc_url($profile_url),
                esc_html('' !== $name ? $name : $item['email']),
                '' !== $name ? '<span class="mo-subscriber-email">' . esc_html($item['email']) . '</span>' : ''
            ) . $this->row_actions($actions);
    }

    protected function column_status($item)
    {
        $html = Subscribers_Page::status_pill($item['status']);

        // Why: the bounce or complaint, under the pill.
        if (in_array($item['status'], [Subscribers::STATUS_BOUNCED, Subscribers::STATUS_COMPLAINED], true)) {
            $event = \MailOptin\Core\Audience\DeliveryEvents::last_event($item['id'], Subscribers::STATUS_COMPLAINED === $item['status']);
            $meta  = $event ? (json_decode((string)$event['meta'], true) ?: []) : [];

            if ( ! empty($meta['detail'])) {
                $html .= '<br><small class="mo-muted">' . esc_html(wp_trim_words($meta['detail'], 14)) . (! empty($meta['provider']) ? ' · ' . esc_html(sprintf(__('via %s', 'mailoptin'), Subscribers_Page::provider_name($meta['provider']))) : '') . '</small>';
            }
        }

        return $html;
    }

    protected function column_lists($item)
    {
        if (empty($item['lists'])) return '<span class="mo-muted">' . esc_html__('none', 'mailoptin') . '</span>';

        return esc_html(implode(', ', $item['lists']));
    }

    protected function column_tags($item)
    {
        if (empty($item['tags'])) return '<span class="mo-muted">&mdash;</span>';

        $chips = '';
        foreach ($item['tags'] as $tag_id => $name) {
            // Each chip filters the list by that tag.
            $chips .= sprintf('<a href="%s">%s</a>', esc_url(add_query_arg(['tags' => [$tag_id]], Subscribers_Page::page_url())), Subscribers_Tags_Fields::tag_chip($name));
        }

        return $chips;
    }

    protected function column_default($item, $column_name)
    {
        if (0 !== strpos($column_name, 'field_')) return '';

        $field = Fields::get((int)substr($column_name, 6));
        $value = $this->field_values[(int)$item['id']][(int)substr($column_name, 6)]['value_text'] ?? null;

        return $field ? esc_html(Fields::display_value($field, $value)) : '';
    }

    protected function column_source($item)
    {
        return '<span class="mo-muted">' . esc_html(Subscribers_Page::source_label($item)) . '</span>';
    }

    protected function column_created_at($item)
    {
        return esc_html(get_date_from_gmt($item['created_at'], get_option('date_format')));
    }

    /**
     * WordPress's search box, with a short button label and the hint of what's searched in the field.
     *
     * @param string $text The hint, e.g. "Name, email or any field".
     * @param string $input_id
     */
    public function search_box($text, $input_id)
    {
        if (empty($_REQUEST['s']) && ! $this->has_items()) return;

        $input_id .= '-search-input';

        // Keep the current sort when searching or jumping to a page, as WordPress's own box does.
        if ( ! empty($_REQUEST['orderby'])) {
            foreach ((array)$_REQUEST['orderby'] as $key => $value) {
                if (is_array($_REQUEST['orderby'])) {
                    printf('<input type="hidden" name="orderby[%s]" value="%s" />', esc_attr($key), esc_attr(wp_unslash($value)));
                } else {
                    printf('<input type="hidden" name="orderby" value="%s" />', esc_attr(wp_unslash($value)));
                }
            }
        }
        if ( ! empty($_REQUEST['order'])) {
            printf('<input type="hidden" name="order" value="%s" />', esc_attr(wp_unslash($_REQUEST['order'])));
        }
        ?>
        <p class="search-box">
            <label class="screen-reader-text" for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html(sprintf(__('Search subscribers: %s', 'mailoptin'), $text)); ?></label>
            <input type="search" id="<?php echo esc_attr($input_id); ?>" name="s" value="<?php _admin_search_query(); ?>" placeholder="<?php echo esc_attr($text); ?>"/>
            <?php submit_button(__('Search', 'mailoptin'), '', '', false, ['id' => 'search-submit']); ?>
        </p>
        <?php
    }
}
