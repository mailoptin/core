<?php

namespace MailOptin\Core\Automations\Triggers;

use MailOptin\Core\Automations\AbstractTrigger;

/**
 * An order reaches a status, such as Completed: review requests, thank-yous, follow-ups.
 */
class WooOrderStatus extends AbstractTrigger
{
    public function id()
    {
        return 'woo_order_status';
    }

    public function group()
    {
        return 'WooCommerce';
    }

    public function label()
    {
        return __('An order changes status', 'mailoptin');
    }

    public function description()
    {
        return __('For example when an order is completed. Use it for review requests, thank-yous and follow-ups.', 'mailoptin');
    }

    public function tip()
    {
        return __('Review requests do best 7 to 14 days after the order is completed, once it has arrived. Add "Only if they haven\'t reviewed" so reviewers aren\'t asked twice.', 'mailoptin');
    }

    public function is_available()
    {
        return Woo::active();
    }

    public function settings_fields()
    {
        return [
            'status' => [
                'label'   => __('Order status', 'mailoptin'),
                'type'    => 'select',
                'options' => [Woo::class, 'status_options'],
                'default' => 'completed',
            ],
            'runs'   => [
                'label'   => __('Runs for each customer', 'mailoptin'),
                'type'    => 'radio',
                'options' => ['once' => __('Once', 'mailoptin'), 'every' => __('For every order', 'mailoptin')],
                'default' => 'every',
            ],
            'reenter' => [
                'label'   => __('Already in it', 'mailoptin'),
                'type'    => 'checkbox',
                'text'    => __('Let them start again while an earlier order is still in progress', 'mailoptin'),
                'default' => false,
            ],
        ];
    }

    public function audience_fields()
    {
        return [
            'category_ids' => [
                'label'       => __('Only orders with products in', 'mailoptin'),
                'type'        => 'multiselect',
                'options'     => [Woo::class, 'category_options'],
                'description' => __('Leave empty for any product.', 'mailoptin'),
            ],
            'min_total'    => [
                'label'       => __('Minimum order total', 'mailoptin'),
                'type'        => 'number',
                'description' => __('Leave empty for any total.', 'mailoptin'),
            ],
        ];
    }

    public function stops_when()
    {
        return __('The order moves to refunded, canceled or failed, or is deleted, or they unsubscribe. If it started on failed, pending payment or on hold, also when the order is paid.', 'mailoptin');
    }

    public function listen()
    {
        add_action('woocommerce_order_status_changed', [$this, 'status_changed'], 20, 3);
        add_action('woocommerce_checkout_order_processed', [$this, 'checked_out']);
    }

    /**
     * The classic checkout makes an order that is pending from the start, so no change to it is announced.
     * Looked at once the request is over: most orders have been paid by then.
     */
    public function checked_out($order_id)
    {
        add_action('shutdown', function () use ($order_id) {
            $order = $this->order($order_id);

            if ($order && 'pending' === $order->get_status()) $this->status_changed($order_id, '', 'pending');
        }, 5);
    }

    public function status_changed($order_id, $from, $to)
    {
        $order = $this->order($order_id);

        if ( ! $order || ! is_email(Woo::order_email($order))) return;

        $this->start(Woo::order_email($order), 'order-' . absint($order_id), ['order_id' => absint($order_id), 'status' => sanitize_key($to)]);
    }

    public function matches($context, $settings, $audience)
    {
        if (sanitize_key($settings['status'] ?? 'completed') !== ($context['status'] ?? '')) return false;

        $order = $this->order($context['order_id'] ?? 0);

        if ( ! $order) return false;

        $categories = array_map('intval', (array)($audience['category_ids'] ?? []));

        if ( ! empty($categories) && ! array_intersect($categories, Woo::category_ids($order))) return false;

        $min = $audience['min_total'] ?? '';

        if ('' !== $min && is_numeric($min) && (float)$order->get_total() < (float)$min) return false;

        return true;
    }

    /** Statuses of an order not paid for yet: a run started on one of them is about the missing payment. */
    const UNPAID_STATUSES = ['failed', 'pending', 'on-hold'];

    /**
     * Before each email: the order still exists and hasn't moved to refunded, canceled or failed.
     * The status that started the run doesn't stop it: a "payment failed" follow-up starts on a
     * failed order, and must still send while the order is failed. Once paid, though, it stops: a
     * run started while the order was unpaid (failed, pending, on hold) has nothing left to ask for.
     */
    public function stop_reason($run)
    {
        $order = $this->order($run['context']['order_id'] ?? 0);

        if ( ! $order) return 'order_deleted';

        $status  = $order->get_status();
        $started = (string)($run['context']['status'] ?? '');

        if ($status === $started) return '';

        if (in_array($status, ['refunded', 'cancelled', 'failed'], true)) return 'order_' . $status;

        if (in_array($started, self::UNPAID_STATUSES, true) && self::is_paid($order)) return 'order_paid';

        return '';
    }

    /** WooCommerce's own answer (paid statuses are filterable), or processing and completed without it. */
    protected static function is_paid($order)
    {
        if (is_callable([$order, 'is_paid'])) return (bool)$order->is_paid();

        $paid = function_exists('wc_get_is_paid_statuses') ? (array)wc_get_is_paid_statuses() : ['processing', 'completed'];

        return in_array($order->get_status(), $paid, true);
    }

    /**
     * @return \WC_Order|null
     */
    protected function order($order_id)
    {
        return Woo::order($order_id);
    }

    public function checks()
    {
        return [
            'not_reviewed'      => [
                'label'    => __("they haven't reviewed every product in the order", 'mailoptin'),
                'callback' => function ($run) {
                    $order = Woo::order($run['context']['order_id'] ?? 0);

                    return $order && ! Woo::reviewed_all($order);
                },
            ],
            'not_ordered_again' => [
                'label'    => __("they haven't ordered again since", 'mailoptin'),
                'callback' => function ($run) {
                    return ! Woo::ordered_since($run['email'], $run['started_at'], $run['context']['order_id'] ?? 0);
                },
            ],
        ];
    }

    public function store()
    {
        return 'woocommerce';
    }

    public function provides()
    {
        return ['order'];
    }

    public function placeholders()
    {
        $order = function ($context) {
            return Woo::order($context['order_id'] ?? 0);
        };

        return [
            'customer.first_name' => ['label' => __('First name', 'mailoptin'), 'value' => function ($c) use ($order) { $o = $order($c); return $o ? $o->get_billing_first_name() : ''; }, 'sample' => 'Maya'],
            'customer.last_name'  => ['label' => __('Last name', 'mailoptin'), 'value' => function ($c) use ($order) { $o = $order($c); return $o ? $o->get_billing_last_name() : ''; }, 'sample' => 'Patel'],
            'order.number'        => ['label' => __('Order number', 'mailoptin'), 'value' => function ($c) use ($order) { $o = $order($c); return $o ? $o->get_order_number() : ''; }, 'sample' => '1048'],
            'order.date'          => ['label' => __('Order date', 'mailoptin'), 'value' => function ($c) use ($order) { $o = $order($c); return $o && $o->get_date_created() ? wc_format_datetime($o->get_date_created()) : ''; }, 'sample' => date_i18n(get_option('date_format'))],
            'order.total'         => ['label' => __('Order total', 'mailoptin'), 'value' => function ($c) use ($order) { $o = $order($c); return $o ? Woo::money($o->get_total(), $o) : ''; }, 'sample' => '£32.50'],
            'order.status'        => ['label' => __('Order status', 'mailoptin'), 'value' => function ($c) use ($order) { $o = $order($c); return $o ? wc_get_order_status_name($o->get_status()) : ''; }, 'sample' => __('Completed', 'mailoptin')],
            'order.items'         => [
                'label'  => __('Products ordered', 'mailoptin'),
                'value'  => function ($c) use ($order) {
                    $o = $order($c);
                    if ( ! $o) return '';
                    $names = [];
                    foreach ($o->get_items() as $item) $names[] = $item->get_name() . ($item->get_quantity() > 1 ? ' × ' . $item->get_quantity() : '');

                    return implode(', ', $names);
                },
                'sample' => 'Paperwhite tulip bulbs × 2, Five-variety daffodil mix',
            ],
            'order.url'           => ['label' => __('Link to the order', 'mailoptin'), 'value' => function ($c) use ($order) { $o = $order($c); return $o ? $o->get_view_order_url() : ''; }, 'sample' => home_url('/my-account/view-order/1048/')],
        ];
    }

    public function count_recent($automation)
    {
        if ( ! Woo::active()) return null;

        $status = sanitize_key($automation['trigger_settings']['status'] ?? 'completed');
        $ids    = wc_get_orders(['status' => 'wc-' . $status, 'date_created' => '>' . (time() - 30 * DAY_IN_SECONDS), 'limit' => 500, 'return' => 'ids']);
        $match  = 0;

        foreach ($ids as $order_id) {
            if ($this->matches(['order_id' => $order_id, 'status' => $status], $automation['trigger_settings'], $automation['audience'])) $match++;
        }

        return ['matched' => $match, 'total' => count($ids), 'label' => sprintf(__('orders with status "%s" in the last 30 days', 'mailoptin'), wc_get_order_status_name($status))];
    }
}
