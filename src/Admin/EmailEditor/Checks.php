<?php

namespace MailOptin\Core\Admin\EmailEditor;

/**
 * Things worth a look before an email goes: warnings, never a block on saving or sending. Shown in
 * the editor (with a link to the element) and again on a broadcast's page before it's sent.
 */
class Checks
{
    /** Gmail clips emails over about 102 KB ("[Message clipped] View entire message"). */
    const SIZE_LIMIT = 102 * 1024;

    /** Placeholders every email fills in, whatever sends it. */
    const ALWAYS = ['unsubscribe', 'webversion', 'preferences', 'list.name', 'company_name', 'company_address', 'company_address_2', 'company_city', 'company_state', 'company_zip', 'company_country'];

    /**
     * @param array $state the email as the editor holds it (content, settings, code)
     * @param string $html the email drawn (before placeholders are filled in)
     * @param string[] $known placeholder keys this email fills in
     *
     * @return array [['ok' => bool, 'kind' => element|placeholder|subject|unsubscribe|size, 'text' => string, 'block' => id|null], ...] warnings first
     */
    public static function run($state, $html, $known)
    {
        $warn = [];
        $ok   = [];
        $known = array_merge(self::ALWAYS, (array)$known);

        foreach (self::blocks((array)($state['content'] ?? [])) as $block) {
            foreach (self::block_warnings($block) as $text) $warn[] = ['ok' => false, 'kind' => 'element', 'text' => $text, 'block' => (string)($block['id'] ?? '')];
        }

        if (isset($state['code'])) {
            foreach (self::html_warnings((string)$state['code']) as $text) $warn[] = ['ok' => false, 'kind' => 'element', 'text' => $text, 'block' => null];
        }

        // Placeholders this email can't fill in: they'd go out as written.
        $unknown = [];
        foreach (self::texts($state) as $where => $text) {
            if ( ! preg_match_all('/\{\{\s*([a-z0-9_.]+)\s*(?:\|[^}]*)?\}\}/i', $text, $m)) continue;
            foreach ($m[1] as $key) {
                if ( ! in_array($key, $known, true) && ! isset($unknown[$key])) $unknown[$key] = $where;
            }
        }
        foreach ($unknown as $key => $where) {
            $warn[] = ['ok' => false, 'kind' => 'placeholder', 'text' => sprintf(
                /* translators: %s: a placeholder such as {{cart.url}} */
                __('%s isn\'t filled in for this email: it would show as written.', 'mailoptin'),
                '{{' . $key . '}}'
            ), 'block' => is_string($where) && 0 === strpos($where, 'block:') ? substr($where, 6) : null];
        }

        $subject = trim((string)($state['settings']['email_campaign_title'] ?? ''));
        if ('' === $subject) {
            $warn[] = ['ok' => false, 'kind' => 'subject', 'text' => __('There\'s no subject.', 'mailoptin'), 'block' => null];
        } else {
            $ok[] = ['ok' => true, 'kind' => 'subject', 'text' => __('Subject', 'mailoptin'), 'block' => null];
        }

        if (false !== strpos($html, '{{unsubscribe}}') || false !== stripos($html, '[unsubscribe]')) {
            $ok[] = ['ok' => true, 'kind' => 'unsubscribe', 'text' => __('Unsubscribe link', 'mailoptin'), 'block' => null];
        } else {
            $warn[] = ['ok' => false, 'kind' => 'unsubscribe', 'text' => __('There\'s no unsubscribe link. People must be able to leave the list.', 'mailoptin'), 'block' => null];
        }

        $kb = (int)ceil(strlen($html) / 1024);
        if (strlen($html) > self::SIZE_LIMIT) {
            /* translators: %d: size in KB */
            $warn[] = ['ok' => false, 'kind' => 'size', 'text' => sprintf(__('The email is %d KB. Gmail clips emails over about 100 KB: readers must click to see the rest, and opens aren\'t counted.', 'mailoptin'), $kb), 'block' => null];
        } else {
            /* translators: %d: size in KB */
            $ok[] = ['ok' => true, 'kind' => 'size', 'text' => sprintf(__('Size %d KB of about 100 KB', 'mailoptin'), $kb), 'block' => null];
        }

        return array_merge($warn, $ok);
    }

    /** Every block, those in columns included. */
    protected static function blocks($content)
    {
        $all = [];
        foreach ($content as $block) {
            if ( ! is_array($block)) continue;
            $all[] = $block;
            foreach ((array)($block['columns'] ?? []) as $column) {
                foreach ((array)$column as $child) if (is_array($child)) $all[] = $child;
            }
        }

        return $all;
    }

    protected static function block_warnings($block)
    {
        $s    = is_array($block['settings'] ?? null) ? $block['settings'] : [];
        $warn = [];

        // Kept from when its plugin was on: not drawn, so not sent.
        if ( ! \MailOptin\Core\EmailBlocks\Blocks::get_instance()->get(sanitize_key((string)($block['type'] ?? '')))) {
            return [__('This element isn\'t available any more (the plugin that adds it may be off): it\'s kept, but won\'t be sent.', 'mailoptin')];
        }

        // A starter layout's prompt not replaced yet: "[Your headline]", exactly as a starter wrote it.
        $prompt  = null;
        $prompts = \MailOptin\Core\EmailBlocks\Starters::get_instance()->prompts();
        array_walk_recursive($s, function ($value) use (&$prompt, $prompts) {
            if (null !== $prompt || ! is_string($value) || false === strpos($value, '[')) return;
            $plain = html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES, 'UTF-8');
            foreach ($prompts as $text) {
                if (false !== strpos($plain, $text)) { $prompt = $text; break; }
            }
        });
        /* translators: %s: the text in brackets, e.g. "[Your headline]" */
        if (null !== $prompt) $warn[] = sprintf(__('Replace "%s": it\'s a prompt from the starter layout.', 'mailoptin'), $prompt);

        switch ($block['type'] ?? '') {
            case 'image':
                if ('' !== trim((string)($s['image_url'] ?? '')) && '' === trim((string)($s['image_alt_text'] ?? ''))) {
                    $warn[] = __('An image has no alt text. People who don\'t load images see nothing there.', 'mailoptin');
                }
                if ('#' === trim((string)($s['image_link'] ?? ''))) $warn[] = __('An image links to "#".', 'mailoptin');
                break;
            case 'button':
                $link = trim((string)($s['button_link'] ?? ''));
                if ('' === $link || '#' === $link) {
                    /* translators: %s: the button's text */
                    $warn[] = sprintf(__('The "%s" button doesn\'t link anywhere.', 'mailoptin'), wp_strip_all_tags((string)($s['button_text'] ?? '')));
                }
                break;
            case 'text':
                $warn = array_merge($warn, self::html_warnings((string)($s['text_content'] ?? '')));
                break;
            case 'posts':
                if (empty(array_filter((array)($s['post_list'] ?? [])))) $warn[] = __('The Posts element has no posts chosen, so nothing shows there.', 'mailoptin');
                break;
            case 'discount_code':
                if ('existing' === ($s['code_mode'] ?? '') && '' === trim((string)($s['existing_code'] ?? ''))) {
                    $warn[] = __('The discount code element has no coupon code.', 'mailoptin');
                }
                break;
        }

        return $warn;
    }

    /**
     * Blocks this email can't have any more (Products when Premium has lapsed or the shop is off):
     * they would be left out of what's sent.
     *
     * @return array warnings, as run() gives them
     */
    public static function unavailable_block_warnings($state, $email_campaign_id)
    {
        $warn = [];

        foreach (self::blocks($state['content'] ?? []) as $block) {
            $type     = (string)($block['type'] ?? '');
            $instance = \MailOptin\Core\EmailBlocks\Blocks::get_instance()->get($type);
            if ( ! $instance || $instance->available_for($email_campaign_id)) continue;

            $warn[] = ['ok' => false, 'kind' => 'element', 'text' => sprintf(
                /* translators: %s: a block's name, e.g. "Products" */
                __('The %s element won\'t be sent: it needs MailOptin Premium and a shop that\'s running.', 'mailoptin'),
                $instance->title()
            ), 'block' => (string)($block['id'] ?? '')];
        }

        return $warn;
    }

    /**
     * Discount codes in a broadcast: everyone gets the same code, so it must be a coupon the shop has.
     *
     * @return array warnings, as run() gives them
     */
    public static function broadcast_discount_warnings($state)
    {
        $warn  = [];
        $store = null;
        foreach (\MailOptin\Core\Automations\Stores\Stores::all() as $candidate) {
            if ($candidate->active()) { $store = $candidate; break; }
        }

        foreach (self::blocks($state['content'] ?? []) as $block) {
            if ('discount_code' !== ($block['type'] ?? '')) continue;

            $code = strtoupper(trim((string)($block['settings']['existing_code'] ?? '')));

            if ('' === $code) {
                $text = __('A broadcast\'s discount code is the same for everyone: enter a coupon your shop has.', 'mailoptin');
            } elseif ($store && ! $store->coupon_exists($code)) {
                /* translators: %s: a coupon code */
                $text = sprintf(__('There\'s no coupon "%s" in your shop.', 'mailoptin'), $code);
            } else {
                continue;
            }

            $warn[] = ['ok' => false, 'kind' => 'element', 'text' => $text, 'block' => (string)($block['id'] ?? '')];
        }

        return $warn;
    }

    /** Images without alt text and links to nowhere, in HTML written by hand. */
    protected static function html_warnings($html)
    {
        $warn = [];

        // An <img> without alt text that says something (quoted or not; data-alt isn't alt).
        if (preg_match('/<img(?![^>]*(?<![\w-])alt\s*=\s*(?:(["\'])\s*[^"\'\s][^"\']*\1|[^\s"\'>]+))[^>]*>/i', $html)) {
            $warn[] = __('An image has no alt text. People who don\'t load images see nothing there.', 'mailoptin');
        }

        if (preg_match('/<a\b[^>]*\bhref\s*=\s*["\']\s*#?\s*["\']/i', $html)) {
            $warn[] = __('A link goes nowhere ("#" or empty).', 'mailoptin');
        }

        if (self::has_sample_text($html)) $warn[] = __('Some of the text is still the sample text.', 'mailoptin');

        return $warn;
    }

    /** What a new email starts with, to be written over. */
    protected static function has_sample_text($text)
    {
        return false !== stripos($text, 'lorem ipsum') || false !== strpos(html_entity_decode($text, ENT_QUOTES, 'UTF-8'), __('Write your message here.', 'mailoptin'));
    }

    /** Whether an email still says "Write your message here." or the like. */
    public static function is_unwritten($email_campaign_id)
    {
        return self::has_sample_text(implode("\n", self::texts(EmailEditor::state($email_campaign_id))));
    }

    /**
     * The words an email is made of, by where they are: "subject", "preheader", "code", "block:<id>".
     */
    protected static function texts($state)
    {
        $texts = [
            'subject'   => (string)($state['settings']['email_campaign_title'] ?? ''),
            'preheader' => (string)($state['settings']['email_campaign_preheader'] ?? ''),
        ];

        if (isset($state['code'])) $texts['code'] = (string)$state['code'];

        foreach (self::blocks((array)($state['content'] ?? [])) as $block) {
            $words = [];
            if ( ! is_array($block['settings'] ?? null)) continue;
            array_walk_recursive($block['settings'], function ($value) use (&$words) {
                if (is_string($value)) $words[] = $value;
            });
            $texts['block:' . ($block['id'] ?? '')] = implode("\n", $words);
        }

        return $texts;
    }
}
