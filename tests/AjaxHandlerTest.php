<?php

namespace MailOptin\Tests\Core;

use MailOptin\Core\AjaxHandler;
use WP_UnitTestCase;

class AjaxHandlerTest extends WP_UnitTestCase
{
    private function endpoint_on($uri)
    {
        $this->go_to(home_url($uri));

        return AjaxHandler::get_endpoint();
    }

    public function test_the_address_leaves_out_what_the_page_was_asked_to_do()
    {
        $this->assertSame('/shop/?mailoptin-ajax=%%endpoint%%', $this->endpoint_on('/shop/?add-to-cart=12&quantity=3'));
    }

    public function test_the_address_keeps_what_the_language_is_told_from()
    {
        $this->assertSame('/de/shop/?mailoptin-ajax=%%endpoint%%', $this->endpoint_on('/de/shop/'));
        $this->assertSame('/?lang=de&mailoptin-ajax=%%endpoint%%', $this->endpoint_on('/?lang=de&add-to-cart=12'));
        $this->assertSame('/?page_id=7&mailoptin-ajax=%%endpoint%%', $this->endpoint_on('/?page_id=7&add-to-cart=12'));
    }

    public function test_the_address_is_always_on_this_site()
    {
        foreach (['//name/', '///name/', '/"/name/', '/\\/name/'] as $uri) {
            $_SERVER['REQUEST_URI'] = $uri;

            $this->assertSame('/name/?mailoptin-ajax=%%endpoint%%', AjaxHandler::get_endpoint(), $uri);
        }
    }
}
