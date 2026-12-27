<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Built files carry a fingerprint of their content in their name, so a browser may keep them for a year. The rule must
 * stay on those files only: anything else under that rule would be out of date for a year after a change.
 */
class BrowserKeepsBuildFilesTest extends TestCase
{
    public function test_only_built_files_are_kept_for_a_year(): void
    {
        $rules = (string) file_get_contents(dirname(__DIR__, 2).'/public/.htaccess');

        $this->assertSame(1, substr_count($rules, 'max-age=31536000'), 'one rule keeps files for a year');
        $this->assertMatchesRegularExpression(
            '~<IfModule mod_headers\.c>\s*<If "%\{REQUEST_URI\} =\~ m#\^/build/assets/#">\s*Header set Cache-Control "public, max-age=31536000, immutable"\s*</If>\s*</IfModule>~',
            $rules,
            'the rule covers /build/assets/ only, and a server without mod_headers ignores it'
        );
    }
}
