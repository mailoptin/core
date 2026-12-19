<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Audience\Sources\AbstractSource;
use MailOptin\Core\Audience\Sources\Sources;
use MailOptin\Core\Automations\Carts;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use WP_UnitTestCase;

/**
 * Options and checks read on every page view cost no query once they are known.
 */
class PageViewQueriesTest extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        foreach ([17, 20, 21, 22] as $version) DBUpdates::get_instance()->{'update_routine_' . $version}();
    }

    protected function autoload($option)
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare("SELECT autoload FROM $wpdb->options WHERE option_name = %s", $option));
    }

    protected function queries_during(callable $callback)
    {
        $queries = [];
        $spy     = function ($query) use (&$queries) {
            $queries[] = $query;

            return $query;
        };
        add_filter('query', $spy);
        $callback();
        remove_filter('query', $spy);

        return $queries;
    }

    public function test_db_update_28_adds_autoloaded_options_and_the_subscribers_key_and_is_safe_to_run_twice()
    {
        global $wpdb;

        // The ALTER TABLEs commit the test's transaction, so the rollback after this test can't undo the
        // option changes below: put the two options back as they were, and commit that, at the end.
        $options = $wpdb->get_results($wpdb->prepare("SELECT * FROM $wpdb->options WHERE option_name IN (%s, %s)", Carts::LIVE_OPTION, Sources::OPTION), ARRAY_A);

        $subscribers = Subscribers::table();
        $wpdb->query("ALTER TABLE $subscribers DROP INDEX created_at");
        delete_option(Carts::LIVE_OPTION);
        // Saved before, without autoload.
        delete_option(Sources::OPTION);
        add_option(Sources::OPTION, ['woo' => ['mode' => 'agreed']], '', 'no');

        $wpdb->suppress_errors(false);
        $wpdb->last_error = '';

        DBUpdates::get_instance()->update_routine_28();
        DBUpdates::get_instance()->update_routine_28();

        $this->assertSame('', $wpdb->last_error);
        $this->assertSame(['created_at', 'id'], $wpdb->get_col("SELECT Column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$subscribers' AND INDEX_NAME = 'created_at' ORDER BY SEQ_IN_INDEX"));

        $this->assertContains($this->autoload(Carts::LIVE_OPTION), ['yes', 'on']);
        $this->assertSame('0', (string)get_option(Carts::LIVE_OPTION));
        $this->assertContains($this->autoload(Sources::OPTION), ['yes', 'on']);
        $this->assertSame(['woo' => ['mode' => 'agreed']], get_option(Sources::OPTION), 'Saved settings are kept.');

        $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name IN (%s, %s)", Carts::LIVE_OPTION, Sources::OPTION));
        foreach ($options as $row) $wpdb->insert($wpdb->options, $row);
        $wpdb->query('COMMIT');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete(Carts::LIVE_OPTION, 'options');
        wp_cache_delete(Sources::OPTION, 'options');
    }

    public function test_db_update_28_keeps_a_live_cart_flag()
    {
        update_option(Carts::LIVE_OPTION, 1, true);

        DBUpdates::get_instance()->update_routine_28();

        $this->assertSame('1', (string)get_option(Carts::LIVE_OPTION));
    }

    public function test_source_table_checks_are_remembered()
    {
        global $wpdb;

        $check = new \ReflectionMethod(AbstractSource::class, 'table_exists');
        $check->setAccessible(true);
        delete_option(AbstractSource::TABLES_OPTION);

        $this->assertTrue($check->invoke(null, Subscribers::table()));
        $this->assertFalse($check->invoke(null, $wpdb->prefix . 'no_such_table'));

        $queries = $this->queries_during(function () use ($check, $wpdb) {
            $this->assertTrue($check->invoke(null, Subscribers::table()));
            $this->assertFalse($check->invoke(null, $wpdb->prefix . 'no_such_table'));
        });

        $this->assertSame([], preg_grep('/SHOW TABLES/', $queries));
        $this->assertContains($this->autoload(AbstractSource::TABLES_OPTION), ['yes', 'on']);

        // A missing table is looked for again after an hour: its plugin may have been installed.
        $known = get_option(AbstractSource::TABLES_OPTION);
        $known[$wpdb->prefix . 'no_such_table'][1] = time() - HOUR_IN_SECONDS - 1;
        update_option(AbstractSource::TABLES_OPTION, $known, true);

        $queries = $this->queries_during(function () use ($check, $wpdb) {
            $check->invoke(null, $wpdb->prefix . 'no_such_table');
        });

        $this->assertCount(1, preg_grep('/SHOW TABLES/', $queries));
    }
}
