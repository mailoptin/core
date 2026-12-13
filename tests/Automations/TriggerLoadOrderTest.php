<?php

namespace MailOptin\Tests\Core\Automations;

use MailOptin\Core\Audience\PreferenceCentre;
use MailOptin\Core\Audience\PublicEndpoints;
use MailOptin\Core\Audience\Tracking;
use MailOptin\Core\Automations\Engine;
use MailOptin\Core\Automations\Triggers;
use WP_UnitTestCase;

/**
 * The confirm link, the preference centre and tracking are handled on "init" and fire
 * mo_subscriber_confirmed / mo_subscriber_subscribed there. Triggers must be listening
 * by then, or a double opt-in confirmation never starts an automation.
 */
class TriggerLoadOrderTest extends WP_UnitTestCase
{
    public function test_before_init_triggers_load_ahead_of_every_mailoptin_endpoint()
    {
        $loader = [Triggers::get_instance(), 'load'];
        $count  = $GLOBALS['wp_actions']['init'] ?? null;
        $hooked = has_action('init', $loader);

        // As on a real request: Engine is created before "init" runs.
        unset($GLOBALS['wp_actions']['init']);
        if (false !== $hooked) remove_action('init', $loader, $hooked);

        try {
            Engine::register_trigger_loading();
            $priority = has_action('init', $loader);
        } finally {
            remove_action('init', $loader, Engine::LOAD_TRIGGERS_PRIORITY);
            if (false !== $hooked) add_action('init', $loader, $hooked);
            if (null !== $count) $GLOBALS['wp_actions']['init'] = $count;
        }

        $this->assertSame(Engine::LOAD_TRIGGERS_PRIORITY, $priority);

        $endpoints = [
            'confirm link'      => [PublicEndpoints::get_instance(), 'handle_request'],
            'preference centre' => [PreferenceCentre::get_instance(), 'handle_request'],
            'tracking'          => [Tracking::get_instance(), 'handle_request'],
            'unsubscribe'       => [Engine::get_instance(), 'unsubscribe_request'],
        ];

        foreach ($endpoints as $name => $callback) {
            $endpoint_priority = has_action('init', $callback);
            $this->assertIsInt($endpoint_priority, "The $name handler is hooked on init.");
            $this->assertLessThan($endpoint_priority, $priority, "Triggers load before the $name handler.");
        }
    }
}
