<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * Extracts plain text from uploaded documents without any Composer dependency,
 * since shared Joomla hosting rarely allows running `composer install`.
 *
 * - .txt / .md : read as text; any common encoding (UTF-8 with/without BOM, UTF-16, Windows-1252)
 * - .docx      : unzipped with PHP's ZipArchive and read as XML; deleted tracked changes, field codes
 *                and duplicate text-box fallbacks are left out, table cells are kept apart
 * - .pdf       : see PdfTextExtractor (text-based PDFs; scans need OCR and are not supported)
 */
class DocumentParser
{
    public const NS_W   = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    public const NS_MC  = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    public static function extract(string $absolutePath): string
    {
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));

        switch ($ext) {
            case 'txt':
            case 'md':
                $raw = @file_get_contents($absolutePath);

                if ($raw === false) {
                    throw new \RuntimeException('Could not read the uploaded file.');
                }

                $text = TextHelper::clean(TextHelper::toUtf8($raw));
                break;

            case 'docx':
                $text = self::extractDocx($absolutePath);
                break;

            case 'pdf':
                $raw = @file_get_contents($absolutePath);

                if ($raw === false) {
                    throw new \RuntimeException('Could not read the PDF file.');
                }

                $text = PdfTextExtractor::extract($raw);
                break;

            default:
                throw new \RuntimeException('Unsupported file type: .' . $ext);
        }

        if (trim($text) === '') {
            throw new \RuntimeException('The file contains no text (it is empty).');
        }

        return $text;
    }

    protected static function extractDocx(string $path): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required to read .docx files. Ask your host to enable it.');
        }

        $zip = new \ZipArchive();

        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Could not open the .docx file - it is corrupt or not a real Word document (an old .doc file renamed to .docx will not work).');
        }

        $stat = $zip->statName('word/document.xml');

        if ($stat === false) {
            $zip->close();
            throw new \RuntimeException('This is not a valid .docx file: word/document.xml is missing. Save it from Word as a .docx and try again.');
        }

        if ($stat['size'] > 80 * 1024 * 1024) {
            $zip->close();
            throw new \RuntimeException('The document is too large to read (over 80 MB of text).');
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xml === false || $xml === '') {
            throw new \RuntimeException('The .docx file has no readable content.');
        }

        if (!class_exists('DOMDocument')) {
            // Without the DOM extension fall back to a plain tag strip.
            $xml = preg_replace('#<w:(?:del|instrText)\b.*?</w:(?:del|instrText)>#s', '', $xml);
            $xml = preg_replace('#</w:p>|</w:tr>|<w:br\s*/?>#', "\n", $xml);
            $xml = preg_replace('#</w:tc>|<w:tab\s*/?>#', "\t", $xml);

            return TextHelper::clean(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
        }

        $prev = libxml_use_internal_errors(true);

        if (\PHP_VERSION_ID < 80000 && \function_exists('libxml_disable_entity_loader')) {
            libxml_disable_entity_loader(true);
        }

        $doc = new \DOMDocument();
        $ok  = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$ok || !$doc->documentElement) {
            throw new \RuntimeException('The .docx file is damaged - its text could not be parsed.');
        }

        $body = $doc->getElementsByTagNameNS(self::NS_W, 'body')->item(0) ?? $doc->documentElement;

        return TextHelper::clean(self::docxNode($body));
    }

    /** Text of a WordprocessingML node. */
    protected static function docxNode(\DOMNode $node): string
    {
        $out = '';

        foreach ($node->childNodes as $c) {
            if ($c->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            $ns    = $c->namespaceURI;
            $local = $c->localName;

            if ($ns === self::NS_MC) {
                // Text boxes appear twice (Choice + Fallback): keep one.
                if ($local === 'Fallback') {
                    continue;
                }
                $out .= self::docxNode($c);
                continue;
            }

            if ($ns !== self::NS_W) {
                $out .= self::docxNode($c);
                continue;
            }

            switch ($local) {
                case 't':
                    $out .= $c->textContent;
                    break;
                case 'tab':
                    $out .= "\t";
                    break;
                case 'br':
                case 'cr':
                    $out .= "\n";
                    break;
                case 'noBreakHyphen':
                    $out .= '-';
                    break;
                case 'p':
                    $out .= self::docxNode($c) . "\n";
                    break;
                case 'tbl':
                    $out .= "\n" . self::docxNode($c) . "\n";
                    break;
                case 'tr':
                    $cells = [];
                    foreach ($c->childNodes as $tc) {
                        if ($tc->nodeType === XML_ELEMENT_NODE && $tc->localName === 'tc') {
                            $cells[] = trim(preg_replace('/\s*\n\s*/', ' ', self::docxNode($tc)));
                        }
                    }
                    $out .= implode("\t", $cells) . "\n";
                    break;
                // Never part of the visible text:
                case 'del':
                case 'moveFrom':
                case 'delText':
                case 'instrText':
                case 'delInstrText':
                case 'fldChar':
                case 'footnoteReference':
                case 'endnoteReference':
                case 'pPr':
                case 'rPr':
                case 'tblPr':
                case 'trPr':
                case 'tcPr':
                case 'sectPr':
                    break;
                default:
                    $out .= self::docxNode($c);
            }
        }

        return $out;
    }
}
