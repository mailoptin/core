<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Audience\Subscription;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;

/**
 * The Subscribers screens and the subscriber API: who is added, what is saved and what is reported.
 */
class SubscriberFixesTest extends \WP_UnitTestCase
{
    protected $a;
    protected $b;

    public function set_up()
    {
        parent::set_up();

        $this->a = ListsRepository::create(['name' => 'Garden', 'double_optin' => 0]);
        $this->b = ListsRepository::create(['name' => 'Offers', 'double_optin' => 1]);

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    protected function person($email, $lists)
    {
        $id = Subscribers::create(['email' => $email, 'status' => Subscribers::STATUS_SUBSCRIBED]);

        foreach ($lists as $list_id => $status) Subscribers::set_membership($id, $list_id, $status);

        return $id;
    }

    public function test_adding_by_hand_leaves_out_the_lists_they_unsubscribed_from()
    {
        $id = $this->person('maya@example.org', [$this->a => 'subscribed', $this->b => 'unsubscribed']);
        $c  = ListsRepository::create(['name' => 'Events']);

        $this->assertSame(Subscription::ADMIN_REFUSED_UNSUBSCRIBED, Subscription::add_by_admin('maya@example.org', [$this->b], [], true));

        Subscription::add_by_admin('maya@example.org', [$this->b, $c], [], true);

        $this->assertSame('unsubscribed', Subscribers::get_membership($id, $this->b)['status']);
        $this->assertSame('subscribed', Subscribers::get_membership($id, $c)['status']);
    }

    public function test_a_confirmation_that_could_not_be_sent_is_not_reported_as_sent()
    {
        add_filter('pre_wp_mail', '__return_false');

        $this->assertSame(Subscription::ADMIN_CONFIRMATION_NOT_SENT, Subscription::add_by_admin('ben@example.org', [$this->a]));

        remove_filter('pre_wp_mail', '__return_false');

        $this->assertSame(Subscription::ADMIN_CONFIRMATION_SENT, Subscription::add_by_admin('cleo@example.org', [$this->a]));
    }

    public function test_a_full_name_can_be_searched()
    {
        $id = $this->person('maya@example.org', []);
        Subscribers::update($id, ['first_name' => 'Maya', 'last_name' => 'Oduya']);

        $this->assertSame(1, Subscribers::query(['search' => 'Maya Oduya'])['total']);
        $this->assertSame(1, Subscribers::query(['search' => 'maya@'])['total']);
        $this->assertSame(0, Subscribers::query(['search' => 'Maya Okoro'])['total']);
    }

    public function test_a_very_long_name_is_cut_not_refused()
    {
        $result = Subscription::subscribe('maya@example.org', $this->a, ['first_name' => str_repeat('é', 140)]);

        $this->assertIsArray($result);
        $this->assertSame(str_repeat('é', 100), Subscribers::get($result['subscriber_id'])['first_name']);

        Subscribers::update($result['subscriber_id'], ['last_name' => str_repeat('n', 140)]);
        $this->assertSame(100, strlen(Subscribers::get($result['subscriber_id'])['last_name']));
    }

    public function test_two_signups_for_a_new_address_at_the_same_moment()
    {
        $table  = Subscribers::table();
        $racing = false;

        // Another request saves the address between this one's look and its insert.
        add_filter('query', $race = function ($sql) use ($table, &$racing) {
            if ( ! $racing && 0 === strpos($sql, "INSERT INTO `$table`")) {
                $racing = true;
                Subscribers::create(['email' => 'maya@example.org']);
            }

            return $sql;
        });

        $GLOBALS['wpdb']->suppress_errors(true);
        $result = Subscription::subscribe('maya@example.org', $this->a);
        $GLOBALS['wpdb']->suppress_errors(false);
        remove_filter('query', $race);

        $this->assertTrue($racing);
        $this->assertIsArray($result);
        $this->assertSame('subscribed', Subscribers::get_membership($result['subscriber_id'], $this->a)['status']);
    }

    public function test_changes_to_lists_tags_and_fields_count_as_changes_to_the_subscriber()
    {
        $id     = $this->person('maya@example.org', [$this->a => 'subscribed', $this->b => 'subscribed']);
        $tag    = \MailOptin\Core\Repositories\TagsRepository::ensure(['Trees']);
        $field  = \MailOptin\Core\Repositories\CustomFieldsRepository::create(['label' => 'City', 'type' => 'text']);
        $change = [
            'unsubscribes from one list' => function () use ($id) { Subscription::unsubscribe($id, $this->a); },
            'is taken off a list'        => function () use ($id) { Subscription::remove_by_admin($id, $this->b); },
            'gets a tag'                 => function () use ($id, $tag) { \MailOptin\Core\Repositories\TagsRepository::add_to_subscribers($tag, [$id]); },
            'loses a tag'                => function () use ($id, $tag) { \MailOptin\Core\Repositories\TagsRepository::remove_from_subscribers($tag, [$id]); },
            'gets a field value'         => function () use ($id, $field) { \MailOptin\Core\Repositories\CustomFieldsRepository::set_values($id, ['city' => 'Lagos']); },
        ];

        foreach ($change as $what => $do) {
            $GLOBALS['wpdb']->update(Subscribers::table(), ['updated_at' => '2020-01-01 00:00:00'], ['id' => $id]);
            $do();
            $this->assertNotSame('2020-01-01 00:00:00', Subscribers::get($id)['updated_at'], $what);
        }
    }

    public function test_addresses_over_the_limit_are_counted_not_forgotten()
    {
        $lines = [];
        for ($i = 0; $i < 5003; $i++) $lines[] = $i < 3 ? "person$i@example.org" : 'person0@example.org';

        $result = \MailOptin\Core\Admin\SettingsPage\Subscribers_Suppressions::add_by_hand(implode("\r\n", $lines) . "\n");

        $this->assertSame(3, $result['added']);
        $this->assertSame(3, $result['left_over']);
        $this->assertSame(0, $result['invalid_count']);

        // Long addresses aren't cut by a limit on characters.
        $long   = array_map(function ($i) { return str_repeat('a', 60) . '@' . str_repeat('b', 60) . "$i.example.org"; }, range(1, 3));
        $result = \MailOptin\Core\Admin\SettingsPage\Subscribers_Suppressions::add_by_hand(implode(',', $long));
        $this->assertSame([3, 0], [$result['added'], $result['left_over']]);
    }

    public function test_an_old_confirmation_link_does_not_welcome_someone_who_unsubscribed()
    {
        $id   = $this->person('maya@example.org', [$this->a => 'subscribed', $this->b => 'pending']);
        $open = function () use ($id) {
            parse_str(wp_parse_url(\MailOptin\Core\Audience\Tokens::confirm_url(Subscribers::get($id), [$this->b]), PHP_URL_QUERY), $_GET);
            $_REQUEST                  = $_GET;
            $_SERVER['REQUEST_METHOD'] = 'POST';

            try {
                \MailOptin\Core\Audience\PublicEndpoints::get_instance()->confirm();
            } catch (\WPDieException $e) {
                return $e->getMessage();
            } finally {
                $_GET                      = $_REQUEST = [];
                $_SERVER['REQUEST_METHOD'] = 'GET';
            }
        };

        $this->assertStringContainsString("You're subscribed", html_entity_decode($open(), ENT_QUOTES));
        $this->assertStringContainsString("You're subscribed", html_entity_decode($open(), ENT_QUOTES), 'Opened twice');

        Subscription::unsubscribe($id, $this->b);
        $this->assertStringContainsString('Nothing to confirm', $open());
        $this->assertSame('unsubscribed', Subscribers::get_membership($id, $this->b)['status']);
    }

    public function test_an_erase_request_covers_the_email_log()
    {
        \MailOptin\Core\Sending\EmailLog::add(['to' => ['Maya@example.org', 'ben@example.org'], 'subject' => 'Order received', 'status' => 'sent']);
        \MailOptin\Core\Sending\EmailLog::add(['to' => ['amaya@example.org'], 'subject' => 'Order received', 'status' => 'sent']);

        $this->assertTrue(\MailOptin\Core\Audience\PersonalData::erase('maya@example.org')['items_removed']);
        $this->assertSame(['amaya@example.org'], array_column(\MailOptin\Core\Sending\EmailLog::rows(), 'recipients'), 'Only that exact address');
    }
}
