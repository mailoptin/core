<?php

namespace MailOptin\Core\OptinForms;

use MailOptin\Core\Repositories\OptinCampaignsRepository as OCR;

trait PageTargetingRuleTrait
{
    /**
     * A page targeting list (post IDs, term IDs, post types) as an array.
     *
     * An older version of the Customizer saved these lists as JSON text, and in_array() or
     * array_intersect() on a string is a fatal error on PHP 8, so decode those and drop anything
     * that isn't a list.
     *
     * @param mixed $value
     *
     * @return array
     */
    public static function normalize_page_targeting_list($value)
    {
        if (is_array($value)) return $value;

        if (is_string($value) && '' !== $value) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * True if any of the given IDs is in the saved page targeting list.
     *
     * @param array $ids
     * @param array $list
     *
     * @return bool
     */
    public static function page_targeting_ids_match($ids, $list)
    {
        return ! empty(array_intersect((array)$ids, (array)$list));
    }

    /**
     * Determine if the optin passes page level targeting rules.
     *
     * @param int $id
     *
     * @return bool
     */
    public function page_level_targeting_rule_checker($id)
    {
        /**
         * get_queried_object_id() could be the ID of a term, category, author etc depending on view context.
         * @see \WP_Query::get_queried_object() from ln 4106
         */
        $post_id = is_singular() || is_front_page() ? get_queried_object_id() : 0;

        if ( ! $post_id) {
            if ('page' == get_option('show_on_front')) {
                $post_id = get_option('page_for_posts');
            }
        }

        /** @var array $post_categories categories of current post */
        $post_categories = wp_get_post_categories($post_id);

        /** @var array $post_tags tags of current post */
        $post_tags = wp_get_post_tags($post_id, ['fields' => 'ids']);

        /** @var string $post_post_type post type of current post */
        $post_post_type = get_post_type($post_id);

        /**
         * IDs that count as the current post, e.g. its translations in a multilingual plugin,
         * so a post selected in Page Targeting also matches its translations.
         */
        $post_ids = $post_id ? array_values(array_unique(array_map('absint', (array)apply_filters('mo_page_targeting_equivalent_post_ids', [$post_id], $post_id, $post_post_type)))) : [$post_id];

        /** Same for the post's categories and tags. */
        $post_categories = (array)apply_filters('mo_targeting_equivalent_term_ids', $post_categories, 'category');
        $post_tags       = (array)apply_filters('mo_targeting_equivalent_term_ids', $post_tags, 'post_tag');

        $load_optin_index                = OCR::get_customizer_value($id, 'load_optin_index');
        $posts_never_load                = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'posts_never_load'));
        $pages_never_load                = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'pages_never_load'));
        $cpt_never_load                  = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'cpt_never_load'));
        $post_categories_load            = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'post_categories_load'));
        $post_categories_hide            = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'post_categories_hide'));
        $post_tags_hide                  = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'post_tags_hide'));
        $post_tags_load                  = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'post_tags_load'));
        $exclusive_post_types_posts_load = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'exclusive_post_types_posts_load'));
        $post_types_load                 = self::normalize_page_targeting_list(OCR::get_customizer_value($id, 'exclusive_post_types_load'));

        $click_launch = OCR::get_customizer_value($id, 'click_launch_status');

        if ($click_launch || OCR::get_merged_customizer_value($id, 'load_optin_globally')) {
            // if current post should never contain optin, return false.
            if ( ! empty($posts_never_load) && self::page_targeting_ids_match($post_ids, $posts_never_load)) {
                return false;
            }

            // if current page should never contain optin, return false.
            if ( ! empty($pages_never_load) && is_page($post_id) && self::page_targeting_ids_match($post_ids, $pages_never_load)) {
                return false;
            }

            // if current CPT post should never contain optin, return false.
            if ( ! empty($cpt_never_load) && self::page_targeting_ids_match($post_ids, $cpt_never_load)) {
                return false;
            }

            // if current post category contain a category that optin should not load for, return false.
            if ( ! empty($post_categories_hide) && is_singular('post')) {

                $intersect = array_intersect($post_categories, $post_categories_hide);
                if ( ! empty($intersect)) {
                    return false;
                }
            }

            // If current post has a tag that the optin should not load for, return false.
            if ( ! empty($post_tags_hide) && is_singular('post')) {
                $intersect = array_intersect($post_tags, $post_tags_hide);
                if ( ! empty($intersect)) {
                    return false;
                }
            }

            // Conditions such as WooCommerce's still apply on all pages. Not to a form opened by a click: its link is always there.
            return $click_launch || false !== apply_filters('mailoptin_page_targeting_optin_rule_short_circuit', null, $id, $post_id);
        }

        // useful for display rules such as woo cart conditions where if rule doesn't match, return false
        // to stop the optin display otherwise return the default filter var which is basically not doing anything.
        $custom_check_circuit = apply_filters('mailoptin_page_targeting_optin_rule_short_circuit', null, $id, $post_id);

        if (is_bool($custom_check_circuit)) {
            return $custom_check_circuit;
        }

        $custom_check = apply_filters('mailoptin_page_targeting_optin_rule', null, $id, $post_id);

        if (is_bool($custom_check)) return $custom_check;

        // if current view is neither frontpage, homepage, archive page or search page, return false.
        if ( ! empty($load_optin_index) && (is_front_page() || is_home() || is_archive() || is_search())) {
            return true;
        }

        // if current post should never contain optin, return false.
        if ( ! empty($posts_never_load) && self::page_targeting_ids_match($post_ids, $posts_never_load)) {
            return false;
        }

        // if current page should never contain optin, return false.
        if ( ! empty($pages_never_load) && is_page($post_id) && self::page_targeting_ids_match($post_ids, $pages_never_load)) {
            return false;
        }

        // if current post category contain a category that optin should not load for, return false.
        if ( ! empty($post_categories_hide) && is_singular('post')) {

            $intersect = array_intersect($post_categories, $post_categories_hide);
            if ( ! empty($intersect)) {
                return false;
            }
        }

        // If current post has a tag that the optin should not load for, return false.
        if ( ! empty($post_tags_hide) && is_singular('post')) {
            $intersect = array_intersect($post_tags, $post_tags_hide);
            if ( ! empty($intersect)) {
                return false;
            }
        }

        // if current CPT post should never contain optin, return false.
        if ( ! empty($cpt_never_load) && self::page_targeting_ids_match($post_ids, $cpt_never_load)) {
            return false;
        }

        // if current post category contain a category that optin should load for, return true.
        // array_intersect() return array element that exist in both comparison arrays.
        // i came across an odd case where a page had a post category and thus was showing the optin.
        // mind you, pages doesn't have categories.
        if ( ! empty($post_categories_load)) {
            if (is_singular('post')) {
                $intersect = array_intersect($post_categories, $post_categories_load);
                if ( ! empty($intersect)) {
                    return true;
                }
            }
        }

        // if current post category contain a tag that optin should load for, return true.
        // array_intersect() return array element that exist in both comparison arrays.
        if ( ! empty($post_tags_load)) {
            $intersect = array_intersect($post_tags, $post_tags_load);
            if ( ! empty($intersect)) {
                return true;
            }
        }

        // if current post isn't found in a set of all cpt posts to display optin for, return false.
        if ( ! empty($exclusive_post_types_posts_load) && self::page_targeting_ids_match($post_ids, $exclusive_post_types_posts_load)) {
            return true;
        }

        // there was a case where post listing page had a post type of post. this shouldn't be the case
        // as it is a frontpage (is_front_page()) and/or home page (is_home())
        if ( ! is_front_page() && ! is_home() && ! empty($post_types_load) && in_array($post_post_type, $post_types_load)) {
            return true;
        }

        $custom_check = apply_filters('mailoptin_page_targeting_optin_rule_after', null, $id, $post_id);

        if (is_bool($custom_check)) {
            return $custom_check;
        }

        return false;
    }
}