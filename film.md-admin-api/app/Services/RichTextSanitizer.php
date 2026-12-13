<?php

namespace App\Services;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Cleans HTML written in the admin rich-text editor (CKEditor) before it is
 * stored or served to the storefront, which renders it as raw HTML.
 *
 * Scripts, event handlers (onerror, onclick …), javascript: URLs, iframes,
 * forms and similar are removed, so a compromised or careless editor account
 * cannot run code in visitors' browsers and steal their sessions.
 */
class RichTextSanitizer
{
    private ?HtmlSanitizer $sanitizer = null;

    public function sanitize(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return $this->sanitizer()->sanitize($html);
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array<string, string>
     */
    public function sanitizeTranslations(array $values): array
    {
        return array_map(fn (?string $value): string => $this->sanitize($value), $values);
    }

    private function sanitizer(): HtmlSanitizer
    {
        return $this->sanitizer ??= new HtmlSanitizer(
            (new HtmlSanitizerConfig)
                ->allowSafeElements()
                // CKEditor output: figures for images/tables/media, captions,
                // oEmbed placeholders for embedded videos.
                ->allowElement('figure', ['class', 'style'])
                ->allowElement('figcaption', ['class'])
                ->allowElement('oembed', ['url'])
                ->allowElement('img', ['src', 'alt', 'title', 'width', 'height', 'style', 'class', 'loading', 'srcset', 'sizes'])
                ->allowElement('a', ['href', 'title', 'target', 'rel', 'class'])
                ->allowAttribute('class', '*')
                ->allowAttribute('style', ['div', 'section', 'article', 'aside', 'p', 'span', 'a', 'strong', 'b', 'em', 'i', 'td', 'th', 'tr', 'thead', 'tbody', 'table', 'figure', 'figcaption', 'img', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'hr'])
                ->withAttributeSanitizer(new CmsStyleSanitizer)
                ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
                ->allowMediaSchemes(['https', 'http'])
                ->allowRelativeLinks()
                ->allowRelativeMedias()
                ->forceAttribute('a', 'rel', 'noopener noreferrer')
                ->withMaxInputLength(500_000),
        );
    }
}
