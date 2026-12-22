<?php

namespace MailOptin\Core\Tests\Functions;

use function MailOptin\Core\limit_text;

/** Shortening a post counts its words, not its markup, and never cuts a tag. */
class LimitTextTest extends \WP_UnitTestCase
{
    public function test_wherever_the_limit_lands_the_markup_is_whole()
    {
        $text = 'One two three <a href="https://example.com/a b" title="four five">six seven</a> eight '
            . '<h2 class="wp-block-heading has-large-font-size">Nine ten</h2> eleven <img src="x.jpg" alt="twelve words in here" /> thirteen <strong>fourteen</strong> fifteen';

        for ($limit = 1; $limit < 12; $limit++) {
            $short = limit_text($text, $limit);
            $plain = trim(str_replace('. . .', '', strip_tags($short)));

            $this->assertCount($limit, preg_split('/\s+/', $plain), $short);
            $this->assertStringContainsString('. . .', $short);
            $this->assertSame(force_balance_tags($short), $short, "Cut after $limit words");
            // Nothing is swallowed by a tag or an attribute left open.
            $this->assertStringEndsWith('. . .', trim(strip_tags($short)));
        }

        $this->assertSame($text, limit_text($text, 12));
    }

    public function test_css_is_not_counted_or_cut()
    {
        $text = '<style>.a { color: red } .b { color: blue }</style>One two three four';

        $this->assertSame('<style>.a { color: red } .b { color: blue }</style>One two . . .', limit_text($text, 2));
    }

    public function test_any_alphabet_is_shortened()
    {
        $this->assertSame('Весна в саду . . .', limit_text('Весна в саду приходит рано', 3));
        $this->assertSame('In 2026 we . . .', limit_text('In 2026 we planted more', 3));
    }
}
