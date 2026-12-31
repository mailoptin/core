<?php

namespace MailOptin\Core\EmailCampaigns;

use function MailOptin\Core\strtotime_utc;

class Shortcodes
{
    use TemplateTrait;

    /** @var \WP_Post */
    protected $wp_post_obj;

    protected $email_campaign_id;

    protected $post_id;

    protected $posts;

    public function __construct($email_campaign_id)
    {
        $this->email_campaign_id = $email_campaign_id;
    }

    /**
     *
     * @param int|\WP_Post $post
     *
     * @return Shortcodes
     */
    public function from($post)
    {
        if ($post instanceof \stdClass) {
            $this->wp_post_obj = $post;
        } else {
            $this->wp_post_obj = get_post($post);
        }

        $this->define_general_shortcodes();
        $this->define_post_shortcodes();

        return $this;
    }

    public function fromCollection($posts)
    {
        $this->posts = $posts;

        add_shortcode('posts-loop', [$this, 'posts_loop_tag']);
        $this->define_general_shortcodes();

        return $this;
    }

    public function parse($content)
    {
        if ( ! is_array($this->posts)) {
            return do_shortcode($content);
        }

        /**
         * Why this exists (posts digest / "code your own" templates):
         *
         * Before running any shortcode callback, do_shortcode() first calls do_shortcodes_in_html_tags(), which
         * expands every *registered* shortcode found inside an HTML attribute (eg href="[post-url]") across the
         * WHOLE content - including the part sitting between [posts-loop] and [/posts-loop].
         *
         * Post shortcodes ([post-url], [post-id], [post-meta] etc.) are registered globally via add_shortcode() and
         * bound to whichever Shortcodes instance last called define_post_shortcodes(). When the digest is rendered
         * more than once in a request (eg WPML rendering per language, or preview followed by send), those
         * shortcodes are still registered from the previous render and point at its last looped post. So every
         * href="[post-url]" in the loop got replaced with that one URL before the loop even ran. Shortcodes in
         * plain text (eg <h2>[post-title]</h2>) were unaffected because they are only expanded inside the loop,
         * after define_post_shortcodes() has re-bound them to the current post.
         *
         * The fix: run each [posts-loop] block ourselves BEFORE do_shortcode() sees the template.
         *
         * 1. Find every [posts-loop]...[/posts-loop] block with WordPress' own shortcode regex.
         * 2. Render the block immediately via posts_loop_tag() using its raw, untouched inner content. Inside the
         *    loop each post calls from()/define_post_shortcodes() and then do_shortcode(), so attribute shortcodes
         *    are expanded per post and get the correct post's values.
         * 3. Swap the block for a unique HTML comment placeholder and stash the rendered output.
         * 4. Run do_shortcode() on the rest of the template ([unsubscribe], [webversion], [company-name] etc.).
         *    The placeholder contains no shortcodes, so the already rendered loop output can't be altered.
         * 5. Put the rendered loop output back in place of each placeholder.
         */
        $placeholders = [];

        // get_shortcode_regex() match groups: 1 = extra "[" (escape), 3 = attributes, 5 = inner content,
        // 6 = extra "]" (escape).
        $content = preg_replace_callback(
            '/' . get_shortcode_regex(['posts-loop']) . '/',
            function ($m) use (&$placeholders) {
                // escaped shortcode eg [[posts-loop]] - leave it for do_shortcode() to un-escape as usual.
                if ($m[1] == '[' && $m[6] == ']') return $m[0];

                // Unique per block (index + random string) so multiple loops in one template don't clash and
                // the placeholder can't accidentally match anything in the template. Being an HTML comment, it is
                // also harmless if it ever leaked into the output.
                $key = sprintf('<!--mo-posts-loop-%d-%s-->', count($placeholders), wp_generate_password(8, false));

                // Render the loop now, on its raw content. $m[1] and $m[6] are empty for non-escaped shortcodes
                // and are kept only to mirror do_shortcode_tag() behaviour.
                $placeholders[$key] = $m[1] . $this->posts_loop_tag(shortcode_parse_atts($m[3]), $m[5]) . $m[6];

                return $key;
            },
            $content
        );

        // Parse everything outside the loop(s). Loop blocks are now just placeholders.
        $content = do_shortcode($content);

        // Restore the rendered loop output.
        return ! empty($placeholders) ? strtr($content, $placeholders) : $content;
    }

    public function define_general_shortcodes()
    {
        add_shortcode('unsubscribe', [$this, 'unsubscribe']);
        add_shortcode('webversion', [$this, 'webversion']);
        add_shortcode('company-name', [$this, 'company_name']);
        add_shortcode('company-address', [$this, 'company_address']);
        add_shortcode('company-address2', [$this, 'company_address2']);
        add_shortcode('company-city', [$this, 'company_city']);
        add_shortcode('company-state', [$this, 'company_state']);
        add_shortcode('company-zip', [$this, 'company_zip']);
        add_shortcode('company-country', [$this, 'company_country']);

        do_action('mo_define_email_automation_general_shortcodes', $this->wp_post_obj);

        return $this;
    }

    public function define_post_shortcodes()
    {
        add_shortcode('post-title', [$this, 'post_title_tag']);
        add_shortcode('post-content', [$this, 'post_content_tag']);
        add_shortcode('post-excerpt', [$this, 'post_excerpt_tag']);
        add_shortcode('post-feature-image', [$this, 'post_feature_image_tag']);
        add_shortcode('post-feature-image-url', [$this, 'post_feature_image_url_tag']);
        add_shortcode('post-url', [$this, 'post_url_tag']);
        add_shortcode('post-date', [$this, 'post_date_tag']);
        add_shortcode('post-date-gmt', [$this, 'post_date_gmt_tag']);
        add_shortcode('post-categories', [$this, 'post_categories_tag']);
        add_shortcode('post-terms', [$this, 'post_terms_tag']);
        add_shortcode('post-id', [$this, 'post_id_tag']);
        add_shortcode('post-author-name', [$this, 'post_author_name_tag']);
        add_shortcode('post-author-website', [$this, 'post_author_website_tag']);
        add_shortcode('post-author-email', [$this, 'post_author_email_tag']);
        add_shortcode('post-author-avatar-url', [$this, 'post_author_avatar_url']);
        add_shortcode('post-meta', [$this, 'post_meta_tag']);
        add_shortcode('acf-field', [$this, 'acf_custom_field']);

        do_action('mo_define_email_automation_post_shortcodes', $this->wp_post_obj);
    }

    public function posts_loop_tag($atts, $content)
    {
        if (empty($this->posts)) return '';
        $output = '';
        /** @var \WP_Post $post */
        foreach ($this->posts as $post) {

            if ($post->post_type == 'post' && isset($atts['category'])) {
                $post_categories = wp_get_post_categories($post->ID, ['fields' => 'id=>slug']);

                $category_slugs = array_map(
                    'sanitize_text_field',
                    explode(',', sanitize_text_field($atts['category']))
                );

                $result = array_intersect($post_categories, $category_slugs);

                if (empty($result)) continue;
            }

            if (isset($atts['tax'], $atts['values']) && taxonomy_exists($atts['tax'])) {
                $post_terms = wp_get_object_terms($post->ID, sanitize_text_field($atts['tax']), ['fields' => 'id=>slug']);

                if ( ! is_array($post_terms)) $post_terms = [];

                $term_slugs = array_map(
                    'sanitize_text_field',
                    explode(',', sanitize_text_field($atts['values']))
                );

                $result = array_intersect($post_terms, $term_slugs);

                if (empty($result)) continue;
            }

            $this->from($post);
            $this->define_post_shortcodes();
            $output .= do_shortcode(html_entity_decode($content));
        }

        return $output;
    }

    public function post_title_tag()
    {
        return $this->wp_post_obj->post_title;
    }

    public function post_feature_image_tag($att)
    {
        $default_feature_image = ! empty($att['default']) ? $att['default'] : '';

        return sprintf(
            '<img class="mo-post-feature-image" src="%s" alt="%s">',
            $this->feature_image($this->wp_post_obj, $this->email_campaign_id, $default_feature_image),
            esc_attr($this->feature_image_alt($this->wp_post_obj))
        );
    }

    public function post_feature_image_url_tag($att)
    {
        $default_feature_image = ! empty($att['default']) ? $att['default'] : '';

        return $this->feature_image($this->wp_post_obj, $this->email_campaign_id, $default_feature_image);
    }

    public function post_url_tag()
    {
        return $this->post_url($this->wp_post_obj);
    }

    public function post_date_tag($atts = [])
    {
        $atts = shortcode_atts(['format' => ''], $atts);

        if ( ! empty($atts['format'])) {
            return gmdate($atts['format'], strtotime_utc($this->wp_post_obj->post_date));
        }

        return $this->wp_post_obj->post_date;
    }

    public function post_date_gmt_tag($atts)
    {
        $atts = shortcode_atts(['format' => ''], $atts);

        if ( ! empty($atts['format'])) {
            return gmdate($atts['format'], strtotime_utc($this->wp_post_obj->post_date_gmt));
        }

        return $this->wp_post_obj->post_date_gmt;
    }

    public function post_content_tag()
    {
        return apply_filters(
            'mo_email_campaign_shortcode_post_content',
            $this->post_content($this->wp_post_obj),
            $this->wp_post_obj,
            $this->email_campaign_id
        );
    }

    public function post_excerpt_tag()
    {
        return wpautop($this->wp_post_obj->post_excerpt);
    }

    public function webversion()
    {
        return '{{webversion}}';
    }

    public function unsubscribe()
    {
        return '{{unsubscribe}}';
    }

    public function company_name()
    {
        return '{{company_name}}';
    }

    public function company_address()
    {
        return '{{company_address}}';
    }

    public function company_address2()
    {
        return '{{company_address_2}}';
    }

    public function company_city()
    {
        return '{{company_city}}';
    }

    public function company_state()
    {
        return '{{company_state}}';
    }

    public function company_zip()
    {
        return '{{company_zip}}';
    }

    public function company_country()
    {
        return '{{company_country}}';
    }

    public function post_categories_tag($atts)
    {
        $atts = shortcode_atts(['link' => 'true'], $atts);

        $output = '';

        $categories = get_the_term_list($this->wp_post_obj->ID, 'category', '', ', ');

        if ( ! is_wp_error($categories)) {
            $output = $atts['link'] == 'true' ? $categories : wp_strip_all_tags($categories);
        }

        return $output;
    }

    public function post_terms_tag($atts)
    {
        $output = '';

        $atts = shortcode_atts(['tax' => '', 'link' => 'true'], $atts);

        $tax = sanitize_key($atts['tax']);

        if ( ! empty($tax)) {

            $terms = get_the_term_list($this->wp_post_obj->ID, $tax, '', ', ');

            if ( ! is_wp_error($terms)) {
                $output = $atts['link'] == 'true' ? $terms : wp_strip_all_tags($terms);
            }
        }

        return $output;
    }

    public function post_id_tag()
    {
        return $this->wp_post_obj->ID;
    }

    public function post_author_name_tag($atts)
    {
        $atts    = shortcode_atts(['link' => 'true'], $atts);
        $wp_user = get_user_by('id', $this->wp_post_obj->post_author);

        $output = $wp_user->display_name;

        if ($atts['link'] == 'true') {
            $output = '<a href="' . $wp_user->user_url . '">' . $wp_user->display_name . '</a>';
        }

        return $output;
    }

    public function post_author_website_tag()
    {
        return get_user_by('id', $this->wp_post_obj->post_author)->user_url;
    }

    public function post_author_email_tag()
    {
        return get_user_by('id', $this->wp_post_obj->post_author)->user_email;
    }

    public function post_author_avatar_url($atts)
    {
        if (empty($atts)) $atts = [];

        $atts['size'] = $atts['size'] ?? '512';

        return apply_filters(
            'mailoptin_post_author_avatar_url',
            get_avatar_url($this->post_author_email_tag(), $atts),
            $this->post_author_email_tag(),
            $this
        );
    }

    public function post_meta_tag($atts)
    {
        $atts = shortcode_atts(['key' => ''], $atts);

        $key = sanitize_key($atts['key']);

        if (empty($key)) return '';

        $output = wp_kses_post(get_post_meta($this->wp_post_obj->ID, $key, true));

        return apply_filters('mo_email_campaign_shortcode_post_meta', $output, $key, $atts);
    }

    public function acf_custom_field($atts)
    {
        $atts = shortcode_atts(['field' => '', 'post_id' => '', 'format_value' => true], $atts);

        $field        = sanitize_key($atts['field']);
        $post_id      = absint($atts['post_id']);
        $format_value = in_array($atts['format_value'], ['true', true], true);

        if (empty($field) || ! function_exists('get_field')) return '';

        if (empty($post_id)) $post_id = $this->wp_post_obj->ID;

        $value = get_field($field, $post_id, $format_value);

        if (is_array($value)) {
            $value = implode(', ', $value);
        }

        return $value;
    }
}