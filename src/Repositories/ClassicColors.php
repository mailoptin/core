<?php

namespace MailOptin\Core\Repositories;

/**
 * Templates' default colors changed to ones that are easier to read. A campaign saves only the colors
 * someone changed, so campaigns made before that keep the earlier defaults here: an update doesn't change
 * how a live form or email looks. Campaigns made since, and any color saved, aren't touched.
 */
class ClassicColors
{
    /** ['optin' => last campaign id with the earlier colors, 'email' => the same, 'optin_copies' => ids, 'email_copies' => ids] */
    const OPTION = 'mo_classic_colors';

    /** Settings a template adds itself: they aren't among the defaults every template shares. */
    const TEMPLATE_SETTINGS = ['mini_headline_font_color', 'pansy_header_bg_color'];

    /**
     * @return array template => type => setting => [earlier color, color now]. '*' is every type.
     */
    protected static function optin_map()
    {
        return [
            'Boldy'     => ['*' => ['note_font_color' => ['#8f8888', '#9e9898']]],
            'Columbine' => ['*' => [
                'submit_button_background' => ['#54C3A5', '#2e836c'],
                'cta_button_background'    => ['#54C3A5', '#2e836c'],
                'mini_headline_font_color' => ['#54C3A5', '#2e836c'],
            ]],
            'Daisy'     => ['*' => ['description_font_color' => ['#a2a2a2', '#757575']]],
            'Elegance'  => ['*' => ['description_font_color' => ['#777777', '#767676']]],
            'Gridgum'   => ['*' => ['mini_headline_font_color' => ['#46ca9b', '#268463']]],
            'LetterBox' => [
                '*'       => ['form_background_color' => ['#9d58e2', '#9951e1']],
                'sidebar' => ['form_background_color' => ['#70b343', '#528331']],
            ],
            'Liatris'   => ['*' => ['note_font_color' => ['#90a1af', '#63798a']]],
            'Lupin'     => ['*' => [
                'form_background_color' => ['#1998d6', '#157eb1'],
                // Not a default of its own: the stylesheet's changed.
                'form_border_color'     => ['#1998d6', ''],
            ]],
            'Pansy'     => ['*' => [
                'form_border_color'     => ['#3f96cc', '#2e7cad'],
                'pansy_header_bg_color' => ['#3f96cc', '#2e7cad'],
            ]],
            'Quince'    => ['*' => ['note_font_color' => ['#7a7a7a', '#767676']]],
            'Rescript'  => ['*' => [
                'description_font_color'   => ['#bebebe', '#757575'],
                'mini_headline_font_color' => ['#bebebe', '#757575'],
            ]],
            'Solidago'  => ['*' => ['description_font_color' => ['#6b6f76', '#7e828a']]],
        ];
    }

    /** The Lucid emails: setting => [earlier color, color now]. */
    protected static function email_map()
    {
        return [
            'header_text_color'                        => ['#bbbfc3', '#868d94'],
            'header_web_version_link_color'            => ['#74787e', '#6d7076'],
            'content_text_color'                       => ['#74787e', '#6d7076'],
            'content_ellipsis_button_background_color' => ['#dc4d2f', '#d54324'],
            'footer_text_color'                        => ['#aeaeae', '#6d7076'],
            'footer_unsubscribe_link_color'            => ['#74787e', '#6d7076'],
        ];
    }

    /**
     * Every campaign there is now keeps the earlier colors. Only the first call counts.
     */
    public static function keep_for_existing()
    {
        global $wpdb;

        add_option(self::OPTION, [
            'optin' => (int)$wpdb->get_var('SELECT MAX(id) FROM ' . $wpdb->prefix . \MailOptin\Core\Core::optin_campaigns_table_name),
            'email' => (int)$wpdb->get_var('SELECT MAX(id) FROM ' . $wpdb->prefix . \MailOptin\Core\Core::email_campaigns_table_name),
        ], '', 'yes');
    }

    /**
     * @param string $kind optin or email
     */
    protected static function applies($kind, $campaign_id)
    {
        $kept        = get_option(self::OPTION, []);
        $campaign_id = absint($campaign_id);

        if ( ! $campaign_id || ! is_array($kept)) return false;

        return $campaign_id <= (int)($kept[$kind] ?? 0) || in_array($campaign_id, (array)($kept[$kind . '_copies'] ?? []), true);
    }

    /**
     * A copy looks like its original, also as a split test version.
     */
    public static function copied($kind, $from_id, $to_id)
    {
        if ( ! absint($to_id) || ! self::applies($kind, $from_id) || self::applies($kind, $to_id)) return;

        $kept                      = get_option(self::OPTION, []);
        $kept[$kind . '_copies'][] = absint($to_id);

        update_option(self::OPTION, $kept);
    }

    /**
     * @param array $defaults an optin campaign's default settings
     *
     * @return array
     */
    public static function optin_defaults($defaults, $optin_campaign_id, $template, $type)
    {
        return self::applies('optin', $optin_campaign_id) ? self::earlier($defaults, self::optin_colors($template, $type)) : $defaults;
    }

    protected static function optin_colors($template, $type)
    {
        $colors = self::optin_map()[(string)$template] ?? [];

        return $colors[(string)$type] ?? $colors['*'] ?? [];
    }

    /**
     * The default the Customizer shows for the colors a template adds itself.
     *
     * @param array $settings Customizer setting arguments
     */
    public static function optin_customizer_settings($settings, $optin_campaign_id)
    {
        if ( ! self::applies('optin', $optin_campaign_id)) return $settings;

        $colors = self::optin_colors(OptinCampaignsRepository::get_optin_campaign_class($optin_campaign_id), OptinCampaignsRepository::get_optin_campaign_type($optin_campaign_id));

        foreach (array_intersect_key($colors, array_flip(self::TEMPLATE_SETTINGS)) as $setting => $color) {
            if (isset($settings[$setting])) $settings[$setting]['default'] = $color[0];
        }

        return $settings;
    }

    /**
     * @param array $defaults an email campaign's default settings
     *
     * @return array
     */
    public static function email_defaults($defaults, $email_campaign_id, $template)
    {
        return 'Lucid' === $template && self::applies('email', $email_campaign_id) ? self::earlier($defaults, self::email_map()) : $defaults;
    }

    /**
     * Only a default that is the new color: a site's own filter may have set another.
     */
    protected static function earlier($defaults, $colors)
    {
        foreach ($colors as $setting => list($earlier, $now)) {
            if ( ! isset($defaults[$setting])) {
                if (in_array($setting, self::TEMPLATE_SETTINGS, true)) $defaults[$setting] = $earlier;
            } elseif (0 === strcasecmp($now, (string)$defaults[$setting])) {
                $defaults[$setting] = $earlier;
            }
        }

        return $defaults;
    }
}
