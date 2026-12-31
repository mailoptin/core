<?php

namespace MailOptin\Tests\Core\EmailCampaigns;

use MailOptin\Core\EmailCampaigns\NewPublishPost\Templatify as NewPostTemplatify;
use MailOptin\Core\EmailCampaigns\PostsEmailDigest\PostsEmailDigest;
use MailOptin\Core\EmailCampaigns\PostsEmailDigest\Templatify as DigestTemplatify;
use MailOptin\Core\EmailCampaigns\Shortcodes;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;

class PostEmailsTest extends \WP_UnitTestCase
{
    /** Every image's alt text must come out as text, however the post's author wrote it. */
    public function test_featured_image_alt_text_is_escaped()
    {
        $alt   = 'A "quoted" word & more';
        $image = self::factory()->attachment->create_object('flower.jpg', 0, ['post_mime_type' => 'image/jpeg']);
        update_post_meta($image, '_wp_attachment_image_alt', $alt);

        $post = self::factory()->post->create_and_get();
        set_post_thumbnail($post, $image);

        $new_post = ER::add_email_campaign('New post', ER::NEW_PUBLISH_POST, 'Lucid');
        $digest   = ER::add_email_campaign('Digest', ER::POSTS_EMAIL_DIGEST, 'Lucid');

        $emails = [
            'new post'  => (new NewPostTemplatify($new_post, $post))->forge(),
            'digest'    => (new DigestTemplatify($digest, [$post]))->forge(),
            'shortcode' => (new Shortcodes($new_post))->from($post)->parse('[post-feature-image]'),
        ];

        foreach ($emails as $name => $html) {
            $document = new \DOMDocument();
            @$document->loadHTML($html);

            $images = array_filter(iterator_to_array($document->getElementsByTagName('img')), function ($img) {
                return false !== strpos($img->getAttribute('src'), 'flower.jpg');
            });

            $this->assertNotEmpty($images, $name);

            foreach ($images as $img) {
                $this->assertSame($alt, $img->getAttribute('alt'), $name);
            }
        }
    }

    public function test_password_protected_posts_are_not_emailed()
    {
        global $wpdb;

        $new_post = ER::add_email_campaign('New post', ER::NEW_PUBLISH_POST, 'Lucid');
        $digest   = ER::add_email_campaign('Digest', ER::POSTS_EMAIL_DIGEST, 'Lucid');
        ER::activate_email_campaign($new_post);

        $logs = function () use ($wpdb) {
            return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mo_campaign_log");
        };

        $before = $logs();

        $protected = self::factory()->post->create(['post_password' => 'secret', 'post_status' => 'publish']);
        $this->assertSame($before, $logs());

        $open = self::factory()->post->create(['post_status' => 'publish']);
        $this->assertSame($before + 1, $logs());

        $query           = (new PostsEmailDigest())->post_collect_query($digest);
        $query['fields'] = 'ids';
        $ids             = get_posts($query);

        $this->assertContains($open, $ids);
        $this->assertNotContains($protected, $ids);
    }
}
