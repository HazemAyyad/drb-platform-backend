<?php

namespace Tests\Feature\Phase9;

use App\Services\Platform\SafeImportedSvg;
use PHPUnit\Framework\TestCase;

class SafeImportedSvgTest extends TestCase
{
    public function test_static_original_shapes_and_local_gradient_references_are_supported(): void
    {
        $this->assertTrue(SafeImportedSvg::valid('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><defs><linearGradient id="gold"><stop offset="0" stop-color="#f0c000"/></linearGradient></defs><path fill="url(#gold)" d="M0 0h20v20H0z"/></svg>'));
        $this->assertTrue(SafeImportedSvg::valid('<svg xmlns="http://www.w3.org/2000/svg"><style>.a{fill:#00796b}</style><circle class="a" cx="5" cy="5" r="4"/></svg>'));
    }

    public function test_scripts_external_resources_entities_and_stylesheets_are_rejected_without_fetching_them(): void
    {
        foreach (['<script>alert(1)</script>', '<foreignObject><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject>',
            '<use href="https://other.example/icon.svg#id"/>', '<path onclick="alert(1)"/>',
            '<style>@import "https://other.example/a.css";</style>', '<path fill="url(https://other.example/a)"/>',
            '<path style="fill:u\\72l(https://other.example/a)"/>'] as $body) {
            $this->assertFalse(SafeImportedSvg::valid('<svg xmlns="http://www.w3.org/2000/svg">'.$body.'</svg>'));
        }
        $this->assertFalse(SafeImportedSvg::valid('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>'));
        $this->assertFalse(SafeImportedSvg::valid('<?xml-stylesheet href="https://other.example/a.css"?><svg xmlns="http://www.w3.org/2000/svg"/>'));
        $this->assertFalse(SafeImportedSvg::valid('<svg>'));
        $this->assertFalse(SafeImportedSvg::valid(str_repeat('x', 1024 * 1024 + 1)));
    }
}
