<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** The search's loading line is shown in the dropdown and said beside it: a list of choices may hold choices only. */
class SearchLoadingLineTest extends TestCase
{
    public function test_the_loading_line_is_not_an_announcement_inside_the_list(): void
    {
        $html = Blade::render('<x-dot.search name="q" label="Search" placeholder="Search" loading-text="Looking..." />');
        $list = substr($html, (int) strpos($html, 'role="listbox"'), (int) strpos($html, '</div>', (int) strpos($html, 'role="listbox"')) - (int) strpos($html, 'role="listbox"'));

        $this->assertStringContainsString('<p class="dsr-foot dsr-loading" aria-hidden="true">Looking...</p>', $list);
        $this->assertStringNotContainsString('aria-live', $html);
        $this->assertStringNotContainsString('role="status"', $list);
        $this->assertStringContainsString('<p class="dsr-sr" role="status"><span class="dsr-loading">Looking...</span></p>', $html);
    }
}
