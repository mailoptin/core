<?php

namespace MailOptin\Tests\Core\Automations;

use MailOptin\Core\Audience\Subscription;
use MailOptin\Core\Automations\Engine;
use MailOptin\Core\Automations\Triggers;
use MailOptin\Core\Automations\Triggers\DateField;
use MailOptin\Core\Repositories\AutomationsRepository as Repo;
use MailOptin\Core\Repositories\CustomFieldsRepository as Fields;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use MailOptin\Core\Repositories\TagsRepository;

class BuiltInTriggersTest extends EngineTest
{
    protected function automation_for($trigger_id, $trigger_settings, $steps = null)
    {
        $id = Repo::create(['name' => 'Built in', 'trigger_id' => $trigger_id, 'trigger_settings' => $trigger_settings, 'status' => Repo::STATUS_LIVE]);
        Repo::save_steps($id, $steps ?: [['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'days']], $this->email_step('Hello {{list.name}}')]);

        return $id;
    }

    protected function runs($automation_id)
    {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . Repo::runs_table() . ' WHERE automation_id = %d', $automation_id), 'ARRAY_A');
    }

    public function test_the_registry_lists_built_in_triggers_and_ones_added_by_plugins()
    {
        $all = Triggers::get_instance()->all(false);

        foreach (['list_joined', 'tag_added', 'date_field', 'woo_order_status', 'woo_no_order', 'test_event'] as $id) {
            $this->assertArrayHasKey($id, $all);
        }

        $this->assertGreaterThan(0, TestEventTrigger::$listened);
    }

    public function test_joining_a_list_starts_it_once_and_leaving_stops_it()
    {
        $newsletter = ListsRepository::create(['name' => 'Newsletter', 'double_optin' => 0]);
        $other      = ListsRepository::create(['name' => 'Other', 'double_optin' => 0]);
        $id         = $this->automation_for('list_joined', ['list_id' => $newsletter, 'runs' => 'once']);

        Subscription::subscribe('join@example.org', $other);
        $this->assertCount(0, $this->runs($id));

        Subscription::subscribe('join@example.org', $newsletter);
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);

        // The placeholder, as the email will show it.
        $run = Repo::get_run($runs[0]['id']);
        $this->assertSame('Hello Newsletter', Engine::replace_placeholders('Hello {{list.name}}', Triggers::get_instance()->get('list_joined'), $run, false));

        // Leaving the list stops it when it next runs.
        $subscriber = Subscribers::get_by_email('join@example.org');
        Subscription::remove_by_admin($subscriber['id'], $newsletter);
        $this->make_due($run['id']);
        Engine::get_instance()->run(time() + 5);
        $this->assertSame('left_list', Repo::get_run($run['id'])['stop_reason']);
    }

    public function test_double_opt_in_starts_when_they_confirm()
    {
        $list = ListsRepository::create(['name' => 'Confirmed', 'double_optin' => 1]);
        $id   = $this->automation_for('list_joined', ['list_id' => $list]);

        Subscription::subscribe('confirm@example.org', $list);
        $this->assertCount(0, $this->runs($id));

        $subscriber = Subscribers::get_by_email('confirm@example.org');
        Subscription::confirm($subscriber['id']);
        $this->assertCount(1, $this->runs($id));
    }

    public function test_getting_a_tag_starts_it_and_losing_it_stops_it()
    {
        $list = ListsRepository::create(['name' => 'Tags', 'double_optin' => 0]);
        Subscription::subscribe('tag@example.org', $list);
        $subscriber = Subscribers::get_by_email('tag@example.org');
        $vip        = TagsRepository::create('vip');
        $other      = TagsRepository::create('other');

        $id = $this->automation_for('tag_added', ['tag_id' => $vip], [['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'days']], $this->email_step('VIP {{tag.name}}')]);

        TagsRepository::add_to_subscribers([$other], [$subscriber['id']]);
        $this->assertCount(0, $this->runs($id));

        TagsRepository::add_to_subscribers([$vip], [$subscriber['id']]);
        // Adding it again isn't a new event.
        TagsRepository::add_to_subscribers([$vip], [$subscriber['id']]);
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);

        TagsRepository::remove_from_subscribers([$vip], [$subscriber['id']]);
        $this->make_due($runs[0]['id']);
        Engine::get_instance()->run(time() + 5);
        $this->assertSame('tag_removed', Repo::get_run($runs[0]['id'])['stop_reason']);
    }

    public function test_a_date_field_starts_people_once_a_year_from_the_given_time()
    {
        $list = ListsRepository::create(['name' => 'Birthdays', 'double_optin' => 0]);
        $tz   = wp_timezone();
        $now  = new \DateTimeImmutable('now', $tz);

        $field = Fields::create(['label' => 'Birthday', 'type' => Fields::TYPE_DATE]);
        $field = is_array($field) ? $field['id'] : $field;

        foreach (['today@example.org' => $now->format('1990-m-d'), 'tomorrow@example.org' => $now->modify('+1 day')->format('1985-m-d')] as $email => $date) {
            Subscription::subscribe($email, $list);
            Fields::set_values(Subscribers::get_by_email($email)['id'], [$field => $date]);
        }

        // Before the start time: nobody yet.
        $this->assertNull(DateField::target_date(['time' => '23:59'], $now->setTime(0, 1)->getTimestamp()));

        $id         = $this->automation_for('date_field', ['field_id' => $field, 'days_before' => 0, 'time' => '00:00']);
        $automation = Repo::get($id);
        $trigger    = Triggers::get_instance()->get('date_field');

        $trigger->scan($automation);
        $trigger->scan($automation);

        $runs = $this->runs($id);
        $this->assertSame(['today@example.org'], array_column($runs, 'email'));
        $this->assertSame($now->format('Y'), $runs[0]['trigger_ref']);

        // A day ahead finds tomorrow's.
        Repo::update($id, ['trigger_settings' => ['field_id' => $field, 'days_before' => 1, 'time' => '00:00']]);
        $trigger->scan(Repo::get($id));
        $this->assertContains('tomorrow@example.org', array_column($this->runs($id), 'email'));
    }

    public function test_triggers_list_their_settings_and_placeholders_without_errors()
    {
        foreach (Triggers::get_instance()->all(false) as $trigger) {
            foreach (array_merge($trigger->settings_fields(), $trigger->audience_fields()) as $key => $field) {
                $this->assertArrayHasKey('label', $field, $trigger->id() . ' ' . $key);
                $this->assertArrayHasKey('type', $field, $trigger->id() . ' ' . $key);
            }

            foreach (Engine::placeholders($trigger) as $key => $placeholder) {
                $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z0-9_.]+$/', $key);
                $this->assertIsCallable($placeholder['value']);
            }

            foreach (Engine::checks($trigger) as $check) {
                $this->assertIsCallable($check['callback']);
            }
        }
    }

    public function test_a_scan_only_starts_the_automation_it_is_scanning()
    {
        $list  = ListsRepository::create(['name' => 'Two birthdays', 'double_optin' => 0]);
        $week  = (new \DateTimeImmutable('now', wp_timezone()))->modify('+7 days');
        $field = Fields::create(['label' => 'Birthday two', 'type' => Fields::TYPE_DATE]);
        $field = is_array($field) ? $field['id'] : $field;

        Subscription::subscribe('week@example.org', $list);
        Fields::set_values(Subscribers::get_by_email('week@example.org')['id'], [$field => $week->format('1990-m-d')]);

        $on_the_day = $this->automation_for('date_field', ['field_id' => $field, 'days_before' => 0, 'time' => '00:00']);
        $week_ahead = $this->automation_for('date_field', ['field_id' => $field, 'days_before' => 7, 'time' => '00:00']);

        $trigger = Triggers::get_instance()->get('date_field');
        $trigger->scan(Repo::get($week_ahead));
        $trigger->scan(Repo::get($on_the_day));

        $this->assertCount(1, $this->runs($week_ahead));
        // A week early for this one: it starts on the day, not now.
        $this->assertCount(0, $this->runs($on_the_day));
    }

    public function test_a_tag_on_someone_who_has_not_confirmed_starts_nothing()
    {
        $list = ListsRepository::create(['name' => 'Ebook', 'double_optin' => 1]);
        $tag  = TagsRepository::create('ebook');
        $id   = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('Ebook')]);

        // A public form with double opt-in, and someone else's address typed in.
        Subscription::subscribe('victim@example.org', $list, ['tags' => [$tag]]);

        $this->assertCount(0, $this->runs($id));
        $this->assertCount(0, $this->deliver());
    }

    public function test_a_tag_from_a_double_opt_in_signup_starts_it_once_they_confirm()
    {
        $list = ListsRepository::create(['name' => 'Ebook', 'double_optin' => 1]);
        $tag  = TagsRepository::create('ebook');
        $id   = $this->automation_for('tag_added', ['tag_id' => $tag, 'runs' => 'every'], [$this->email_step('Your ebook {{tag.name}}')]);

        Subscription::subscribe('reader@example.org', $list, ['tags' => [$tag]]);
        $this->assertCount(0, $this->runs($id), 'Nothing starts while they are pending.');

        $subscriber = Subscribers::get_by_email('reader@example.org');
        Subscription::confirm($subscriber['id']);
        $this->assertCount(1, $this->runs($id));

        // Clicking the link again isn't a new event.
        Subscription::confirm($subscriber['id']);
        $this->assertCount(1, $this->runs($id));

        $sent = $this->deliver();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Your ebook ebook', $sent[0]['subject']);
    }

    public function test_confirming_another_list_does_not_start_a_tag_again()
    {
        $news   = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        $offers = ListsRepository::create(['name' => 'Offers', 'double_optin' => 1]);
        $tag    = TagsRepository::create('vip');
        $id     = $this->automation_for('tag_added', ['tag_id' => $tag, 'runs' => 'every'], [$this->email_step('VIP')]);

        Subscription::subscribe('twice@example.org', $news);
        $subscriber = Subscribers::get_by_email('twice@example.org');
        Subscription::confirm($subscriber['id']);
        $this->assertCount(0, $this->runs($id));

        // Already confirmed: getting the tag starts it, once.
        TagsRepository::add_to_subscribers([$tag], [$subscriber['id']]);
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);

        // As if they got it an hour ago.
        global $wpdb;
        $an_hour_ago = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
        $wpdb->update(TagsRepository::links_table(), ['created_at' => $an_hour_ago], ['subscriber_id' => $subscriber['id'], 'tag_id' => $tag]);
        $wpdb->update(Repo::runs_table(), ['trigger_ref' => 'tag-' . $tag . '-' . gmdate('YmdHis', time() - HOUR_IN_SECONDS), 'status' => Repo::RUN_COMPLETED], ['id' => $runs[0]['id']]);

        // Confirming a second list sees the same tag, from the same tagging.
        Subscription::subscribe('twice@example.org', $offers);
        Subscription::confirm($subscriber['id']);
        $this->assertCount(1, $this->runs($id));

        // Losing the tag and getting it again is a new event.
        TagsRepository::remove_from_subscribers([$tag], [$subscriber['id']]);
        TagsRepository::add_to_subscribers([$tag], [$subscriber['id']]);
        $this->assertCount(2, $this->runs($id));
    }

    public function test_confirming_a_list_does_not_start_a_tag_they_already_had()
    {
        $news   = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        $offers = ListsRepository::create(['name' => 'Offers', 'double_optin' => 1]);
        $tag    = TagsRepository::create('vip');

        Subscription::subscribe('bob@example.org', $news);
        $subscriber = Subscribers::get_by_email('bob@example.org');
        Subscription::confirm($subscriber['id']);
        TagsRepository::add_to_subscribers([$tag], [$subscriber['id']]);

        // The automation is made later, so the tag he got months ago never started it.
        $id = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('VIP')]);

        // Joining another list, or ticking one in the preference centre, adds no tag.
        Subscription::subscribe('bob@example.org', $offers);
        Subscription::confirm($subscriber['id']);
        $this->assertCount(0, $this->runs($id));

        // Nor does a first confirmation for someone who was tagged before they signed up again.
        Subscription::unsubscribe($subscriber['id']);
        Subscription::subscribe('bob@example.org', $news);
        Subscription::confirm($subscriber['id']);
        $this->assertCount(0, $this->runs($id));
    }

    public function test_a_tag_removed_before_they_confirm_starts_nothing()
    {
        $list = ListsRepository::create(['name' => 'Ebook', 'double_optin' => 1]);
        $tag  = TagsRepository::create('ebook');
        $id   = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('Ebook')]);

        // Tagged by an admin (or the API) while waiting to confirm, then untagged.
        Subscription::subscribe('changed@example.org', $list);
        $subscriber = Subscribers::get_by_email('changed@example.org');
        TagsRepository::add_to_subscribers([$tag], [$subscriber['id']]);
        TagsRepository::remove_from_subscribers([$tag], [$subscriber['id']]);

        Subscription::confirm($subscriber['id']);
        $this->assertCount(0, $this->runs($id));
    }

    public function test_signing_up_again_after_unsubscribing_starts_the_new_tag_once_confirmed()
    {
        $list = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        $tag  = TagsRepository::create('ebook');
        $id   = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('Ebook')]);

        Subscription::subscribe('back@example.org', $list);
        $subscriber = Subscribers::get_by_email('back@example.org');
        Subscription::confirm($subscriber['id']);
        Subscription::unsubscribe($subscriber['id']);

        // The form's tags are added while they are still unsubscribed, just before the signup makes them pending.
        Subscription::subscribe('back@example.org', $list, ['tags' => [$tag]]);
        $this->assertCount(0, $this->runs($id));

        Subscription::confirm($subscriber['id']);
        $this->assertCount(1, $this->runs($id));
    }

    public function test_a_tag_given_while_unsubscribed_starts_nothing_when_they_come_back()
    {
        $list = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        $tag  = TagsRepository::create('churned');
        $id   = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('We miss you')]);

        Subscription::subscribe('gone@example.org', $list);
        $subscriber = Subscribers::get_by_email('gone@example.org');
        Subscription::confirm($subscriber['id']);
        Subscription::unsubscribe($subscriber['id']);

        // The admin tags them after they left; later they sign up again, on a form with no tags.
        TagsRepository::add_to_subscribers([$tag], [$subscriber['id']]);
        Subscription::subscribe('gone@example.org', $list);
        Subscription::confirm($subscriber['id']);

        $this->assertCount(0, $this->runs($id));
    }

    public function test_tags_remembered_while_an_automation_was_off_do_not_start_on_a_later_confirmation()
    {
        $news   = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        $offers = ListsRepository::create(['name' => 'Offers', 'double_optin' => 1]);
        $tag    = TagsRepository::create('ebook');
        $id     = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('Ebook')]);

        Subscription::subscribe('paused@example.org', $news, ['tags' => [$tag]]);
        $subscriber = Subscribers::get_by_email('paused@example.org');

        // Switched off while they confirm, back on before they confirm another list.
        Repo::update($id, ['status' => Repo::STATUS_DRAFT]);
        Subscription::confirm($subscriber['id']);
        Repo::update($id, ['status' => Repo::STATUS_LIVE]);

        Subscription::subscribe('paused@example.org', $offers);
        Subscription::confirm($subscriber['id']);

        $this->assertCount(0, $this->runs($id));
    }

    public function test_a_form_tag_on_a_single_opt_in_list_starts_straight_away()
    {
        $list = ListsRepository::create(['name' => 'Open', 'double_optin' => 0]);
        $tag  = TagsRepository::create('ebook');
        $id   = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('Ebook')]);

        Subscription::subscribe('open@example.org', $list, ['tags' => [$tag]]);

        $this->assertCount(1, $this->runs($id));
    }

    public function test_signing_up_again_with_a_tag_they_still_have_starts_nothing_new()
    {
        $list  = ListsRepository::create(['name' => 'Open', 'double_optin' => 0]);
        $ebook = TagsRepository::create('ebook');
        $gear  = TagsRepository::create('gear');
        $id    = $this->automation_for('tag_added', ['tag_id' => $ebook, 'runs' => 'every'], [$this->email_step('Ebook')]);
        $other = $this->automation_for('tag_added', ['tag_id' => $gear], [$this->email_step('Gear')]);

        Subscription::subscribe('again@example.org', $list, ['tags' => [$ebook]]);
        $this->assertCount(1, $this->runs($id));

        // The same form again: they still have the tag, so the series doesn't start a second time.
        Subscription::subscribe('again@example.org', $list, ['tags' => [$ebook]]);
        $this->assertCount(1, $this->runs($id));

        // Another form with a tag they don't have yet starts that tag's automation.
        Subscription::subscribe('again@example.org', $list, ['tags' => [$ebook, $gear]]);
        $this->assertCount(1, $this->runs($id));
        $this->assertCount(1, $this->runs($other));
    }

    public function test_a_subscriber_signed_up_to_another_list_gets_its_tags_only_once_they_confirm_it()
    {
        $news   = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        $offers = ListsRepository::create(['name' => 'Offers', 'double_optin' => 1]);
        $tag    = TagsRepository::create('offers');
        $id     = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('Offers')]);

        Subscription::subscribe('known@example.org', $news);
        $subscriber = Subscribers::get_by_email('known@example.org');
        Subscription::confirm($subscriber['id']);

        // Anyone can type a known subscriber's address into a form.
        Subscription::subscribe('known@example.org', $offers, ['tags' => [$tag]]);
        $this->assertCount(0, $this->runs($id), 'Nothing starts before they agree to the list');
        $this->assertNotContains($tag, array_map('intval', TagsRepository::ids_for_subscribers([$subscriber['id']])[$subscriber['id']] ?? []), 'Nor are they tagged');

        Subscription::confirm($subscriber['id'], [$offers]);
        $this->assertCount(1, $this->runs($id));
    }

    public function test_tags_start_only_with_the_list_they_came_with()
    {
        $news   = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        $offers = ListsRepository::create(['name' => 'Offers', 'double_optin' => 1]);
        $ebook  = TagsRepository::create('ebook');
        $deals  = TagsRepository::create('deals');
        $first  = $this->automation_for('tag_added', ['tag_id' => $ebook], [$this->email_step('Ebook')]);
        $second = $this->automation_for('tag_added', ['tag_id' => $deals], [$this->email_step('Deals')]);

        Subscription::subscribe('two@example.org', $news, ['tags' => [$ebook]]);
        Subscription::subscribe('two@example.org', $offers, ['tags' => [$deals]]);
        $subscriber = Subscribers::get_by_email('two@example.org');

        Subscription::confirm($subscriber['id'], [$news]);
        $this->assertCount(1, $this->runs($first));
        $this->assertCount(0, $this->runs($second), 'Offers is not confirmed yet');

        Subscription::confirm($subscriber['id'], [$offers]);
        $this->assertCount(1, $this->runs($second));
    }

    public function test_only_the_request_that_confirms_starts_anything()
    {
        $list = ListsRepository::create(['name' => 'News', 'double_optin' => 1]);
        Subscription::subscribe('clicks@example.org', $list);
        $subscriber = Subscribers::get_by_email('clicks@example.org');

        $fired = 0;
        $count = function () use (&$fired) { $fired++; };
        add_action('mo_subscriber_confirmed', $count);

        // Two requests both found the list pending; the other one confirmed it first.
        $confirm_first = function ($query) use ($subscriber, $list) {
            static $done = false;
            if ( ! $done && false !== strpos($query, Subscribers::memberships_table()) && 0 === stripos(ltrim($query), 'UPDATE')) {
                $done = true;
                global $wpdb;
                $wpdb->query($wpdb->prepare('UPDATE ' . Subscribers::memberships_table() . " SET status = 'subscribed' WHERE subscriber_id = %d AND list_id = %d", $subscriber['id'], $list));
            }

            return $query;
        };
        add_filter('query', $confirm_first);
        Subscription::confirm($subscriber['id']);
        remove_filter('query', $confirm_first);
        remove_action('mo_subscriber_confirmed', $count);

        $this->assertSame(0, $fired);
        $this->assertSame(Subscribers::STATUS_SUBSCRIBED, Subscribers::get($subscriber['id'])['status']);
        $this->assertSame(0, Subscribers::confirm($subscriber['id']));
    }

    public function test_someone_who_unsubscribes_while_waiting_gets_nothing_more()
    {
        $list = ListsRepository::create(['name' => 'Tagged', 'double_optin' => 0]);
        Subscription::subscribe('leaver@example.org', $list);
        $subscriber = Subscribers::get_by_email('leaver@example.org');
        $tag        = TagsRepository::create('leaver');
        $id         = $this->automation_for('tag_added', ['tag_id' => $tag], [['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'days']], $this->email_step('Later')]);

        TagsRepository::add_to_subscribers([$tag], [$subscriber['id']]);
        $run = $this->runs($id)[0];

        global $wpdb;
        $wpdb->update(Subscribers::table(), ['status' => Subscribers::STATUS_UNSUBSCRIBED], ['id' => $subscriber['id']]);
        $this->make_due($run['id']);

        $this->assertCount(0, $this->deliver());
        $this->assertSame('not_subscribed', Repo::get_run($run['id'])['stop_reason']);
    }

    public function test_bulk_tagging_with_a_tag_nobody_automates_does_no_per_person_work()
    {
        $list = ListsRepository::create(['name' => 'Bulk', 'double_optin' => 0]);
        $ids  = [];
        for ($i = 0; $i < 50; $i++) {
            Subscription::subscribe("bulk$i@example.org", $list);
            $ids[] = Subscribers::get_by_email("bulk$i@example.org")['id'];
        }
        $watched   = TagsRepository::create('watched');
        $unwatched = TagsRepository::create('unwatched');
        $this->automation_for('tag_added', ['tag_id' => $watched]);

        global $wpdb;
        $before = $wpdb->num_queries;
        do_action('mo_subscriber_tags_added', array_fill_keys($ids, [$unwatched]));

        $this->assertLessThanOrEqual(2, $wpdb->num_queries - $before);
    }

    protected function signup($campaign_id, $email = 'signup@example.org', $name = 'Maya Green')
    {
        \MailOptin\Core\AjaxHandler::track_conversion($campaign_id, [
            'optin_campaign_id' => $campaign_id, 'optin_campaign_type' => 'inpost', 'name' => $name, 'email' => $email,
            'custom_fields' => '[]', 'user_agent' => '', 'conversion_page' => 'https://example.org/spring/', 'referrer' => '', 'meta_data' => '[]',
        ]);
    }

    public function test_a_sign_up_through_the_chosen_campaign_starts_it_once()
    {
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Spring sign-up', 'BareMetal', 'inpost');
        $other    = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Other form', 'BareMetal', 'inpost');
        $id       = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign, 'runs' => 'once'], [$this->email_step('Thanks {{signup.first_name|friend}}')]);
        $any      = $this->automation_for('optin_signup', ['optin_campaign_id' => 0, 'runs' => 'every'], [$this->email_step('Hi')]);

        $this->signup($other);
        $this->assertCount(0, $this->runs($id), 'Another campaign doesn\'t start it');
        $this->assertCount(1, $this->runs($any), '"Any campaign" does');

        $this->signup($campaign);
        // Part-way through "any campaign" already: not started again (the engine's rule for every trigger).
        $this->assertCount(1, $this->runs($any));
        $this->signup($campaign, 'second@example.org');
        $this->assertCount(2, $this->runs($any));

        // Signing up again, even after their run has finished, doesn't start a "once" automation again.
        global $wpdb;
        $wpdb->update(Repo::runs_table(), ['status' => Repo::RUN_STOPPED], ['automation_id' => $id]);
        $this->signup($campaign);
        $runs = array_values(array_filter($this->runs($id), function ($r) { return 'signup@example.org' === $r['email']; }));
        $this->assertCount(1, $runs, 'Runs once per person');

        $run     = Repo::get_run($runs[0]['id']);
        $trigger = Triggers::get_instance()->get('optin_signup');
        $this->assertSame('Thanks Maya, from Spring sign-up on https://example.org/spring/', Engine::replace_placeholders('Thanks {{signup.first_name|friend}}, from {{signup.campaign}} on {{signup.page}}', $trigger, $run, false));
        $this->assertStringContainsString('Spring sign-up', $trigger->summary(['optin_campaign_id' => $campaign]));
    }

    public function test_a_split_test_variant_counts_as_its_parent()
    {
        $parent  = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Parent', 'BareMetal', 'inpost');
        $variant = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Variant', 'BareMetal', 'inpost');
        \MailOptin\Core\Repositories\OptinCampaignMeta::add_campaign_meta($variant, 'split_test_parent', $parent);
        $id = $this->automation_for('optin_signup', ['optin_campaign_id' => $parent], [$this->email_step('Hi')]);

        $this->signup($variant, 'variant@example.org');
        $this->assertCount(1, $this->runs($id));
        $this->assertArrayNotHasKey($variant, \MailOptin\Core\Automations\Triggers\OptinSignup::campaign_choices(), 'Variants aren\'t offered in the picker');
    }

    public function test_add_ons_can_add_checks_placeholders_context_and_a_stop_reason()
    {
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Offer', 'BareMetal', 'inpost');
        $id       = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign], [
            ['type' => Repo::STEP_WAIT, 'settings' => ['amount' => 1, 'unit' => 'days']],
            $this->email_step('Your {{offer.thing}}'),
        ]);

        $context = function ($context) { $context['thing'] = 'narcissus'; return $context; };
        $checks  = function ($checks) { $checks['not_bought'] = ['label' => 'they haven\'t bought it', 'callback' => '__return_true']; return $checks; };
        $holders = function ($p) { $p['offer.thing'] = ['label' => 'Thing', 'value' => function ($c) { return $c['thing'] ?? ''; }, 'sample' => 'x']; return $p; };
        $stop    = function ($reason, $run) { return 'bought@example.org' === $run['email'] ? 'purchased' : $reason; };
        add_filter('mailoptin_optin_signup_trigger_context', $context);
        add_filter('mailoptin_optin_signup_trigger_checks', $checks);
        add_filter('mailoptin_optin_signup_trigger_placeholders', $holders);
        add_filter('mailoptin_optin_signup_trigger_stop_reason', $stop, 10, 2);

        $trigger = Triggers::get_instance()->get('optin_signup');
        $this->assertArrayHasKey('not_bought', Engine::checks($trigger));

        $this->signup($campaign, 'keen@example.org');
        $this->signup($campaign, 'bought@example.org');
        $runs = $this->runs($id);
        $this->assertCount(2, $runs);

        $keen = array_column(array_map(function ($r) { return Repo::get_run($r['id']); }, $runs), null, 'email')['keen@example.org'];
        $this->assertSame('Your narcissus', Engine::replace_placeholders('Your {{offer.thing}}', $trigger, $keen, false));

        foreach ($runs as $run) $this->make_due($run['id']);
        Engine::get_instance()->run(time() + 5);
        $by_email = array_column(array_map(function ($r) { return Repo::get_run($r['id']); }, $runs), null, 'email');
        $this->assertSame('purchased', $by_email['bought@example.org']['stop_reason']);
        $this->assertSame('', (string)$by_email['keen@example.org']['stop_reason']);

        remove_filter('mailoptin_optin_signup_trigger_context', $context);
        remove_filter('mailoptin_optin_signup_trigger_checks', $checks);
        remove_filter('mailoptin_optin_signup_trigger_placeholders', $holders);
        remove_filter('mailoptin_optin_signup_trigger_stop_reason', $stop, 10);
    }

    public function test_a_sign_up_costs_nothing_without_a_live_automation()
    {
        global $wpdb;
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Quiet', 'BareMetal', 'inpost');
        Triggers::get_instance()->get('optin_signup');

        $trigger = new \MailOptin\Core\Automations\Triggers\OptinSignup();
        $before  = $wpdb->num_queries;
        $trigger->signed_up(['email' => 'quiet@example.org'], $campaign);
        $this->assertLessThanOrEqual(1, $wpdb->num_queries - $before);
    }

    public function test_on_a_double_opt_in_list_it_waits_until_they_confirm()
    {
        $list     = ListsRepository::create(['name' => 'Confirm first', 'double_optin' => 1]);
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Double', 'BareMetal', 'inpost');
        $id       = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign], [$this->email_step('Hi')]);

        Subscription::subscribe('stranger@example.org', $list);
        $this->signup($campaign, 'stranger@example.org');
        $this->assertCount(0, $this->runs($id), 'Nothing is sent to an address that hasn\'t confirmed');
        $this->assertCount(1, get_transient(\MailOptin\Core\Automations\Triggers\OptinSignup::PENDING_PREFIX . md5('stranger@example.org')), 'Only the sign-up waits, nothing else');

        Subscription::confirm(Subscribers::get_by_email('stranger@example.org')['id']);
        $this->assertCount(1, $this->runs($id), 'It starts once they confirm');
    }

    public function test_someone_who_confirms_three_weeks_later_still_gets_what_they_signed_up_for()
    {
        $list     = ListsRepository::create(['name' => 'Ebook', 'double_optin' => 1]);
        $tag      = TagsRepository::create('ebook');
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Late', 'BareMetal', 'inpost');
        $signup   = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign], [$this->email_step('Hi')]);
        $tagged   = $this->automation_for('tag_added', ['tag_id' => $tag], [$this->email_step('Ebook')]);

        Subscription::subscribe('late@example.org', $list, ['tags' => [$tag]]);
        $this->signup($campaign, 'late@example.org');
        $subscriber = Subscribers::get_by_email('late@example.org');

        // Three weeks pass before they click the link.
        $keys = [
            \MailOptin\Core\Automations\Triggers\OptinSignup::PENDING_PREFIX . md5('late@example.org'),
            Subscription::HELD_TAGS_PREFIX . $subscriber['id'],
        ];
        foreach ($keys as $key) {
            $expires = (int)get_option('_transient_timeout_' . $key);
            $this->assertGreaterThan(time(), $expires, $key);
            update_option('_transient_timeout_' . $key, $expires - 21 * DAY_IN_SECONDS, false);
        }

        Subscription::confirm($subscriber['id']);
        $this->assertCount(1, $this->runs($signup), 'The signup automation starts');
        $this->assertCount(1, $this->runs($tagged), 'The tag automation starts');
    }

    public function test_one_address_can_only_start_so_many_in_an_hour()
    {
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Flood', 'BareMetal', 'inpost');
        $id       = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign], [$this->email_step('Hi')]);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $limit = function () { return 3; };
        add_filter('mailoptin_optin_signup_trigger_ip_limit', $limit);

        for ($i = 0; $i < 5; $i++) $this->signup($campaign, "flood$i@example.org");

        remove_filter('mailoptin_optin_signup_trigger_ip_limit', $limit);
        unset($_SERVER['REMOTE_ADDR']);
        $this->assertCount(3, $this->runs($id));
    }

    public function test_a_made_up_forwarding_header_does_not_reset_the_sign_up_limit()
    {
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Spoof', 'BareMetal', 'inpost');
        $id       = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign], [$this->email_step('Hi')]);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.61';
        $limit = function () { return 2; };
        add_filter('mailoptin_optin_signup_trigger_ip_limit', $limit);

        for ($i = 0; $i < 4; $i++) {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.' . ($i + 1);
            $_SERVER['HTTP_CLIENT_IP']       = '192.0.2.' . ($i + 1);
            $this->signup($campaign, "spoof$i@example.org");
        }

        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP']);
        $this->assertCount(2, $this->runs($id));

        // The address comes from the same filter as the sign-up limit, so a site behind a proxy sets it once.
        $other = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Proxy', 'BareMetal', 'inpost');
        $id2   = $this->automation_for('optin_signup', ['optin_campaign_id' => $other], [$this->email_step('Hi')]);
        $real  = function () { return '198.51.100.88'; };
        add_filter('mo_confirmation_rate_limit_ip', $real);
        for ($i = 0; $i < 4; $i++) {
            $_SERVER['REMOTE_ADDR'] = '10.0.0.' . ($i + 1);
            $this->signup($other, "proxy$i@example.org");
        }

        remove_filter('mo_confirmation_rate_limit_ip', $real);
        remove_filter('mailoptin_optin_signup_trigger_ip_limit', $limit);
        unset($_SERVER['REMOTE_ADDR']);
        $this->assertCount(2, $this->runs($id2));
    }

    public function test_the_page_placeholder_only_links_to_this_site_and_one_sign_up_starts_once()
    {
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Links', 'BareMetal', 'inpost');
        $id       = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign, 'runs' => 'every'], [$this->email_step('Hi')]);
        $trigger  = Triggers::get_instance()->get('optin_signup');

        \MailOptin\Core\AjaxHandler::track_conversion($campaign, ['email' => 'phish@example.org', 'name' => str_repeat('A very long name ', 10), 'conversion_page' => 'https://evil.example.com/login']);
        // The same sign-up reported by the success hook too (lead bank on): still one run.
        do_action('mailoptin_optin_subscription_succeeded', $campaign, (object)['email' => 'phish@example.org', 'name' => 'x', 'conversion_page' => ''], []);
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);

        $run = Repo::get_run($runs[0]['id']);
        $this->assertSame('', Engine::replace_placeholders('{{signup.page}}', $trigger, $run, false));
        $this->assertLessThanOrEqual(60, mb_strlen($run['context']['name']));
        $this->assertSame($campaign, $run['context']['signup_campaign_id']);
    }

    public function test_a_date_whose_time_fell_between_two_scans_is_not_missed()
    {
        $list  = ListsRepository::create(['name' => 'Birthdays', 'double_optin' => 0]);
        $field = Fields::create(['label' => 'Birthday', 'type' => Fields::TYPE_DATE]);
        $field = is_array($field) ? $field['id'] : $field;
        $day   = new \DateTimeImmutable('yesterday', wp_timezone());

        Subscription::subscribe('yesterday@example.org', $list);
        Fields::set_values(Subscribers::get_by_email('yesterday@example.org')['id'], [$field => $day->format('1990-m-d')]);

        $id      = $this->automation_for('date_field', ['field_id' => $field, 'days_before' => 0, 'time' => '23:30']);
        $trigger = Triggers::get_instance()->get('date_field');

        // Just made: only from today on.
        $trigger->scan(Repo::get($id));
        $this->assertCount(0, $this->runs($id));

        // Last looked at 23:10 yesterday, before the time: they start now, once.
        Repo::set_cursor($id, $day->setTime(23, 10)->getTimestamp());
        $trigger->scan(Repo::get($id));
        $trigger->scan(Repo::get($id));
        $this->assertSame(['yesterday@example.org'], array_column($this->runs($id), 'email'));
        $this->assertSame($day->format('Y'), $this->runs($id)[0]['trigger_ref']);

        // Looked at 23:40 yesterday: that day was done.
        $other = $this->automation_for('date_field', ['field_id' => $field, 'days_before' => 0, 'time' => '23:30']);
        Repo::set_cursor($other, $day->setTime(23, 40)->getTimestamp());
        $trigger->scan(Repo::get($other));
        $this->assertCount(0, $this->runs($other));
    }

    public function test_merging_a_tag_keeps_the_automations_that_use_it()
    {
        $list = ListsRepository::create(['name' => 'All', 'double_optin' => 0]);
        $old  = TagsRepository::create('customer');
        $new  = TagsRepository::create('customers');
        $id   = $this->automation_for('tag_added', ['tag_id' => $old]);
        $not  = Repo::create(['name' => 'Others', 'trigger_id' => 'list_joined', 'trigger_settings' => ['list_id' => $list], 'audience' => ['exclude_tag_ids' => [$old]], 'status' => Repo::STATUS_LIVE]);

        Subscription::subscribe('before@example.org', $list);
        TagsRepository::add_to_subscribers([$old], [Subscribers::get_by_email('before@example.org')['id']]);
        $this->assertCount(1, $this->runs($id));

        TagsRepository::merge($old, $new);
        Repo::flush_cache();

        $this->assertSame($new, (int)Repo::get($id)['trigger_settings']['tag_id']);
        $this->assertSame([$new], Repo::get($not)['audience']['exclude_tag_ids']);

        // Someone part-way through carries on; someone tagged now starts.
        $this->make_due($this->runs($id)[0]['id']);
        Engine::get_instance()->run(time() + 5);
        $this->assertSame('', Repo::get_run($this->runs($id)[0]['id'])['stop_reason']);

        Subscription::subscribe('after@example.org', $list);
        TagsRepository::add_to_subscribers([$new], [Subscribers::get_by_email('after@example.org')['id']]);
        $this->assertContains('after@example.org', array_column($this->runs($id), 'email'));
    }

    public function test_people_who_confirmed_are_not_held_to_the_limit_per_address()
    {
        $list     = ListsRepository::create(['name' => 'Confirmed', 'double_optin' => 1]);
        $campaign = \MailOptin\Core\Repositories\OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Office', 'BareMetal', 'inpost');
        $id       = $this->automation_for('optin_signup', ['optin_campaign_id' => $campaign], [$this->email_step('Hi')]);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
        $limit = function () { return 1; };
        add_filter('mailoptin_optin_signup_trigger_ip_limit', $limit);

        foreach (['a@example.org', 'b@example.org', 'c@example.org'] as $email) {
            Subscription::subscribe($email, $list);
            Subscribers::confirm(Subscribers::get_by_email($email)['id']);
            $this->signup($campaign, $email);
        }
        $this->assertCount(3, $this->runs($id));
        $this->assertFalse(get_transient(Engine::IP_LIMIT_NOTICE));

        $this->signup($campaign, 'x@example.org');
        $this->signup($campaign, 'y@example.org');
        $this->assertCount(4, $this->runs($id));
        $this->assertNotFalse(get_transient(Engine::IP_LIMIT_NOTICE), 'And the Automations screen says so.');

        remove_filter('mailoptin_optin_signup_trigger_ip_limit', $limit);
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function test_the_hour_of_the_limit_ends_an_hour_after_it_began()
    {
        $this->assertTrue(Engine::ip_allows('mo_test_ip_', '203.0.113.5', 2));
        $key = 'mo_test_ip_' . md5('203.0.113.5');
        list(, $ends) = get_transient($key);

        set_transient($key, [1, $ends - 600]);
        $this->assertTrue(Engine::ip_allows('mo_test_ip_', '203.0.113.5', 2));
        $this->assertSame($ends - 600, get_transient($key)[1], 'Another one does not start it over.');
        $this->assertFalse(Engine::ip_allows('mo_test_ip_', '203.0.113.5', 2));

        set_transient($key, [2, time() - 1]);
        $this->assertTrue(Engine::ip_allows('mo_test_ip_', '203.0.113.5', 2));
    }
}
