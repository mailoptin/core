<?php

namespace MailOptin\Core\Automations\Triggers;

use MailOptin\Core\Automations\AbstractTrigger;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use MailOptin\Core\Repositories\TagsRepository;

/**
 * Someone gets a tag, from a form, an import, a bulk action or the API.
 */
class TagAdded extends AbstractTrigger
{
    /** Tags given to a double opt-in signup while it waits to confirm, by subscriber id. */
    const PENDING_PREFIX = 'mo_tag_added_pending_';

    public function id()
    {
        return 'tag_added';
    }

    public function group()
    {
        return __('Subscribers', 'mailoptin');
    }

    public function label()
    {
        return __('Someone gets a tag', 'mailoptin');
    }

    public function description()
    {
        return __('From a form, an import, a bulk action or the API. From a form on a double opt-in list, when they confirm. Signing up again while they still have the tag doesn\'t start it again.', 'mailoptin');
    }

    public function tip()
    {
        return __('Tags suit interests: write about what the tag means, and remove the tag to stop the series for someone.', 'mailoptin');
    }

    public function is_available()
    {
        return TagsRepository::is_ready();
    }

    public function default_runs()
    {
        return 'once';
    }

    public function settings_fields()
    {
        return [
            'tag_id' => [
                'label'   => __('Tag', 'mailoptin'),
                'type'    => 'select',
                'options' => function () {
                    return TagsRepository::names();
                },
            ],
            'runs'   => [
                'label'   => __('Runs for each person', 'mailoptin'),
                'type'    => 'radio',
                'options' => ['once' => __('Once', 'mailoptin'), 'every' => __('Each time it\'s added back after being removed', 'mailoptin')],
                'default' => 'once',
            ],
        ];
    }

    public function requires_subscription()
    {
        return true;
    }

    public function stops_when()
    {
        return __('The tag is removed, or they unsubscribe.', 'mailoptin');
    }

    public function count_recent($automation)
    {
        $tag_id = absint($automation['trigger_settings']['tag_id'] ?? 0);

        if ( ! $tag_id) return null;

        $join  = 'INNER JOIN ' . TagsRepository::links_table() . ' st ON st.subscriber_id = s.id AND st.tag_id = %d';
        $since = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
        $total = \MailOptin\Core\Automations\Engine::count_audience([], $join, ['st.created_at >= %s'], [$tag_id, $since]);
        // With no segment or tags to leave out, everyone counted matches.
        $match = \MailOptin\Core\Automations\Engine::audience_is_everyone($automation['audience']) ? $total : \MailOptin\Core\Automations\Engine::count_audience($automation['audience'], $join, ['st.created_at >= %s'], [$tag_id, $since]);

        if (null === $match) return null;

        return ['matched' => $match, 'total' => (int)$total, 'label' => __('subscribers who got the tag in the last 30 days', 'mailoptin')];
    }

    public function listen()
    {
        add_action('mo_subscriber_tags_added', [$this, 'tagged']);
        // A double opt-in signup is tagged while it waits for confirmation, when it can't start
        // anything yet: its tags start their automations once it is confirmed.
        add_action('mo_subscriber_confirmed', [$this, 'confirmed'], 20);
    }

    /**
     * They confirmed: start what the tags they got while waiting would have started. Only those:
     * tags they had before, or got while already subscribed, were handled when they were added.
     */
    public function confirmed($subscriber_id)
    {
        $key = self::PENDING_PREFIX . absint($subscriber_id);

        // With no automation watching a tag there's nothing to start, and what was remembered goes: it
        // belongs to this confirmation, not to a later one once an automation is switched back on.
        if (empty(\MailOptin\Core\Repositories\AutomationsRepository::live_for_trigger($this->id()))) {
            delete_transient($key);

            return;
        }

        $pending = get_transient($key);

        if ( ! is_array($pending)) return;

        delete_transient($key);

        // Still tagged: a tag removed before they confirmed starts nothing.
        $tag_ids = TagsRepository::ids_for_subscribers([$subscriber_id])[(int)$subscriber_id] ?? [];
        $tag_ids = array_values(array_intersect(array_map('absint', array_keys($pending)), array_map('absint', $tag_ids)));

        if ( ! empty($tag_ids)) $this->tagged([(int)$subscriber_id => $tag_ids]);
    }

    public function tagged($added)
    {
        // Bulk tagging can add tags to thousands of people at once: only look anyone up when a
        // live automation watches one of the tags.
        $watched = array_map(function ($automation) {
            return absint($automation['trigger_settings']['tag_id'] ?? 0);
        }, \MailOptin\Core\Repositories\AutomationsRepository::live_for_trigger($this->id()));

        if (empty($watched)) return;

        foreach ((array)$added as $subscriber_id => $tag_ids) {
            $tag_ids = array_intersect(array_map('absint', (array)$tag_ids), $watched);

            if (empty($tag_ids)) continue;

            $subscriber = Subscribers::get($subscriber_id);

            if ( ! $subscriber) continue;

            // Waiting to confirm, they can't start anything yet: remember these for confirmed(). A signup
            // adds its tags once it has made them pending (Subscription::subscribe), so this includes
            // someone who unsubscribed and signs up again. Tags an admin gives someone who unsubscribed
            // are not remembered: they start nothing, now or if that person comes back.
            if (Subscribers::STATUS_PENDING === $subscriber['status']) {
                $key     = self::PENDING_PREFIX . absint($subscriber_id);
                $pending = get_transient($key);
                $pending = is_array($pending) ? $pending : [];
                foreach ($tag_ids as $tag_id) $pending[absint($tag_id)] = true;
                set_transient($key, $pending, self::CONFIRM_WAIT_DAYS * DAY_IN_SECONDS);
                continue;
            }

            // When they got the tag makes each tagging its own event, and the same tagging seen twice
            // (when it's added, then again when they confirm) one event.
            $added_at = TagsRepository::added_at($subscriber_id);

            foreach ($tag_ids as $tag_id) {
                $when = preg_replace('/\D/', '', $added_at[$tag_id] ?? '') ?: gmdate('YmdHis');

                $this->start($subscriber['email'], 'tag-' . absint($tag_id) . '-' . $when, ['tag_id' => absint($tag_id)]);
            }
        }
    }

    public function matches($context, $settings, $audience)
    {
        return absint($settings['tag_id'] ?? 0) === absint($context['tag_id'] ?? 0);
    }

    public function stop_reason($run)
    {
        if ( ! $run['subscriber_id']) return '';

        $tag_ids = TagsRepository::ids_for_subscribers([$run['subscriber_id']])[$run['subscriber_id']] ?? [];

        return in_array(absint($run['context']['tag_id'] ?? 0), array_map('intval', $tag_ids), true) ? '' : 'tag_removed';
    }

    public function placeholders()
    {
        return [
            'tag.name' => [
                'label'  => __('Tag name', 'mailoptin'),
                'value'  => function ($context) {
                    return TagsRepository::names()[absint($context['tag_id'] ?? 0)] ?? '';
                },
                'sample' => 'vip',
            ],
        ];
    }
}
