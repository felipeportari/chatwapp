<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Renders WhatsApp text (*bold*, _italic_, ~strike~, ```mono```, links) as HTML.
 * The text is escaped first; only the tags added here are ever emitted.
 */
class WhatsAppFormatter
{
    public static function toHtml(?string $text): HtmlString
    {
        $html = e((string) $text);

        $html = preg_replace('/```(.+?)```/s', '<code class="cw-mono">$1</code>', $html) ?? $html;
        $html = preg_replace('/(?<![\w*])\*(?!\s)([^*\n]+?)(?<!\s)\*(?![\w*])/u', '<strong>$1</strong>', $html) ?? $html;
        $html = preg_replace('/(?<![\w_])_(?!\s)([^_\n]+?)(?<!\s)_(?![\w_])/u', '<em>$1</em>', $html) ?? $html;
        $html = preg_replace('/(?<![\w~])~(?!\s)([^~\n]+?)(?<!\s)~(?![\w~])/u', '<del>$1</del>', $html) ?? $html;
        $html = preg_replace(
            '~\bhttps?://[^\s<]+[^\s<.,;:!?)\]\'"]~i',
            '<a href="$0" target="_blank" rel="noopener noreferrer nofollow" class="underline">$0</a>',
            $html,
        ) ?? $html;

        return new HtmlString(nl2br($html, false));
    }
}
