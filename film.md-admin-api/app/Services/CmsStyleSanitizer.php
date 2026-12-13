<?php

namespace App\Services;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/** Presentation only: no URLs, custom properties, positioning or global CSS. */
class CmsStyleSanitizer implements AttributeSanitizerInterface
{
    private const PROPERTIES = [
        'color', 'background', 'background-color', 'font-size', 'font-weight',
        'font-style', 'font-family', 'line-height', 'letter-spacing', 'text-align',
        'text-decoration', 'text-transform', 'vertical-align', 'white-space',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-color', 'border-width', 'border-style', 'border-radius',
        'border-collapse', 'border-spacing', 'width', 'max-width', 'height',
        'max-height', 'display', 'gap', 'row-gap', 'column-gap', 'grid-template-columns',
        'flex-wrap', 'flex-direction', 'flex', 'align-items', 'justify-content',
        'object-fit', 'table-layout', 'list-style-type',
    ];

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): ?array
    {
        return ['style', 'class'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ($attribute === 'class') {
            $classes = array_filter(preg_split('/\s+/', $value), fn (string $class): bool => (bool) preg_match('/^(?:cms-[a-z0-9-]+|image|image-inline|image-style-[a-z-]+|table|text-tiny|text-small|text-big|text-huge)$/D', $class));

            return $classes ? implode(' ', $classes) : null;
        }

        $declarations = [];
        foreach (explode(';', $value) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $property = strtolower(trim($parts[0]));
            $css = trim($parts[1]);
            // A deliberately small CSS grammar. Escapes/comments/quotes/URLs and
            // !important cannot bypass the property or function allowlists.
            if (! in_array($property, self::PROPERTIES, true)
                || strlen($css) > 256
                || ! preg_match('/^[a-zA-Z0-9#.,%()\s+*\/-]+$/D', $css)
                || str_contains($css, '/*')
                || preg_match('/(?:^|[\s,(])-\d/', $css)) {
                continue;
            }
            preg_match_all('/([a-zA-Z-]+)\s*\(/', $css, $functions);
            if (array_diff(array_map('strtolower', $functions[1]), ['rgb', 'rgba', 'hsl', 'hsla', 'repeat', 'minmax', 'min', 'max', 'clamp'])) {
                continue;
            }
            $declarations[] = $property.':'.$css;
        }

        return $declarations ? implode(';', $declarations) : null;
    }
}
