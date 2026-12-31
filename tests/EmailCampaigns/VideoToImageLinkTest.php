<?php

namespace MailOptin\Tests\Core\EmailCampaigns;

use MailOptin\Core\EmailCampaigns\VideoToImageLink;

/** Links to videos in an email show as the video's picture. */
class VideoToImageLinkTest extends \WP_UnitTestCase
{
    const TEXT = "<p>https://www.youtube.com/watch?v=abc_123</p>\n<p>https://vimeo.com/76979871</p>";

    protected $asked = [];

    protected function answers($videos, $image)
    {
        add_filter('pre_http_request', function ($pre, $args, $url) use ($videos, $image) {
            $this->asked[] = wp_parse_url($url, PHP_URL_HOST);

            if (false !== strpos($url, 'oembed')) return $videos;
            if ($image && ! empty($args['filename'])) file_put_contents($args['filename'], $image);

            return ['response' => ['code' => $image ? 200 : 500, 'message' => ''], 'headers' => [], 'body' => '', 'cookies' => [], 'filename' => $args['filename']];
        }, 10, 3);
    }

    public function test_a_video_is_looked_up_once()
    {
        $this->answers(['response' => ['code' => 200], 'body' => '{"title":"Planting \\"tulips\\"","thumbnail_url":"https://i.example.com/tulips.jpg"}'], file_get_contents(DIR_TESTDATA . '/images/canola.jpg'));

        $html = (new VideoToImageLink(self::TEXT))->forge();
        $this->assertCount(4, $this->asked);
        $this->assertSame(2, substr_count($html, 'alt="Play video: Planting &quot;tulips&quot;"'));
        $this->assertStringContainsString('href="https://www.youtube.com/watch?v=abc_123"', $html);
        $this->assertStringContainsString('href="https://vimeo.com/76979871"', $html);
        $this->assertSame(2, preg_match_all('#src="[^"]+/uploads/[^"]+\.jpg"#', $html));

        $this->assertSame($html, (new VideoToImageLink(self::TEXT))->forge());
        $this->assertCount(4, $this->asked);
    }

    public function test_without_an_answer_there_is_a_placeholder()
    {
        $this->answers(new \WP_Error('timeout'), '');

        for ($i = 0; $i < 2; $i++) $html = (new VideoToImageLink(self::TEXT))->forge();

        $this->assertCount(2, $this->asked);
        $this->assertSame(2, substr_count($html, 'images/video-placeholder.png" alt="Play video"'));
    }

    public function test_without_the_picture_there_is_a_placeholder()
    {
        $this->answers(['response' => ['code' => 200], 'body' => '{"title":"Tulips","thumbnail_url":"https://i.example.com/tulips.jpg"}'], '');

        $this->assertSame(2, substr_count((new VideoToImageLink(self::TEXT))->forge(), 'images/video-placeholder.png" alt="Play video: Tulips"'));
    }
}
