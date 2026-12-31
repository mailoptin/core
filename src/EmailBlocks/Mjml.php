<?php

namespace MailOptin\Core\EmailBlocks;

/**
 * The blocks' HTML, compiled from MJML (bin/email-blocks/build.js) into templates in mjml/ with
 * __MO_name__ slots. Filling one in is all that happens when an email is drawn: MJML's tables,
 * Outlook conditionals and widths come as MJML wrote them. Values MJML works out from others (an
 * Outlook width: the container less the padding) are worked out here the same way; the build checks
 * each template against MJML's own output for real values.
 */
class Mjml
{
    protected static $cache = [];

    public static function template($name)
    {
        $name = preg_replace('/[^a-z0-9-]/', '', (string)$name);

        if ( ! isset(self::$cache[$name])) {
            $file = __DIR__ . '/mjml/' . $name . '.html';
            $html = is_readable($file) ? (string)file_get_contents($file) : '';
            // Less the "generated" note.
            self::$cache[$name] = rtrim(preg_replace('/^<!--.*?-->\n/', '', $html), "\n");
        }

        return self::$cache[$name];
    }

    /**
     * A template with its slots filled. Values go in as given: escape them first. strtr() makes one
     * pass, so a value holding "__MO_x__" (or a {{placeholder}}) is not filled again.
     *
     * @param array $values slot name => value
     */
    public static function fill($name, $values)
    {
        $pairs = [];
        foreach ($values as $key => $value) $pairs['__MO_' . $key . '__'] = (string)$value;

        return strtr(self::template($name), $pairs);
    }

    /**
     * Padding as the four slots every template has.
     */
    public static function padding($value)
    {
        $value = is_array($value) ? $value : [];

        return [
            'pad_t' => absint($value['top'] ?? 0),
            'pad_r' => absint($value['right'] ?? 0),
            'pad_b' => absint($value['bottom'] ?? 0),
            'pad_l' => absint($value['left'] ?? 0),
        ];
    }

    /**
     * Images an author put in text, no wider than the $room pixels they have: scaled by CSS, and through the
     * width attribute for Outlook, which ignores max-width. An author's own smaller max-width is kept.
     */
    public static function fit_images($html, $room)
    {
        return preg_replace_callback('/<img\b[^>]*>/i', function ($match) use ($room) {
            $img   = $match[0];
            $style = preg_match('/\sstyle=(["\'])(.*?)\1/i', $img, $m) ? trim($m[2], " ;") : '';

            // Its width attribute, or the width its file has: in the name of a smaller size (-1024x683.jpg), or the original's.
            $width = 0;
            if (preg_match('/\swidth=["\']?(\d+)(?![\d%])/i', $img, $m) || preg_match('/-(\d+)x\d+\.\w+["\'?]/', $img, $m)) {
                $width = (int)$m[1];
            } elseif (preg_match('/\bwp-image-(\d+)/', $img, $m)) {
                $width = (int)(wp_get_attachment_metadata((int)$m[1])['width'] ?? 0);
            }

            // The author's own limit, when it's smaller than the column and than the image would be.
            $limit = preg_match('/(?:^|;)\s*max-width\s*:\s*(\d+)[\d.]*px/i', $style, $m) && $m[1] < $room ? (int)$m[1] : 0;
            $set   = preg_match('/(?:^|;)\s*width\s*:\s*(\d+)[\d.]*(px|%)/i', $style, $m) ? $m : [];
            $shown = $set ? ('px' === $set[2] ? (int)$set[1] : 0) : $width;
            if ($shown && $shown <= $limit) $limit = 0;

            $max  = $limit ?: (int)$room;
            $wide = $width > $max || ($limit && $set);
            if ($wide) {
                $img = preg_replace('/\s(?:width|height)=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $img);
                $img = substr_replace($img, ' width="' . $max . '"', 4, 0);
            }

            // A height set on a small image, such as an emoji, stays.
            // With a limit, the limit is its width where there's room; when its own width isn't known, the limit stays as it is.
            $fit = ( ! $limit ? 'max-width:100%;' : ($wide ? 'width:' . $limit . 'px;max-width:100%;' : '')) . ($wide || ! preg_match('/(?:^|;)\s*height\s*:/i', $style) ? 'height:auto;' : '');
            $img = preg_replace('/\sstyle=(["\']).*?\1/i', '', $img);

            return substr_replace($img, ' style="' . ('' === $style ? '' : str_replace('"', '&quot;', $style) . ';') . $fit . '"', 4, 0);
        }, (string)$html);
    }

    /**
     * A width as MJML writes it: no trailing zeros.
     */
    public static function number($value)
    {
        return rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
    }

    /**
     * What goes in an email's <head> when it has columns: their widths on wider screens. Added after
     * the CSS is inlined, as the inliner drops rules for classes it can't find.
     */
    public static function columns_head()
    {
        return self::template('columns-head');
    }
}
