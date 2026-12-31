<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A link to Dot.Finance that is passed on in a chat or a feed shows a designed picture, with a title and a description. */
class ShareImageTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'images/share-finance.png';

    public function test_the_file_is_a_picture_of_the_stated_size_and_light_enough_for_a_chat(): void
    {
        $info = getimagesize(public_path(self::FILE));

        $this->assertNotFalse($info);
        $this->assertSame([1200, 630, IMAGETYPE_PNG], [$info[0], $info[1], $info[2]]);
        $this->assertLessThan(300 * 1024, filesize(public_path(self::FILE)));
    }

    public function test_the_front_page_carries_the_picture_the_title_and_the_description_once(): void
    {
        $html = (string) $this->withoutVite()->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<meta property="og:image" content="'.asset(self::FILE).'">', $html);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
        foreach (['property="og:image"', 'property="og:title"', 'property="og:description"', 'property="og:url"', 'name="twitter:card"'] as $tag) {
            $this->assertSame(1, substr_count($html, $tag), $tag);
        }
    }
}
