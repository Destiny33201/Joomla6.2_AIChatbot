<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * Text clean-up shared by every knowledge-base source (web pages, API responses,
 * uploaded documents): character-encoding conversion, control-character removal
 * and HTML -> plain text.
 */
class TextHelper
{
    /**
     * Turns raw bytes of unknown encoding into valid UTF-8.
     * Handles BOMs (UTF-8/16/32), BOM-less UTF-16, a charset hint (HTTP header / <meta>),
     * and falls back to Windows-1252 - the usual encoding of "legacy" text files.
     */
    public static function toUtf8(string $raw, ?string $hint = null): string
    {
        if ($raw === '') {
            return '';
        }

        $enc = null;

        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
            $hint = 'UTF-8';
        } elseif (strncmp($raw, "\xFF\xFE\x00\x00", 4) === 0) {
            $raw = substr($raw, 4);
            $enc = 'UTF-32LE';
        } elseif (strncmp($raw, "\x00\x00\xFE\xFF", 4) === 0) {
            $raw = substr($raw, 4);
            $enc = 'UTF-32BE';
        } elseif (strncmp($raw, "\xFF\xFE", 2) === 0) {
            $raw = substr($raw, 2);
            $enc = 'UTF-16LE';
        } elseif (strncmp($raw, "\xFE\xFF", 2) === 0) {
            $raw = substr($raw, 2);
            $enc = 'UTF-16BE';
        } else {
            // UTF-16 without a BOM: plain-ASCII text shows up as a NUL in every second byte.
            $sample = substr($raw, 0, 2000);
            $len    = strlen($sample);

            if ($len >= 4) {
                $odd = $even = 0;
                for ($i = 0; $i < $len; $i++) {
                    if ($sample[$i] === "\0") {
                        ($i % 2) ? $odd++ : $even++;
                    }
                }
                if ($odd > $len * 0.3 && $even === 0) {
                    $enc = 'UTF-16LE';
                } elseif ($even > $len * 0.3 && $odd === 0) {
                    $enc = 'UTF-16BE';
                }
            }
        }

        if ($enc !== null) {
            return self::convert($raw, $enc) ?? mb_scrub($raw);
        }

        if ($hint !== null && $hint !== '') {
            $h = strtolower(trim($hint, " \t\"'"));

            if ($h === 'utf-8' || $h === 'utf8') {
                if (mb_check_encoding($raw, 'UTF-8')) {
                    return $raw;
                }
            } else {
                // Browsers treat "iso-8859-1" as windows-1252; so do we.
                if ($h === 'iso-8859-1' || $h === 'latin1' || $h === 'us-ascii' || $h === 'ascii') {
                    $h = 'windows-1252';
                }
                $converted = self::convert($raw, $h);
                if ($converted !== null) {
                    return $converted;
                }
            }
        }

        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        return self::convert($raw, 'Windows-1252') ?? mb_scrub($raw);
    }

    protected static function convert(string $raw, string $from): ?string
    {
        try {
            $out = @mb_convert_encoding($raw, 'UTF-8', $from);
        } catch (\Throwable $e) {
            return null;
        }

        return \is_string($out) ? $out : null;
    }

    /**
     * Final tidy-up for any extracted text: valid UTF-8 only, no control characters,
     * consistent line endings, no runs of blanks.
     */
    public static function clean(string $text): string
    {
        if ($text === '') {
            return '';
        }

        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = self::toUtf8($text);
        }

        // Control characters (keep tab + newline), zero-width characters, soft hyphen, BOM.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $text = preg_replace('/[\x{FEFF}\x{200B}\x{200C}\x{200D}\x{00AD}]/u', '', $text) ?? $text;

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Non-breaking and other Unicode spaces -> normal space.
        $text = preg_replace('/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $text) ?? $text;
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/ ?\n ?/', "\n", $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /**
     * Finds the charset of an HTML response: HTTP header first, then <meta> tags.
     */
    public static function detectHtmlCharset(string $html, string $contentType = ''): ?string
    {
        if (preg_match('/charset\s*=\s*["\']?([A-Za-z0-9_\-:.]+)/i', $contentType, $m)) {
            return $m[1];
        }

        $head = substr($html, 0, 4096);

        if (preg_match('/<meta[^>]+charset\s*=\s*["\']?([A-Za-z0-9_\-:.]+)/i', $head, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Readable plain text from an HTML page. Drops navigation, footers, scripts, styles,
     * comments, SVG etc.; keeps headings/paragraphs/line breaks and separates table cells.
     * The page <title> is put first (when the body does not already start with it).
     *
     * @param  string  $raw          Raw response body (any encoding).
     * @param  string  $contentType  The HTTP Content-Type header, used to find the charset.
     */
    public static function htmlToText(string $raw, string $contentType = ''): string
    {
        $html = self::toUtf8($raw, self::detectHtmlCharset($raw, $contentType));

        if (class_exists('DOMDocument')) {
            $text = self::htmlToTextDom($html);

            if ($text !== null) {
                return $text;
            }
        }

        return self::htmlToTextRegex($html);
    }

    /** Elements whose text is page furniture rather than content. */
    protected const SKIP_TAGS = ['script', 'style', 'noscript', 'nav', 'footer', 'aside', 'svg', 'template',
        'iframe', 'object', 'embed', 'select', 'head', 'canvas', 'audio', 'video'];

    protected const BLOCK_TAGS = ['p', 'div', 'section', 'article', 'main', 'header', 'h1', 'h2', 'h3', 'h4', 'h5',
        'h6', 'ul', 'ol', 'li', 'table', 'tr', 'blockquote', 'pre', 'hr', 'br', 'dl', 'dt', 'dd', 'figure',
        'figcaption', 'address', 'fieldset', 'details', 'summary', 'form', 'tbody', 'thead', 'tfoot', 'caption', 'body'];

    protected static function htmlToTextDom(string $html): ?string
    {
        // The text is already UTF-8; a leftover <meta charset=...> would make libxml decode it a second time.
        $html = preg_replace('/<meta\b[^>]*charset[^>]*>/i', '', $html) ?? $html;

        $prev = libxml_use_internal_errors(true);
        $doc  = new \DOMDocument();

        try {
            $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
        } catch (\Throwable $e) {
            $ok = false;
        }

        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$ok) {
            return null;
        }

        $title  = '';
        $titles = $doc->getElementsByTagName('title');
        if ($titles->length) {
            $title = trim(preg_replace('/\s+/u', ' ', (string) $titles->item(0)->textContent));
        }

        $body = $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;

        if (!$body) {
            return null;
        }

        $out = [];
        self::walk($body, $out, false);
        $text = self::clean(implode('', $out));

        if ($title !== '' && stripos($text, $title) !== 0) {
            $text = $title . ($text !== '' ? "\n\n" . $text : '');
        }

        return $text;
    }

    protected static function walk(\DOMNode $node, array &$out, bool $inPre): void
    {
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $out[] = $inPre ? $child->nodeValue : preg_replace('/\s+/u', ' ', (string) $child->nodeValue);
                continue;
            }

            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue; // comments, processing instructions
            }

            $tag = strtolower($child->nodeName);

            if (\in_array($tag, self::SKIP_TAGS, true)) {
                continue;
            }

            if ($tag === 'br') {
                $out[] = "\n";
                continue;
            }

            $block = \in_array($tag, self::BLOCK_TAGS, true);
            $big   = \in_array($tag, ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'ul', 'ol', 'blockquote', 'pre', 'hr'], true);

            if ($block) {
                $out[] = $big ? "\n\n" : "\n";
            }

            self::walk($child, $out, $inPre || $tag === 'pre');

            if ($tag === 'td' || $tag === 'th') {
                $out[] = "\t";
            } elseif ($block) {
                $out[] = $big ? "\n\n" : "\n";
            }
        }
    }

    /** Fallback when the PHP DOM extension is missing. */
    protected static function htmlToTextRegex(string $html): string
    {
        $title = '';
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
            $title = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }

        $html = preg_replace('#<!--.*?-->#s', ' ', $html) ?? $html;
        $html = preg_replace('#<(head|script|style|noscript|nav|footer|aside|svg|template|iframe|object|select)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<(td|th)\b[^>]*>#i', "\t", $html) ?? $html;
        $html = preg_replace('#<br\s*/?>|</(p|div|li|tr|h[1-6]|section|article|table|ul|ol|blockquote|pre)\s*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = self::clean($text);

        if ($title !== '' && stripos($text, $title) !== 0) {
            $text = $title . ($text !== '' ? "\n\n" . $text : '');
        }

        return $text;
    }
}
