<?php

namespace Tests\Unit;

use App\Services\RichTextSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CmsStyleSanitizerTest extends TestCase
{
    public static function unsafeStyles(): array
    {
        return array_map(fn (string $style): array => [$style], [
            'background:url(https://evil.test)',
            'background:URL(https://evil.test)',
            'background:u\\72l(https://evil.test)',
            'background:u/**/rl(https://evil.test)',
            'color:var(--site-secret)',
            'width:expression(alert(1))',
            'position:fixed', 'z-index:999', 'transform:scale(100)',
            'margin:-100px', 'margin:calc(0px - 100px)',
            'color:red!important', 'behavior:url(x.htc)',
        ]);
    }

    #[DataProvider('unsafeStyles')]
    public function test_css_cannot_escape_the_presentation_allowlist(string $style): void
    {
        $html = (new RichTextSanitizer)->sanitize('<div style="'.$style.';padding:12px">Text</div>');
        $this->assertSame('<div style="padding:12px">Text</div>', $html);
    }

    public function test_safe_colors_spacing_and_responsive_grid_are_preserved(): void
    {
        $html = '<section style="background:#0a0a0f;color:rgba(255,255,255,0.9);padding:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:12px">Text</section>';
        $this->assertSame($html, (new RichTextSanitizer)->sanitize($html));
    }
}
