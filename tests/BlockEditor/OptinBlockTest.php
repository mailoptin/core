<?php

namespace MailOptin\Tests\Core\BlockEditor;

use MailOptin\Core\BlockEditor\Init;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

/**
 * The MailOptin block keeps its optin in "optin", which WPML can translate. Blocks saved before that keep it in "id".
 */
class OptinBlockTest extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        // MailOptin loads after "init" here, so its blocks aren't registered yet.
        if ( ! WP_Block_Type_Registry::get_instance()->is_registered('mailoptin/email-optin')) {
            Init::get_instance()->register_blocks();
        }

        add_shortcode('mo-optin-form', function ($atts) {
            return 'optin:' . $atts['id'];
        });
    }

    /**
     * @dataProvider blocks
     */
    public function test_the_block_shows_its_optin($attributes, $expected)
    {
        $html = do_blocks('<!-- wp:mailoptin/email-optin ' . $attributes . ' /-->');

        $this->assertSame($expected, trim(wp_strip_all_tags($html)));
    }

    public function blocks()
    {
        return [
            'new block'             => ['{"optin":"SpanishOpt"}', 'optin:SpanishOpt'],
            'older block, uuid'     => ['{"id":"EnglishOpt"}', 'optin:EnglishOpt'],
            'oldest block, numeric' => ['{"id":"12"}', 'optin:12'],
            'both: "optin" wins'    => ['{"optin":"SpanishOpt","id":"EnglishOpt"}', 'optin:SpanishOpt'],
            'no optin chosen'       => ['', ''],
            'old empty choice'      => ['{"id":"––––"}', ''],
        ];
    }
}
