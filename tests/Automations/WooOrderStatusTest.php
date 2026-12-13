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
}
