<?php

namespace MailOptin\Core\Admin\SettingsPage;

use MailOptin\Core\Audience\Sources\StoreConditions;
use MailOptin\Core\Repositories\CampaignActivityRepository as Activity;
use MailOptin\Core\Repositories\CustomFieldsRepository as Fields;
use MailOptin\Core\Repositories\SegmentsRepository;
use MailOptin\Core\Repositories\TagsRepository as Tags;

/**
 * Tag and custom field filters of the subscribers screen, kept in the URL so filtered views can be
 * bookmarked and paginated: tags[]=1&tag_match=any&f[0][field]=3&f[0][op]=gt&f[0][value]=5
 * Engagement filters (premium): e[0][what]=clicked&e[0][campaign]=12&e[0][days]=90
 * Purchases and memberships: sc[0][what]=bought&sc[0][source]=woo&sc[0][target]=product&sc[0][ids][]=47
 */
class Subscriber_Filters
{
    /**
     * @param array $request usually $_GET
     *
     * @return array tag_ids, tag_match, field_conditions (each field_id, op, value, value2) and
     *               engagement (each what, campaign, days), all sanitized
     */
    public static function from_request($request)
    {
        $filters = ['tag_ids' => [], 'tag_match' => 'any', 'field_conditions' => [], 'engagement' => [], 'store' => []];

        // Kept even when this site can't use them (Premium lapsed): they then match nobody and
        // their chip says why. Dropping them would widen a bookmarked view or export.
        foreach ((array)($request['sc'] ?? []) as $condition) {
            $clean = StoreConditions::clean(is_array($condition) ? wp_unslash($condition) : null);

            $filters['store'][] = $clean ?: ['what' => 'invalid', 'source' => ''];
        }

        if ( ! Tags::is_ready()) return $filters;

        $filters['tag_ids'] = array_values(array_unique(array_filter(array_map('absint', array_filter((array)($request['tags'] ?? []), 'is_scalar')))));

        $match = is_scalar($request['tag_match'] ?? '') ? sanitize_key($request['tag_match'] ?? 'any') : 'any';
        if (in_array($match, ['any', 'all', 'none'], true)) $filters['tag_match'] = $match;

        foreach ((array)($request['f'] ?? []) as $condition) {
            if ( ! is_array($condition)) continue;

            $field = is_scalar($condition['field'] ?? 0) ? Fields::get(absint($condition['field'] ?? 0)) : null;
            $op    = is_scalar($condition['op'] ?? '') ? sanitize_key($condition['op'] ?? '') : '';

            if ( ! $field || ! isset(Fields::operators($field['type'])[$op])) continue;

            $value = wp_unslash($condition['value'] ?? '');

            // Only option fields take a list of values.
            if (is_array($value)) {
                if ( ! Fields::has_options($field['type'])) continue;
                $value = array_map('sanitize_text_field', array_filter($value, 'is_scalar'));
            } else {
                $value = sanitize_text_field((string)$value);
            }

            $value2 = $condition['value2'] ?? '';

            // Nothing entered: that would show as a filter and match everyone.
            if (in_array($value, ['', []], true) && in_array($value2, ['', null], true) && ! in_array($op, ['empty', 'not_empty', 'checked', 'unchecked'], true)) continue;

            $filters['field_conditions'][] = [
                'field_id' => $field['id'],
                'op'       => $op,
                'value'    => $value,
                'value2'   => is_scalar($value2) ? sanitize_text_field((string)wp_unslash($value2)) : '',
            ];
        }

        // Kept without Pro too, like purchases: they then match nobody and their chip says why.
        foreach ((array)($request['e'] ?? []) as $condition) {
            $condition = Activity::clean_condition($condition);
            if ($condition) $filters['engagement'][] = $condition;
        }

        return $filters;
    }

    /**
     * Filtering by opens and clicks is Pro and Agency's, like segments.
     */
    public static function has_engagement()
    {
        return SegmentsRepository::is_available() && Activity::is_ready();
    }

    public static function is_active($filters)
    {
        return SegmentsRepository::has_conditions($filters);
    }

    /**
     * The filters as query args, for links and hidden inputs.
     */
    public static function to_query($filters)
    {
        $query = [];

        if ( ! empty($filters['tag_ids'])) {
            $query['tags']      = $filters['tag_ids'];
            $query['tag_match'] = $filters['tag_match'];
        }

        foreach (array_values($filters['field_conditions']) as $i => $condition) {
            $query['f'][$i] = array_filter([
                'field'  => $condition['field_id'],
                'op'     => $condition['op'],
                'value'  => $condition['value'],
                'value2' => $condition['value2'],
            ], function ($value) {
                return '' !== $value && [] !== $value;
            });
        }

        foreach (array_values($filters['engagement'] ?? []) as $i => $condition) {
            $query['e'][$i] = $condition;
        }

        foreach (array_values($filters['store'] ?? []) as $i => $condition) {
            $query['sc'][$i] = $condition;
        }

        return $query;
    }

    /**
     * A link with the filters. add_query_arg() doesn't encode: a value like "Tom & Jerry" would end at the &.
     */
    public static function url($filters, $base_url, $args = [])
    {
        return add_query_arg(map_deep(self::to_query($filters) + $args, 'rawurlencode'), $base_url);
    }

    /**
     * Hidden inputs that carry the filters through another GET form, like search.
     */
    public static function hidden_inputs($filters, $skip_tags = false)
    {
        $query = self::to_query($filters);

        if ($skip_tags) unset($query['tags'], $query['tag_match']);

        $html = '';

        foreach (explode('&', http_build_query($query)) as $pair) {
            if ('' === $pair) continue;

            list($name, $value) = array_map('urldecode', array_pad(explode('=', $pair, 2), 2, ''));

            $html .= sprintf('<input type="hidden" name="%s" value="%s">', esc_attr($name), esc_attr($value));
        }

        return $html;
    }

    /**
     * Filter chips, each with a link that removes it.
     *
     * @param string|null $base_url the current view without tag or field filters; null for chips without a remove link
     */
    public static function chips_html($filters, $base_url)
    {
        $chips = [];

        if ( ! empty($filters['tag_ids'])) {
            $names = array_intersect_key(Tags::names(), array_flip($filters['tag_ids']));
            $label = [
                'any'  => __('Tag is any of', 'mailoptin'),
                'all'  => __('Tag is all of', 'mailoptin'),
                'none' => __('Tag is none of', 'mailoptin'),
            ][$filters['tag_match']];

            $without = $filters;
            $without['tag_ids'] = [];

            if (count($names) < count($filters['tag_ids'])) $names[] = __('(deleted tag)', 'mailoptin');

            $chips[] = self::chip($label, implode(', ', $names), null === $base_url ? null : self::url($without, $base_url));
        }

        foreach ($filters['field_conditions'] as $i => $condition) {
            $field   = Fields::get($condition['field_id'] ?? 0);
            $without = $filters;
            unset($without['field_conditions'][$i]);

            $remove_url = null === $base_url ? null : self::url($without, $base_url);

            // Saved segments can refer to a field that was deleted since, or an operator it no longer has.
            if ( ! $field || ! isset(Fields::operators($field['type'])[$condition['op'] ?? ''])) {
                $chips[] = self::chip(__('Deleted or changed field', 'mailoptin'), '', $remove_url);
                continue;
            }

            $chips[] = self::chip(
                $field['label'] . ' ' . Fields::operators($field['type'])[$condition['op']],
                self::value_label($field, $condition),
                $remove_url
            );
        }

        foreach ($filters['store'] ?? [] as $i => $condition) {
            $without = $filters;
            unset($without['store'][$i]);

            $problem = StoreConditions::problem($condition);

            $chips[] = self::chip(
                StoreConditions::label($condition) . ('' !== $problem ? ' — ' . $problem : ''),
                '',
                null === $base_url ? null : self::url($without, $base_url)
            );
        }

        foreach ($filters['engagement'] ?? [] as $i => $condition) {
            $without = $filters;
            unset($without['engagement'][$i]);

            $problem = self::has_engagement() ? '' : sprintf(__('It filters by opens and clicks, which needs %s.', 'mailoptin'), \MailOptin\Core\Admin\UI::upgrade_name());

            $chips[] = self::chip(
                self::engagement_label($condition) . ('' !== $problem ? ' — ' . $problem : ''),
                '',
                null === $base_url ? null : self::url($without, $base_url)
            );
        }

        return implode('', $chips);
    }

    /**
     * "Clicked October planting notes in the last 90 days"
     */
    public static function engagement_label($condition)
    {
        if ('never_engaged' === $condition['what']) {
            return sprintf(__('Never engaged %1$s: no opens or clicks from at least %2$d emails (estimate)', 'mailoptin'), Activity::engagement_periods()[$condition['days']], Activity::NEVER_ENGAGED_MIN_SENT);
        }

        $campaigns = Activity::is_ready() ? Activity::sent_campaigns(200) : [];
        $campaign  = $condition['campaign']
            ? sprintf(__('"%s"', 'mailoptin'), $campaigns[$condition['campaign']] ?? sprintf(__('campaign #%d', 'mailoptin'), $condition['campaign']))
            : __('any campaign', 'mailoptin');

        $label = sprintf('%s %s %s', Activity::engagement_options()[$condition['what']], $campaign, Activity::engagement_periods()[$condition['days']]);

        // Opens are counted from images loading, which many email apps block.
        if ('not_opened' === $condition['what']) $label .= ' ' . __('(estimate)', 'mailoptin');

        return $label;
    }

    protected static function chip($label, $value, $remove_url)
    {
        return sprintf(
            '<span class="mo-filter-chip">%s%s%s</span>',
            esc_html($label),
            '' === $value ? '' : ' <b>' . esc_html($value) . '</b>',
            null === $remove_url ? '' : sprintf(' <a href="%s" aria-label="%s">&times;</a>', esc_url($remove_url), esc_attr__('Remove filter', 'mailoptin'))
        );
    }

    protected static function value_label($field, $condition)
    {
        if (in_array($condition['op'], ['empty', 'not_empty', 'checked', 'unchecked'], true)) return '';

        $value = is_array($condition['value']) ? implode(', ', $condition['value']) : $condition['value'];

        if ('between' === $condition['op']) {
            return sprintf(__('%1$s and %2$s', 'mailoptin'), $value, $condition['value2']);
        }

        return $value;
    }
}
