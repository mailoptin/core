<?php

namespace MailOptin\Tests\Core\Automations;

use MailOptin\Core\Automations\Triggers;
use MailOptin\Core\Automations\Triggers\WooOrderStatus;
use MailOptin\Core\Repositories\AutomationsRepository as Repo;

/**
 * An order as the order trigger reads it (WooCommerce isn't loaded in tests).
 */
class FakeShopOrder
{
    public $id;
    public $status;

    public function __construct($id, $status)
    {
        $this->id     = $id;
        $this->status = $status;
    }

    public function get_status() { return $this->status; }
    public function get_billing_email() { return 'buyer@example.org'; }
    public function get_total() { return 10; }
    public function get_items() { return []; }
    public function get_order_number() { return (string)$this->id; }
}

/**
 * An order with WooCommerce's is_paid(), whose paid statuses a store can add to (here "shipped").
 */
class FakePaidStatusOrder extends FakeShopOrder
{
    public function is_paid() { return in_array($this->status, ['processing', 'completed', 'shipped'], true); }
}

/**
 * The order status trigger as if WooCommerce were active, reading orders from a list.
 */
class AvailableOrderStatusTrigger extends WooOrderStatus
{
    /** @var FakeShopOrder[] order ID => order */
    public static $orders = [];

    public function is_available()
    {
        return true;
    }

    protected function order($order_id)
    {
        return self::$orders[$order_id] ?? null;
    }
}

/**
 * "An order changes status": which later statuses stop a run. Reading real orders needs WooCommerce;
 * that is checked on a store.
 */
class WooOrderStatusTest extends EngineTest
{
    /** @var \MailOptin\Core\Automations\AbstractTrigger the registered trigger, put back after each test */
    protected $original;

    /** @var AvailableOrderStatusTrigger */
    protected $orders;

    public function set_up()
    {
        parent::set_up();

        $this->original = Triggers::get_instance()->get('woo_order_status');
        $this->orders   = new AvailableOrderStatusTrigger();
        Triggers::get_instance()->add($this->orders);
        AvailableOrderStatusTrigger::$orders = [];
    }

    public function tear_down()
    {
        Triggers::get_instance()->add($this->original);
        AvailableOrderStatusTrigger::$orders = [];

        parent::tear_down();
    }

    protected function order_automation($status, $steps)
    {
        $id = Repo::create(['name' => 'Orders', 'trigger_id' => 'woo_order_status', 'trigger_settings' => ['status' => $status, 'runs' => 'every'], 'status' => Repo::STATUS_LIVE]);
        Repo::save_steps($id, $steps);

        return $id;
    }

    protected function runs($automation_id)
    {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . Repo::runs_table() . ' WHERE automation_id = %d', $automation_id), 'ARRAY_A');
    }

    public function test_a_run_started_by_a_failed_order_sends_while_the_order_is_still_failed()
    {
        AvailableOrderStatusTrigger::$orders[55] = new FakeShopOrder(55, 'failed');
        $id = $this->order_automation('failed', [$this->email_step('Your payment failed', '<p>Try again</p>')]);

        $this->orders->status_changed(55, 'pending', 'failed');
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);

        $sent = $this->deliver();
        $run  = Repo::get_run($runs[0]['id']);

        $this->assertSame('', (string)$run['stop_reason'], 'The status that started it does not stop it.');
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Your payment failed', $sent[0]['subject']);
    }

    public function test_cancelled_and_refunded_triggers_send_too()
    {
        foreach (['cancelled' => 60, 'refunded' => 61] as $status => $order_id) {
            AvailableOrderStatusTrigger::$orders[$order_id] = new FakeShopOrder($order_id, $status);
            $run = ['context' => ['order_id' => $order_id, 'status' => $status]];

            $this->assertSame('', $this->orders->stop_reason($run), $status);
        }
    }

    public function test_a_run_started_by_another_status_stops_when_the_order_is_later_refunded()
    {
        AvailableOrderStatusTrigger::$orders[56] = new FakeShopOrder(56, 'processing');
        $id = $this->order_automation('processing', [['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'days']], $this->email_step('Thanks for your order')]);

        $this->orders->status_changed(56, 'pending', 'processing');
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);

        AvailableOrderStatusTrigger::$orders[56]->status = 'refunded';
        $this->make_due($runs[0]['id']);

        $this->assertCount(0, $this->deliver());
        $this->assertSame('order_refunded', Repo::get_run($runs[0]['id'])['stop_reason']);
    }

    public function test_a_failed_run_stops_when_the_order_moves_on_to_cancelled_or_is_deleted()
    {
        AvailableOrderStatusTrigger::$orders[57] = new FakeShopOrder(57, 'cancelled');
        $run = ['context' => ['order_id' => 57, 'status' => 'failed']];

        $this->assertSame('order_cancelled', $this->orders->stop_reason($run));
        $this->assertSame('order_deleted', $this->orders->stop_reason(['context' => ['order_id' => 58, 'status' => 'failed']]));
    }

    public function test_a_failed_run_stops_once_the_order_is_paid()
    {
        AvailableOrderStatusTrigger::$orders[70] = new FakeShopOrder(70, 'failed');
        $id = $this->order_automation('failed', [['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'days']], $this->email_step('Your payment failed', '<p>Try again</p>')]);

        $this->orders->status_changed(70, 'pending', 'failed');
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);

        $this->assertCount(0, $this->deliver(), 'Waiting a day.');

        // They paid on a second try.
        AvailableOrderStatusTrigger::$orders[70]->status = 'processing';
        $this->make_due($runs[0]['id']);

        $this->assertCount(0, $this->deliver());
        $this->assertSame('order_paid', Repo::get_run($runs[0]['id'])['stop_reason']);
        $this->assertSame('Order paid', \MailOptin\Core\Admin\SettingsPage\Automations_Page::reason_label('order_paid'));
    }

    public function test_unpaid_runs_stop_on_any_paid_status_and_paid_runs_are_not_affected()
    {
        foreach (['failed', 'pending', 'on-hold'] as $i => $started) {
            foreach (['processing', 'completed'] as $j => $now) {
                $order_id = 80 + $i * 2 + $j;
                AvailableOrderStatusTrigger::$orders[$order_id] = new FakeShopOrder($order_id, $now);
                $this->assertSame('order_paid', $this->orders->stop_reason(['context' => ['order_id' => $order_id, 'status' => $started]]), "$started then $now");
            }
        }

        // Still unpaid, or back to awaiting payment: it carries on.
        AvailableOrderStatusTrigger::$orders[90] = new FakeShopOrder(90, 'pending');
        $this->assertSame('', $this->orders->stop_reason(['context' => ['order_id' => 90, 'status' => 'failed']]));

        // A run started on a paid status isn't stopped by being paid.
        AvailableOrderStatusTrigger::$orders[91] = new FakeShopOrder(91, 'completed');
        $this->assertSame('', $this->orders->stop_reason(['context' => ['order_id' => 91, 'status' => 'processing']]));

        // WooCommerce's is_paid() decides when the order has it: a status the store counts as paid stops it.
        AvailableOrderStatusTrigger::$orders[92] = new FakePaidStatusOrder(92, 'shipped');
        $this->assertSame('order_paid', $this->orders->stop_reason(['context' => ['order_id' => 92, 'status' => 'on-hold']]));
        AvailableOrderStatusTrigger::$orders[93] = new FakePaidStatusOrder(93, 'shipped');
        $this->assertSame('', $this->orders->stop_reason(['context' => ['order_id' => 93, 'status' => 'processing']]));
    }

    public function test_a_processing_run_still_sends_when_the_order_is_completed()
    {
        AvailableOrderStatusTrigger::$orders[94] = new FakeShopOrder(94, 'processing');
        $id = $this->order_automation('processing', [['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'days']], $this->email_step('Thanks for your order')]);

        $this->orders->status_changed(94, 'pending', 'processing');
        $runs = $this->runs($id);
        $this->assertCount(0, $this->deliver(), 'Waiting a day.');

        AvailableOrderStatusTrigger::$orders[94]->status = 'completed';
        $this->make_due($runs[0]['id']);

        $this->assertCount(1, $this->deliver());
        $this->assertSame('', (string)Repo::get_run($runs[0]['id'])['stop_reason']);
    }

    public function test_an_order_left_pending_by_the_classic_checkout_starts_it()
    {
        $id = $this->order_automation('pending', [['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'hours']], $this->email_step('Pay')]);

        AvailableOrderStatusTrigger::$orders = [7 => new FakeShopOrder(7, 'pending'), 8 => new FakeShopOrder(8, 'pending')];

        $wp_shutdown = $GLOBALS['wp_filter']['shutdown'] ?? new \WP_Hook();
        unset($GLOBALS['wp_filter']['shutdown']);

        $this->orders->checked_out(7);
        $this->orders->checked_out(8);
        $this->assertCount(0, $this->runs($id), 'Not before the payment was tried.');

        AvailableOrderStatusTrigger::$orders[8]->status = 'processing';
        do_action('shutdown');
        $GLOBALS['wp_filter']['shutdown'] = $wp_shutdown;

        $this->assertSame(['order-7'], array_column($this->runs($id), 'trigger_ref'));
    }
}
