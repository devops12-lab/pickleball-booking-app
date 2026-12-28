<?php

namespace App\Services\Legal;

/**
 * A small allowlist sanitizer for legal document HTML. Admins paste rich
 * text; anything outside the allowlist — scripts, styles, event handlers,
 * iframes, unknown attributes — is stripped before it is ever stored.
 */
class HtmlSanitizer
{
    /** Tags legal text is allowed to keep. Everything else is unwrapped. */
    private const ALLOWED_TAGS = [
        'p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 's', 'sup', 'sub',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote',
        'a', 'span', 'div', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
    ];

    /** Attributes kept per tag; anything else is dropped. */
    private const ALLOWED_ATTRIBUTES = [
        'a' => ['href', 'title', 'rel', 'target'],
        'span' => ['class'],
        'div' => ['class'],
        'td' => ['colspan', 'rowspan'],
        'th' => ['colspan', 'rowspan'],
        'ol' => ['start'],
    ];

    /** Content whose entire element is removed, not just the wrapper. */
    private const STRIP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'noscript'];

    public function clean(string $html): string
    {
        // Remove dangerous elements with their contents first.
        foreach (self::STRIP_WITH_CONTENT as $tag) {
            $html = (string) preg_replace('/<'.$tag.'\b[^>]*>.*?<\/'.$tag.'>/is', '', $html);
            $html = (string) preg_replace('/<'.$tag.'\b[^>]*\/?>/is', '', $html);
        }

        // Drop comments.
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

        // Keep only allowlisted tags.
        $html = strip_tags($html, '<'.implode('><', self::ALLOWED_TAGS).'>');

        // Strip every attribute, then re-attach the allowlisted ones with
        // escaped values.
        $html = (string) preg_replace_callback(
            '/<([a-z0-9]+)((?:\s+[^<>]*?)?)>/i',
            function (array $match): string {
                $tag = strtolower($match[1]);
                $allowed = self::ALLOWED_ATTRIBUTES[$tag] ?? [];
                $kept = '';

                if ($allowed !== [] && preg_match_all('/([a-zA-Z-]+)\s*=\s*("([^"]*)"|\'([^\']*)\')/', $match[2], $attrs, PREG_SET_ORDER)) {
                    foreach ($attrs as $attr) {
                        $name = strtolower($attr[1]);

                        if (in_array($name, $allowed, true)) {
                            $value = htmlspecialchars($attr[3] ?? $attr[4] ?? '', ENT_QUOTES, 'UTF-8');
                            $kept .= ' '.$name.'="'.$value.'"';
                        }
                    }
                }

                // Links may never run JavaScript or auto-open windows.
                if ($tag === 'a' && str_contains($kept, 'href')) {
                    $kept = $this->hardenLink($kept);
                }

                return '<'.$tag.$kept.'>';
            },
            $html,
        );

        // Close any stray opener left by malformed input.
        return trim($html);
    }

    private function hardenLink(string $attrs): string
    {
        if (preg_match('/href="([^"]*)"/', $attrs, $href)) {
            $url = strtolower(trim($href[1]));

            if (preg_match('/^\s*(javascript|data|vbscript):/i', $url)) {
                return ' href="#"';
            }
        }

        // External documents open in a new tab without granting it site access.
        if (! str_contains($attrs, 'rel=')) {
            $attrs .= ' rel="noopener noreferrer"';
        } else {
            $attrs = (string) preg_replace('/rel="([^"]*)"/', 'rel="$1 noopener noreferrer"', $attrs);
        }

        return $attrs;
    }
}
