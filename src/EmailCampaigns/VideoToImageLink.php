<?php

namespace MailOptin\Core\EmailCampaigns;


use function MailOptin\Core\moVar;

class VideoToImageLink
{
    protected $subject;

    public function __construct($subject)
    {
        $this->subject = $subject;
    }

    public function forge()
    {
        if (apply_filters('mailoptin_disable_videotoimagelink', false)) {
            return $this->subject;
        }

        return $this->findYoutube($this->findVimeo($this->subject));
    }

    protected function findYoutube($subject)
    {
        $return = preg_replace_callback(
            [
                // [^=][^"] is there so as not to match when used in a link on element attribute
                '/(?!.*(?:"))https:\/\/(?:www.)?youtube(?:-nocookie)?.com\/\watch\?v=([a-z0-9\-_]+)/i', // placed first to avoid recursion
                '/<iframe.*src="(?:.+)?youtube(?:-nocookie)?.com\/(?:embed|\?)?\/([a-z0-9\-_]+).+".+<\/iframe>/i'
            ],
            function ($matches) {

                return $this->convertYoutube($matches[1]);
            },
            $subject
        );

        if ( ! $return) return $subject;

        return $return;
    }

    public function findVimeo($subject)
    {
        $return = preg_replace_callback(
            [
                // (?!.*(?:")) is there so as not to match when used in a link on element attribute
                '/(?!.*(?:"))https:\/\/(?:www .)?vimeo.com\/([\d]+)/',
                '/<iframe.*src="(?:.+)?player.vimeo.com\/video\/(\d+).+".+<\/iframe>/'
            ],
            function ($matches) {
                return $this->convertVimeo($matches[1]);
            },
            $subject
        );

        if ( ! $return) return $subject;

        return $return;
    }

    protected function convertVimeo($id)
    {
        $video = $this->video("vimeo $id", sprintf('https://vimeo.com/api/oembed.json?url=https://vimeo.com/%d&width=640', $id), function ($response) {
            return [moVar($response, 'thumbnail_url_with_play_button', '') ?: moVar($response, 'thumbnail_url', ''), basename(moVar($response, 'thumbnail_url', ''))];
        });

        return $this->link(sprintf('https://vimeo.com/%d', $id), $video);
    }

    protected function convertYoutube($id)
    {
        $video = $this->video("youtube $id", sprintf('https://www.youtube.com/oembed?format=json&url=https://youtube.com/watch?v=%s', $id), function ($response) {
            if (empty($response['thumbnail_url'])) return ['', ''];

            // vimeocdn now only allow overlay play button from their domain.
            // you could use https://web-extract.constantcontact.com/v1/thumbnail?url=https://i.ytimg.com/vi/K4ubA4Ucij4/hqdefault.jpg
            // if vimeo start failing tomorrow
            $thumbnail = sprintf('https://i.vimeocdn.com/filter/overlay?src0=%s&src1=%s', $response['thumbnail_url'], 'https://f.vimeocdn.com/images_v6/share/play_icon_overlay.png');

            return [$thumbnail, basename($thumbnail)];
        });

        return $this->link('https://www.youtube.com/watch?v=' . $id, $video);
    }

    /**
     * A video's title and a copy of its thumbnail. Kept for a month, as an email is drawn again on every
     * change in the editor; asked for again after ten minutes when there was no answer.
     *
     * @param callable $thumbnail given the service's answer: the thumbnail's address and a name for the copy
     */
    protected function video($name, $oembed_url, $thumbnail)
    {
        $key   = 'mo_email_video_' . md5($name);
        $video = get_transient($key);

        if (is_array($video)) return $video;

        $video    = ['title' => '', 'image' => ''];
        $response = json_decode(wp_remote_retrieve_body(wp_remote_get($oembed_url)), true);

        if (is_array($response)) {
            $video['title'] = sanitize_text_field(moVar($response, 'title', ''));

            list($url, $file) = $thumbnail($response);
            if ( ! empty($url)) $video['image'] = (string)$this->url_upload_to_media($url, $file);
        }

        set_transient($key, $video, '' !== $video['image'] ? MONTH_IN_SECONDS : 10 * MINUTE_IN_SECONDS);

        return $video;
    }

    protected function link($url, $video)
    {
        return sprintf(
            '<div style="margin-top:5px;margin-bottom:5px"><a href="%s" target="_blank"><img src="%s" alt="%s" style="max-width:100%%;height:auto"></a></div>',
            esc_url($url),
            esc_url($video['image'] ?: MAILOPTIN_ASSETS_URL . 'images/video-placeholder.png'),
            esc_attr('' !== $video['title'] ? sprintf(__('Play video: %s', 'mailoptin'), $video['title']) : __('Play video', 'mailoptin'))
        );
    }

    /**
     * @source https://wordpress.stackexchange.com/a/251512/59917
     *
     * @param $url
     *
     * @return bool|string
     */
    protected function url_upload_to_media($url, $name = '')
    {
        require_once(ABSPATH . 'wp-admin/includes/file.php');

        $timeout_seconds = 5;

        $temp_file = download_url($url, $timeout_seconds);

        if ( ! is_wp_error($temp_file)) {

            $name = ! empty($name) ? $name : basename($url);

            if (strpos($name, '.jpg') === false) {
                $name .= '.jpg';
            }

            // Array based on $_FILE as seen in PHP file uploads
            $file = array(
                'name'     => ! empty($name) ? $name : basename($url), // ex: wp-header-logo.png
                'type'     => 'image/png',
                'tmp_name' => $temp_file,
                'error'    => 0,
                'size'     => filesize($temp_file),
            );

            $overrides = array(
                'test_form' => false,
                'test_size' => true,
            );

            $results = wp_handle_sideload($file, $overrides);

            if ( ! empty($results['error'])) {
                return false;
            }

            return $results['url'];

        }
    }
}