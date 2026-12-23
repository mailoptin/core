<?php

namespace MailOptin\Core\Repositories;


use MailOptin\Core\Admin\Customizer\OptinForm\AbstractCustomizer;
use MailOptin\Core\Core;
use MailOptin\Core\PluginSettings\Settings;
use MailOptin\HubspotConnect\ConnectSettingsPage;
use function MailOptin\Core\cache_transform;

class OptinCampaignsRepository extends AbstractRepository
{
    /** @var array Filtered customizer defaults keyed by "{blog_id}_{optin_campaign_id}". */
    protected static $customizer_defaults_cache = [];

    /**
     * Check if an optin campaign name already exist.
     *
     * @param string $name
     *
     * @return bool
     */
    public static function campaign_name_exist($name)
    {
        $campaign_name = sanitize_text_field($name);
        $table         = parent::campaigns_table();
        $result        = parent::wpdb()->get_var(
            parent::wpdb()->prepare("SELECT name FROM $table WHERE name = %s", $campaign_name)
        );

        return ! empty($result);
    }

    /**
     * Is CTA button active for optin?
     *
     * @param $optin_campaign_id
     *
     * @return string
     */
    public static function is_cta_button_active($optin_campaign_id)
    {
        return self::get_merged_customizer_value($optin_campaign_id, 'display_only_button') === true;
    }

    public static function has_device_targeting_active($optin_campaign_id)
    {
        if (self::is_activated($optin_campaign_id)) {

            if (self::get_customizer_value($optin_campaign_id, 'device_targeting_hide_desktop', false)) {
                return true;
            }

            if (self::get_customizer_value($optin_campaign_id, 'device_targeting_hide_tablet', false)) {
                return true;
            }

            if (self::get_customizer_value($optin_campaign_id, 'device_targeting_hide_mobile', false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is optin campaign a split test variant?
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function is_split_test_variant($optin_campaign_id)
    {
        $optin_campaign_id = absint($optin_campaign_id);

        // implemented cache to ensure subsequent calls for same optin id
        // in single request return previous value.
        $cache_key = 'is_split_test_' . $optin_campaign_id;

        $callback = function () use ($optin_campaign_id) {
            return OptinCampaignMeta::get_campaign_meta(
                $optin_campaign_id,
                'split_test_parent',
                true
            );
        };

        $parent_optin_id = cache_transform($cache_key, $callback);

        return ! empty($parent_optin_id);
    }

    /**
     * Check if optin campaign is a split test whether parent or variant.
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function is_split_test_optin($optin_campaign_id)
    {
        return self::is_split_test_parent($optin_campaign_id) || self::get_split_parent_id($optin_campaign_id);
    }

    /**
     * Check if optin campaign is a parent split test. That is, does it has variants?
     *
     * @param int $parent_optin_id
     *
     * @return bool
     */
    public static function is_split_test_parent($parent_optin_id)
    {
        $response = OptinCampaignMeta::get_optin_id_by_meta_key_value('split_test_parent', $parent_optin_id);

        return ! empty($response);
    }

    /**
     * Check if optin campaign is a parent split test. That is, does it has variants?
     *
     * @param int $parent_optin_id
     *
     * @return int
     */
    public static function get_split_parent_id($variant_id)
    {
        $response = OptinCampaignMeta::get_meta_value_by_optin_campaign_id('split_test_parent', $variant_id);

        if (is_array($response) && ! empty($response)) {
            return absint($response[0]);
        }

        return false;
    }

    /**
     * Get all AB test variants belong to a parent optin ID.
     *
     * @param int $parent_optin_id
     *
     * @return array|mixed
     */
    public static function get_split_test_variant_ids($parent_optin_id)
    {
        return array_map('absint', OptinCampaignMeta::get_optin_id_by_meta_key_value('split_test_parent', $parent_optin_id));
    }

    /**
     * Check if the split test campaign is active. That is, it isn't paused.
     *
     * @param int $parent_optin_id
     *
     * @return bool
     */
    public static function is_split_test_active($parent_optin_id)
    {
        $variant_ids = self::get_split_test_variant_ids($parent_optin_id);

        // from the array of returned variants, use the first to determine if split test is active.
        return self::is_activated($variant_ids[0]);
    }

    /**
     * Pick a variant from group of variants including parent optin.
     *
     * @param $optin_campaign_id
     *
     * @return int
     */
    public static function choose_split_test_variant($optin_campaign_id)
    {
        $variant_ids = OptinCampaignsRepository::get_split_test_variant_ids($optin_campaign_id);

        $parent_optin_campaign_id = $optin_campaign_id;

        if ( ! empty($variant_ids)) {
            // Merge the main optin with the split tests,
            // shuffle the array, and set the optin to the first item in the array.
            $variant_ids[] = $optin_campaign_id;

            shuffle($variant_ids);
            $optin_campaign_id = $variant_ids[0];
        }

        if ( ! self::is_activated($optin_campaign_id)) {
            $optin_campaign_id = $parent_optin_campaign_id;
        }

        return absint($optin_campaign_id);
    }

    /**
     * End a split test. The chosen version takes the place of the campaign the test was made from, which keeps
     * its ID, so everywhere that campaign is embedded or linked goes on working. The other versions are deleted;
     * the submissions of the whole test stay with the campaign.
     *
     * @return bool false when the chosen campaign isn't part of the test
     */
    public static function end_split_test($parent_optin_id, $winner_optin_id)
    {
        $parent_optin_id = absint($parent_optin_id);
        $winner_optin_id = absint($winner_optin_id);
        $variant_ids     = self::get_split_test_variant_ids($parent_optin_id);

        if (in_array($winner_optin_id, $variant_ids, true)) {
            $winner      = self::get_optin_campaign_by_id($winner_optin_id);
            $parent_uuid = self::get_optin_campaign_uuid($parent_optin_id);

            // Its custom CSS may name the form by its unique ID.
            $settings = map_deep(self::get_settings_by_id($winner_optin_id), function ($value) use ($winner, $parent_uuid) {
                return is_string($value) ? str_replace($winner['uuid'], $parent_uuid, $value) : $value;
            });

            self::save_settings_by_id($parent_optin_id, $settings);
            parent::wpdb()->update(parent::campaigns_table(), ['optin_class' => $winner['optin_class']], ['id' => $parent_optin_id]);

            // Its counts, add-ons' (orders, revenue) included.
            foreach (array_keys((array)OptinCampaignMeta::get_campaign_meta($parent_optin_id, '', false)) as $key) {
                OptinCampaignMeta::delete_campaign_meta($parent_optin_id, $key);
            }
            foreach ((array)OptinCampaignMeta::get_campaign_meta($winner_optin_id, '', false) as $key => $values) {
                if ('split_test_parent' !== $key) OptinCampaignMeta::add_campaign_meta($parent_optin_id, $key, maybe_unserialize($values[0]));
            }
        } elseif ($winner_optin_id !== $parent_optin_id) {
            return false;
        }

        $prefix = parent::wpdb()->prefix;
        // Quietly: the last two aren't on every site.
        $quiet = parent::wpdb()->suppress_errors(true);

        foreach ($variant_ids as $variant_id) {
            foreach ([Core::conversions_table_name => 'optin_id', Core::subscribers_table_name => 'source_optin_id', 'mo_wheel_spins' => 'optin_id', 'mo_optin_advance_stat' => 'optin_id'] as $table => $column) {
                // IGNORE: somebody who spun the wheel of two versions keeps the first spin.
                parent::wpdb()->query("UPDATE IGNORE {$prefix}{$table} SET $column = $parent_optin_id WHERE $column = $variant_id");
            }

            self::delete_optin_campaign($variant_id);
        }

        parent::wpdb()->suppress_errors($quiet);

        self::merge_daily_stats($parent_optin_id, $variant_ids);

        // What was kept of its old design, such as its fonts, and the list of campaigns to show.
        self::burst_cache($parent_optin_id);
        self::burst_optin_ids_cache();

        return self::activate_campaign($parent_optin_id);
    }

    /**
     * Add the daily totals of a split test's versions to the campaign's. Analytics, a separate add-on, keeps them
     * for finished days, and reads those days from nowhere else.
     *
     * It must not be summing days meanwhile: it could write a version's totals after they were moved. While it is,
     * this is done a few minutes later.
     */
    public static function merge_daily_stats($campaign_id, $version_ids)
    {
        $table  = parent::wpdb()->prefix . 'mo_optin_stat_daily';
        $exists = parent::wpdb()->get_var(parent::wpdb()->prepare('SHOW TABLES LIKE %s', parent::wpdb()->esc_like($table)));

        if ( ! $version_ids || $exists !== $table) return;

        // Analytics' own lock. Like there, one of over ten minutes was left behind.
        $lock  = 'mo_advance_analytics_rolling_up';
        $since = (int)get_option($lock);
        if ($since && $since < time() - 10 * MINUTE_IN_SECONDS) delete_option($lock);

        if ( ! add_option($lock, time(), '', 'no')) {
            wp_schedule_single_event(time() + 5 * MINUTE_IN_SECONDS, 'mo_merge_daily_stats', [$campaign_id, $version_ids]);

            return;
        }

        $campaign_id = absint($campaign_id);
        $versions    = implode(',', array_map('absint', $version_ids));

        $added = parent::wpdb()->query(
            "INSERT INTO $table (date, optin_id, stat_type, dimension, value, value_hash, count)
             SELECT * FROM (
                SELECT date, $campaign_id AS optin_id, stat_type, dimension, MIN(value) AS value, value_hash, SUM(count) AS total
                FROM $table WHERE optin_id IN ($versions) GROUP BY date, stat_type, dimension, value_hash
             ) AS versions
             ON DUPLICATE KEY UPDATE count = $table.count + VALUES(count)"
        );
        if (false !== $added) parent::wpdb()->query("DELETE FROM $table WHERE optin_id IN ($versions)");

        delete_option($lock);

        // Its reports are cached for a few minutes.
        update_option('mo_advance_analytics_cache_gen', (int)get_option('mo_advance_analytics_cache_gen', 0) + 1, false);
    }

    /**
     * Count number of optin campaigns
     *
     * @return int
     */
    public static function campaign_count()
    {
        $table = parent::campaigns_table();

        return absint(parent::wpdb()->get_var("SELECT COUNT(*) FROM $table"));
    }

    /**
     * Add new optin campaign to database.
     *
     * @param string $name
     * @param string $class
     * @param string $type
     *
     * @return false|int
     */
    public static function add_optin_campaign($uuid, $name, $class, $type)
    {
        $response = parent::wpdb()->insert(
            parent::campaigns_table(),
            array(
                'uuid'        => $uuid,
                'name'        => stripslashes($name),
                'optin_class' => $class,
                'optin_type'  => $type
            ),
            array(
                '%s',
                '%s',
                '%s',
                '%s'
            )
        );

        self::burst_optin_ids_cache();

        return ! $response ? $response : parent::wpdb()->insert_id;
    }

    /**
     * optin campaign UUID.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function get_optin_campaign_uuid($optin_campaign_id)
    {
        // No campaign to look up; avoid a query that returns null and so is never cached by cache_transform().
        if ( ! absint($optin_campaign_id)) return null;

        $table = parent::campaigns_table();

        $cache_key = "campaign_uuid_$optin_campaign_id";

        if (($cache = wp_cache_get($cache_key)) !== false) {
            return $cache;
        }

        $result = parent::wpdb()->get_var(
            parent::wpdb()->prepare("SELECT uuid FROM $table WHERE id = %d", $optin_campaign_id)
        );
        // expiration is not set thus making it not expire-able because uuid never changes. take note.
        wp_cache_set($cache_key, $result);

        return $result;
    }

    /**
     * optin campaign name.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function get_optin_campaign_name($optin_campaign_id)
    {
        $cache_key = 'get_optin_campaign_name_' . $optin_campaign_id;

        if (($cache = wp_cache_get($cache_key)) !== false) {
            return $cache;
        }

        $table = parent::campaigns_table();

        $result = parent::wpdb()->get_var(
            parent::wpdb()->prepare("SELECT name FROM $table WHERE id = %d", $optin_campaign_id)
        );

        wp_cache_set($cache_key, $result);

        return $result;
    }

    /**
     * The optin campaign optin campaign PHP class.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function get_optin_campaign_class($optin_campaign_id)
    {
        // No campaign to look up; avoid a query that returns null and so is never cached by cache_transform().
        if ( ! absint($optin_campaign_id)) return null;

        $cache_key = 'get_optin_campaign_class_' . $optin_campaign_id;

        $callback = function () use ($optin_campaign_id) {

            $table = parent::campaigns_table();

            return parent::wpdb()->get_var(
                parent::wpdb()->prepare("SELECT optin_class FROM $table WHERE id =  %d", $optin_campaign_id)
            );
        };

        return cache_transform($cache_key, $callback);
    }

    /**
     * Changes the optin campaign class
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function set_optin_campaign_class($optin_campaign_id, $class)
    {
        //Burst cache
        self::burst_cache($optin_campaign_id);

        return parent::wpdb()->update(
            parent::campaigns_table(),
            [
                'optin_class' => $class
            ],
            ['id' => $optin_campaign_id],
            '%s',
            '%d'
        );
    }

    /**
     * The optin campaign type.
     *
     * @param int $optin_campaign_id
     *
     * @return string
     */
    public static function get_optin_campaign_type($optin_campaign_id)
    {
        // No campaign to look up; avoid a query that returns null and so is never cached by cache_transform().
        if ( ! absint($optin_campaign_id)) return null;

        $cache_key = 'get_optin_campaign_type_' . $optin_campaign_id;

        $callback = function () use ($optin_campaign_id) {

            $table = parent::campaigns_table();

            return parent::wpdb()->get_var(
                parent::wpdb()->prepare("SELECT optin_type FROM $table WHERE id = %d", $optin_campaign_id)
            );
        };

        return cache_transform($cache_key, $callback);
    }

    /**
     * Array of optin campaign IDs
     *
     * @param array $optin_types_exclude optin type to exclude from fetch.
     *
     * @return array
     */
    public static function get_optin_campaign_ids($optin_types_exclude = [])
    {
        $table = parent::campaigns_table();

        $sql = "SELECT id FROM $table";

        if ( ! empty($optin_types_exclude)) {

            $sql .= " WHERE NOT optin_type IN(" . implode(', ', array_fill(0, count($optin_types_exclude), '%s')) . ")";

            $sql = call_user_func_array([self::wpdb(), 'prepare'], array_merge([$sql], $optin_types_exclude));
        }

        return parent::wpdb()->get_col($sql);
    }

    /**
     * Get optin campaigns by type
     *
     * @param $optin_type
     *
     * @return array
     */
    public static function get_optin_campaigns_by_type($optin_type)
    {
        $table = parent::campaigns_table();

        return parent::wpdb()->get_results(
            parent::wpdb()->prepare("SELECT * FROM $table WHERE optin_type = %s",
                $optin_type
            )
        );
    }

    /**
     * Get optin campaigns by type
     *
     * @param array $optin_types
     *
     * @return array
     */
    public static function get_optin_campaigns_by_types($optin_types)
    {
        $table = parent::campaigns_table();

        return parent::wpdb()->get_results(
            parent::wpdb()->prepare("SELECT * FROM $table WHERE optin_type IN(" . implode(', ', array_fill(0, count($optin_types), '%s')) . ")",
                array_map('sanitize_text_field', $optin_types)
            )
        );
    }

    /**
     * Array of sidebar optin campaign IDs
     *
     * @return array
     */
    public static function get_sidebar_optin_ids()
    {
        $table = parent::campaigns_table();

        return parent::wpdb()->get_col("SELECT id FROM $table WHERE optin_type = 'sidebar'");
    }

    /**
     * Array of in-post optin campaign IDs
     *
     * @return array
     */
    public static function get_inpost_optin_ids()
    {
        $table = parent::campaigns_table();

        return parent::wpdb()->get_col("SELECT id FROM $table WHERE optin_type = 'inpost'");
    }

    /**
     * Array of optin campaigns
     *
     * @return array
     */
    public static function get_optin_campaigns()
    {
        $callback = function () {

            $table = parent::campaigns_table();

            return parent::wpdb()->get_results("SELECT * FROM $table", 'ARRAY_A');
        };

        return cache_transform('get_optin_campaigns', $callback);
    }

    /**
     * Get optin campaign by campaign ID.
     *
     * @param int $optin_campaign_id
     *
     * @return array|null|object
     */
    public static function get_optin_campaign_by_id($optin_campaign_id)
    {
        $table = parent::campaigns_table();

        return parent::wpdb()->get_row(
            parent::wpdb()->prepare("SELECT * FROM $table WHERE id = %d", $optin_campaign_id),
            'ARRAY_A'
        );
    }

    /**
     * Get optin campaign by its UUID.
     *
     * @param string $optin_uuid
     *
     * @return array|null|object
     */
    public static function get_optin_campaign_by_uuid($optin_uuid)
    {
        $cache_key = 'get_optin_campaign_by_uuid' . $optin_uuid;

        $callback = function () use ($optin_uuid) {
            $table = parent::campaigns_table();

            return parent::wpdb()->get_row(
                parent::wpdb()->prepare("SELECT * FROM $table WHERE uuid = %s", $optin_uuid),
                'ARRAY_A'
            );
        };

        return cache_transform($cache_key, $callback);
    }

    /**
     * Get optin campaign ID by its UUID.
     *
     * @param string $optin_uuid
     *
     * @return int|string
     */
    public static function get_optin_campaign_id_by_uuid($optin_uuid)
    {
        $cache_key = 'get_optin_campaign_id_by_uuid_' . $optin_uuid;

        $callback = function () use ($optin_uuid) {

            $table = parent::campaigns_table();

            $result = parent::wpdb()->get_var(
                parent::wpdb()->prepare("SELECT id FROM $table WHERE uuid = %s", $optin_uuid)
            );

            return $result ? absint($result) : $result;
        };

        return cache_transform($cache_key, $callback);
    }

    /**
     * Optin data as stored in wp_option table.
     *
     * @return mixed
     */
    public static function get_optin_saved_customizer_data()
    {
        return CampaignSettingsRepository::all(CampaignSettingsRepository::TYPE_OPTIN);
    }

    /**
     * Whether defaults can be kept in memory for the rest of the request. Saved settings have their own
     * cache in CampaignSettingsRepository; Customizer previews always build fresh defaults.
     *
     * @return bool
     */
    protected static function can_use_runtime_cache()
    {
        if (is_customize_preview()) return false;

        return (bool)apply_filters('mailoptin_optin_settings_runtime_cache_enabled', true);
    }

    /**
     * Drop the in-memory defaults when the locale changes, because they contain translated strings.
     */
    protected static function register_runtime_cache_invalidation()
    {
        $flush = [__CLASS__, 'flush_customizer_defaults_cache'];

        // Checked each time rather than remembered (as on master): hooks can be removed later in the
        // request, the WordPress test suite resets them after every test. Saved settings have their own
        // cache in CampaignSettingsRepository, so only the defaults' locale hook is needed here.
        if (has_action('change_locale', $flush)) return;

        add_action('change_locale', $flush);
    }

    /**
     * Forget saved campaign settings read so far in this request. Kept from master's request cache;
     * saved settings now live in CampaignSettingsRepository, which owns that cache.
     */
    public static function flush_saved_customizer_data_cache()
    {
        CampaignSettingsRepository::flush_cache();
        // Campaign classes and uuid lookups are cached by id too.
        \MailOptin\Core\cache_transform_flush();
    }

    /**
     * Filtered customizer defaults of an optin campaign, built once per campaign per request.
     *
     * @param int $optin_campaign_id
     *
     * @return array
     */
    public static function get_customizer_defaults($optin_campaign_id)
    {
        if ( ! self::can_use_runtime_cache()) {
            return (new AbstractCustomizer($optin_campaign_id))->customizer_defaults;
        }

        self::register_runtime_cache_invalidation();

        $cache_key = get_current_blog_id() . '_' . absint($optin_campaign_id);

        if ( ! array_key_exists($cache_key, self::$customizer_defaults_cache)) {
            self::$customizer_defaults_cache[$cache_key] = (new AbstractCustomizer($optin_campaign_id))->customizer_defaults;
        }

        return self::$customizer_defaults_cache[$cache_key];
    }

    /**
     * Clear cached customizer defaults.
     *
     * Optin themes register their default filters when instantiated, so defaults built before then can be stale.
     */
    public static function flush_customizer_defaults_cache()
    {
        self::$customizer_defaults_cache = [];
    }

    /**
     * Get customizer value for optin.
     *
     * @param int $optin_campaign_id
     * @param string $settings_name
     * @param string $default
     *
     * @return mixed
     */
    public static function get_customizer_value($optin_campaign_id, $settings_name, $default = '')
    {
        if (absint($optin_campaign_id) == 0) return false;

        $settings = self::get_settings_by_id($optin_campaign_id);
        $value    = isset($settings[$settings_name]) ? $settings[$settings_name] : null;

        $data = ! is_null($value) ? $value : $default;

        return apply_filters('mo_get_customizer_value', $data, $settings_name, $default, $optin_campaign_id);
    }

    /**
     * Turn objects into associative arrays, including objects nested in a list.
     *
     * Option filters and older saves can leave repeater rows as stdClass. Indexing those
     * as arrays is a fatal error on PHP 8.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function cast_to_array($value)
    {
        if (is_object($value)) {
            $encoded = wp_json_encode($value);
            if ( ! is_string($encoded)) {
                return [];
            }

            $decoded = json_decode($encoded, true);

            return is_array($decoded) ? $decoded : [];
        }

        if ( ! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            if (is_array($item) || is_object($item)) {
                $value[$key] = self::cast_to_array($item);
            }
        }

        return $value;
    }

    /**
     * Decode a customizer value that is either a JSON string or already a list.
     *
     * Repeater settings such as integrations are normally stored as JSON text, but Customizer
     * saves and older data can already be an array or object. json_decode() on those is a
     * TypeError on PHP 8, and a list of stdClass rows cannot be indexed as arrays.
     *
     * @param mixed $value
     *
     * @return array
     */
    public static function decode_json_list($value)
    {
        if (is_object($value)) {
            $value = self::cast_to_array($value);
        }

        if (is_string($value)) {
            if ($value === '') {
                return [];
            }

            $decoded = json_decode($value, true);
            $value   = is_array($decoded) ? $decoded : [];
        }

        if ( ! is_array($value)) {
            return [];
        }

        $value = self::cast_to_array($value);

        return is_array($value) ? $value : [];
    }

    /**
     * Return value of a optin form customizer settings or the default settings value if not found.
     *
     * @param int $optin_campaign_id
     * @param $settings_name
     *
     * @return string
     */
    public static function get_merged_customizer_value($optin_campaign_id, $settings_name)
    {
        $customizer_defaults = self::get_customizer_defaults($optin_campaign_id);

        $default = isset($customizer_defaults[$settings_name]) ? $customizer_defaults[$settings_name] : '';

        return self::get_customizer_value($optin_campaign_id, $settings_name, $default);
    }

    /**
     * Get custom fields belonging to an optin form.
     *
     * @param int $optin_campaign_id
     *
     * @return array
     */
    public static function form_custom_fields($optin_campaign_id)
    {
        $custom_fields = self::get_merged_customizer_value($optin_campaign_id, 'fields');

        if (empty($custom_fields)) return [];

        return self::decode_json_list($custom_fields);
    }

    /**
     * Get the field type of a custom field.
     *
     * @param $cid
     * @param $optin_campaign_id
     *
     * @return mixed
     */
    public static function get_custom_field_type_by_id($cid, $optin_campaign_id)
    {
        $val = '';

        $fields = self::form_custom_fields($optin_campaign_id);

        foreach ($fields as $field) {
            if ($field['cid'] == $cid) {
                $val = $field['field_type'];
                break;
            }
        }

        return apply_filters('mailoptin_get_custom_field_type_by_id', $val, $cid, $optin_campaign_id);
    }

    /**
     * Check if an optin has a specific custom field type.
     *
     * @param int $optin_campaign_id
     * @param string $field_type
     *
     * @return bool
     */
    public static function has_custom_field_type($optin_campaign_id, $field_type)
    {
        $fields = self::form_custom_fields($optin_campaign_id);

        $has_field = false;
        foreach ($fields as $field) {
            if (in_array($field['field_type'], [$field_type])) {
                $has_field = true;
                break;
            }
        }

        return $has_field;
    }

    /**
     * Retrieve all optin campaign settings.
     *
     * @return array
     */
    public static function get_settings()
    {
        return self::get_optin_saved_customizer_data();
    }

    /**
     * Retrieve a optin campaign settings by its ID.
     *
     * @param int $optin_campaign_id
     *
     * @return mixed
     */
    public static function get_settings_by_id($optin_campaign_id)
    {
        return CampaignSettingsRepository::get(CampaignSettingsRepository::TYPE_OPTIN, $optin_campaign_id);
    }

    /**
     * Replace one campaign's settings.
     */
    public static function save_settings_by_id($optin_campaign_id, $settings)
    {
        return CampaignSettingsRepository::save(CampaignSettingsRepository::TYPE_OPTIN, $optin_campaign_id, $settings);
    }

    /**
     * Change some of one campaign's settings.
     *
     * @param array $changes setting => value
     */
    public static function update_settings_by_id($optin_campaign_id, $changes)
    {
        return CampaignSettingsRepository::update(CampaignSettingsRepository::TYPE_OPTIN, $optin_campaign_id, $changes);
    }

    /**
     * Update campaign title / name.
     *
     * @param string $title
     * @param int $optin_campaign_id
     *
     * @return false|int
     */
    public static function updateCampaignName($title, $optin_campaign_id)
    {
        $table = parent::campaigns_table();

        return parent::wpdb()->update(
            $table,
            array(
                'name' => $title
            ),
            array('id' => absint($optin_campaign_id)),
            array(
                '%s'
            ),
            array('%d')
        );
    }

    /**
     * Update all optin campaign settings.
     *
     * @param array $campaignSettings
     *
     * @return bool
     */
    /**
     * Save every campaign in a full settings array that changed. Prefer save_settings_by_id() and
     * update_settings_by_id(), which touch one campaign.
     */
    public static function updateSettings($campaignSettings)
    {
        return CampaignSettingsRepository::save_many(CampaignSettingsRepository::TYPE_OPTIN, $campaignSettings);
    }

    /**
     * Is optin campaign enabled or activated?
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function is_activated($optin_campaign_id)
    {
        $campaign_settings = self::get_settings_by_id($optin_campaign_id);

        return isset($campaign_settings['activate_optin']) && ($campaign_settings['activate_optin'] === true);
    }

    /**
     * Whether visitors can be shown the campaign, for the public endpoints that act on what they did with it
     * (a prize, a click, a Yes). Pop-ups, bars and slide-ins are shown only when activated. In-post and
     * sidebar campaigns are also shown, activated or not, wherever the [mo-optin-form] shortcode embeds them
     * (see Shortcodes::get_optin()).
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function is_shown_to_visitors($optin_campaign_id)
    {
        if (self::is_activated($optin_campaign_id)) return true;

        return in_array(self::get_optin_campaign_type($optin_campaign_id), ['inpost', 'sidebar'], true);
    }

    /**
     * Whether a site's own code says the current visitor already subscribed to an optin form.
     * The visitor's cookies are read in the browser instead (mailoptin.js), because a page made here may be
     * cached and shown to everyone.
     *
     * @param int $optin_campaign_uuid
     *
     * @return bool
     */
    public static function user_has_successful_optin($optin_campaign_uuid)
    {
        return apply_filters('mo_user_has_successful_optin', false, $optin_campaign_uuid);
    }

    /**
     * Activate optin campaign.
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function activate_campaign($optin_campaign_id)
    {
        $optin_campaign_id = absint($optin_campaign_id);
        // update the "activate_optin" setting to true
        $settings = self::get_settings_by_id($optin_campaign_id);

        if (isset($settings['activate_optin']) && ($settings['activate_optin'] === true)) return true;

        return self::update_settings_by_id($optin_campaign_id, ['activate_optin' => true]);
    }

    /**
     * Deactivate optin campaign.
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function deactivate_campaign($optin_campaign_id)
    {
        $optin_campaign_id = absint($optin_campaign_id);
        // update the "activate_optin" setting to true
        return self::update_settings_by_id($optin_campaign_id, ['activate_optin' => false]);
    }


    /**
     * Is optin campaign in test mode
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function is_test_mode($optin_campaign_id)
    {
        $cache_key = 'is_test_mode_' . $optin_campaign_id;

        $callback = function () use ($optin_campaign_id) {
            return self::get_settings_by_id($optin_campaign_id);
        };

        $campaign_settings = cache_transform($cache_key, $callback);

        return isset($campaign_settings['test_mode']) && ($campaign_settings['test_mode'] === true);
    }

    /**
     * Whether a campaign is in test mode and this visitor isn't someone who manages MailOptin, so it
     * mustn't be shown to them.
     */
    public static function is_hidden_by_test_mode($optin_campaign_id)
    {
        return self::is_test_mode($optin_campaign_id) && ! \MailOptin\Core\current_user_has_privilege();
    }

    /**
     * Enable test mode for optin campaign.
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function enable_test_mode($optin_campaign_id)
    {
        // update the "activate_optin" setting to true
        return self::update_settings_by_id($optin_campaign_id, ['test_mode' => true]);
    }


    /**
     * Disable test mode for optin campaign.
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function disable_test_mode($optin_campaign_id)
    {
        // update the "activate_optin" setting to true
        return self::update_settings_by_id($optin_campaign_id, ['test_mode' => false]);
    }


    /**
     * Delete an optin campaign from record.
     *
     * @param int $optin_campaign_id optin_form ID
     */
    public static function delete_optin_campaign($optin_campaign_id)
    {
        parent::wpdb()->delete(
            parent::campaigns_table(),
            array('id' => $optin_campaign_id),
            array('%d')
        );

        OptinCampaignsRepository::delete_settings_by_id($optin_campaign_id);

        OptinCampaignMeta::delete_campaign_meta($optin_campaign_id, 'split_test_parent');
        \MailOptin\Core\OptinForms\TwoStep::clear_counts($optin_campaign_id);
        \MailOptin\Core\OptinForms\Wheel\Spins::delete_campaign($optin_campaign_id);
    }


    /**
     * Delete all settings data of an optin campaign.
     *
     * @param int $optin_campaign_id
     *
     * @return bool
     */
    public static function delete_settings_by_id($optin_campaign_id)
    {
        return CampaignSettingsRepository::delete(CampaignSettingsRepository::TYPE_OPTIN, $optin_campaign_id);
    }

    /**
     * Delete all optin campaign (structure/body) cache.
     */
    public static function burst_all_cache()
    {
        $optin_ids = self::get_optin_campaign_ids();

        foreach ($optin_ids as $optin_id) {
            self::burst_cache($optin_id);
        }

        global $wpdb;

        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%mo_connection_email%'");
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ctctv3_get_optin_fields%'");

        ConnectSettingsPage::get_instance()->clear_connection_cache();

        delete_transient('ctctv3_tags');
        delete_transient('ctctv3_tags');
        delete_transient('emma_forms');
        delete_transient('getresponse_tags');
        delete_transient('ontraport_tags');

        delete_transient('mo_zohocrm_users');
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%mo_zohocrm_lead_sources%'");
    }

    /**
     * Burst or delete optin campaign cache.
     *
     * @param $optin_campaign_id
     */
    public static function burst_cache($optin_campaign_id)
    {
        delete_transient("mo_get_optin_form_structure_{$optin_campaign_id}");
        delete_transient("mo_get_optin_form_fonts_{$optin_campaign_id}");
    }

    /**
     * Burst or delete optin campaign ID cache.
     */
    public static function burst_optin_ids_cache()
    {
        delete_transient("mo_get_optin_ids_footer_display");
        delete_transient("mo_get_optin_ids_inpost_display");
    }
}