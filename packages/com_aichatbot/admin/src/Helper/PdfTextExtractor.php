<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * Pure-PHP (no Composer, no shell) text extraction for PDF files.
 *
 * Reads the PDF's object structure rather than grepping for text operators, so it handles what
 * real-world PDF producers (Word, LibreOffice, Chrome, wkhtmltopdf, ReportLab, FPDF, TeX ...) emit:
 *   - Flate / ASCII85 / ASCIIHex / RunLength streams, PNG predictors
 *   - compressed object streams (PDF 1.5+)
 *   - fonts mapped through /ToUnicode CMaps (subset fonts, Identity-H / CID fonts)
 *   - WinAnsi / Mac / "Differences" encodings
 *   - text inside Form XObjects, page order from the page tree
 * Not supported: scanned/image-only PDFs (needs OCR) and encrypted PDFs.
 */
class PdfTextExtractor
{
    protected const MAX_SECONDS = 50;

    protected $raw;
    protected $objs     = [];   // num => [bodyStart, bodyEnd] inside $raw
    protected $embedded = [];   // num => body string from object streams
    protected $cache    = [];
    protected $fonts    = [];
    protected $deadline;
    protected $sawText      = false;
    protected $unmappable   = 0;
    public    $truncated    = false;

    public static function extract(string $raw): string
    {
        return (new self($raw))->run();
    }

    protected function __construct(string $raw)
    {
        $this->raw      = $raw;
        $this->deadline = microtime(true) + self::MAX_SECONDS;
    }

    protected function run(): string
    {
        if (strpos(substr($this->raw, 0, 1024), '%PDF-') === false) {
            throw new \RuntimeException('This file is not a valid PDF (no PDF header found).');
        }

        if (preg_match('~/Encrypt\s*(?:\d+\s+\d+\s+R|<<)~', $this->raw)) {
            throw new \RuntimeException('This PDF is password-protected or encrypted, so its text cannot be read. Open it, print it to a new PDF (or export it without protection) and upload that copy.');
        }

        $this->scanObjects();

        if (!$this->objs && !$this->embedded) {
            throw new \RuntimeException('Could not read this PDF - it looks damaged or is not a standard PDF file.');
        }

        $out = [];

        foreach ($this->pageList() as [$page, $resources]) {
            if (microtime(true) > $this->deadline) {
                $this->truncated = true;
                break;
            }

            $t = $this->pageText($page, $resources);

            if (trim($t) !== '') {
                $out[] = $t;
            }
        }

        $text = trim(implode("\n\n", $out));

        if ($text === '') {
            if ($this->unmappable > 0) {
                throw new \RuntimeException('The text in this PDF uses embedded fonts without a character map, so it cannot be decoded reliably. Re-export the PDF from the original program, or paste the text into a Text item instead.');
            }

            throw new \RuntimeException('No selectable text was found in this PDF - it looks like a scan or image-only PDF, which would need OCR (not supported). Use a text-based PDF, or paste the text into a Text item.');
        }

        // Join lines that were only wrapped by the page width ("...the\nquick..." -> "...the quick...").
        $text = preg_replace('/(?<=[a-z,])\n(?=[a-z])/u', ' ', $text) ?? $text;

        return TextHelper::clean(strtr($text, [
            "\xEF\xAC\x80" => 'ff', "\xEF\xAC\x81" => 'fi', "\xEF\xAC\x82" => 'fl',
            "\xEF\xAC\x83" => 'ffi', "\xEF\xAC\x84" => 'ffl',
        ]));
    }

    // ------------------------------------------------------------------ object table

    protected function scanObjects(): void
    {
        $raw = $this->raw;

        if (!preg_match_all('~(?<![0-9])(\d{1,10})\s+(\d{1,5})\s+obj\b~', $raw, $m, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $count = \count($m[0]);

        for ($k = 0; $k < $count; $k++) {
            $num   = (int) $m[1][$k][0];
            $start = $m[0][$k][1] + \strlen($m[0][$k][0]);
            $end   = strpos($raw, 'endobj', $start);

            if ($end === false) {
                $end = $k + 1 < $count ? $m[0][$k + 1][1] : \strlen($raw);
            }

            $this->objs[$num] = [$start, $end];
        }

        // Objects stored inside compressed object streams.
        foreach (array_keys($this->objs) as $num) {
            [$s, $e] = $this->objs[$num];

            if (!preg_match('~^\s*<<(?:(?!stream).){0,600}?/Type\s*/ObjStm~s', substr($raw, $s, 700))) {
                continue;
            }

            $dict = $this->getObject($num);
            $data = \is_array($dict) ? $this->streamData($num) : null;

            if ($data === null || !isset($dict['First'])) {
                continue;
            }

            $first = (int) $this->resolve($dict['First']);
            $n     = (int) $this->resolve($dict['N'] ?? 0);
            $nums  = preg_split('/\s+/', trim(substr($data, 0, $first)), -1, PREG_SPLIT_NO_EMPTY);

            for ($i = 0; $i < $n && isset($nums[2 * $i + 1]); $i++) {
                $on  = (int) $nums[2 * $i];
                $off = (int) $nums[2 * $i + 1];
                $nxt = isset($nums[2 * $i + 3]) ? (int) $nums[2 * $i + 3] : \strlen($data) - $first;

                if (!isset($this->objs[$on])) {
                    $this->embedded[$on] = substr($data, $first + $off, $nxt - $off);
                }
            }
        }
    }

    /** @return mixed parsed object value (dict/array/scalar) or null */
    protected function getObject(int $num)
    {
        if (\array_key_exists($num, $this->cache)) {
            return $this->cache[$num];
        }

        $val = null;

        if (isset($this->objs[$num])) {
            [$s, $e] = $this->objs[$num];
            $body    = substr($this->raw, $s, min($e - $s, 200000));
            $i       = 0;
            $val     = $this->parseValue($body, $i, true);
        } elseif (isset($this->embedded[$num])) {
            $i   = 0;
            $val = $this->parseValue($this->embedded[$num], $i, true);
        }

        return $this->cache[$num] = $val;
    }

    /** Follows indirect references. */
    protected function resolve($v)
    {
        for ($n = 0; $n < 10 && \is_array($v) && isset($v['ref']); $n++) {
            $v = $this->getObject($v['ref']);
        }

        return $v;
    }

    /** Raw (still encoded) stream bytes of an object, or null. */
    protected function rawStream(int $num, ?array $dict): ?string
    {
        if (!isset($this->objs[$num])) {
            return null;
        }

        [$s, $e] = $this->objs[$num];
        $body    = substr($this->raw, $s, $e - $s);

        if (!preg_match('~>>\s*stream(\r\n|\n|\r)~', $body, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $start = $m[0][1] + \strlen($m[0][0]);
        $len   = isset($dict['Length']) ? $this->resolve($dict['Length']) : null;

        if (\is_int($len) && $len >= 0 && strpos(substr($body, $start + $len, 20), 'endstream') !== false) {
            return substr($body, $start, $len);
        }

        $end = strpos($body, 'endstream', $start);
        $d   = $end === false ? substr($body, $start) : substr($body, $start, $end - $start);

        return preg_replace('/(\r\n|\n|\r)$/', '', $d, 1);
    }

    /** Fully decoded stream content of an object, or null if it cannot be decoded. */
    protected function streamData(int $num): ?string
    {
        $dict = $this->getObject($num);

        if (!\is_array($dict)) {
            return null;
        }

        $data = $this->rawStream($num, $dict);

        return $data === null ? null : $this->decodeFilters($dict, $data);
    }

    // ------------------------------------------------------------------ filters

    protected function decodeFilters(array $dict, string $data): ?string
    {
        $filters = $this->resolve($dict['Filter'] ?? ($dict['F'] ?? null));
        $parms   = $this->resolve($dict['DecodeParms'] ?? ($dict['DP'] ?? null));

        if ($filters === null) {
            return $data;
        }

        $filters = \is_array($filters) && !isset($filters['ref']) && array_values($filters) === $filters ? $filters : [$filters];
        $parms   = \is_array($parms) && array_values($parms) === $parms ? $parms : [$parms];

        foreach ($filters as $i => $f) {
            $f = $this->resolve($f);
            $p = $this->resolve($parms[$i] ?? null);

            switch ($f) {
                case '/FlateDecode':
                case '/Fl':
                    $data = $this->inflate($data);
                    if ($data === null) {
                        return null;
                    }
                    if (\is_array($p) && (int) $this->resolve($p['Predictor'] ?? 1) >= 10) {
                        $data = $this->pngPredictor($data, (int) $this->resolve($p['Columns'] ?? 1), (int) $this->resolve($p['Colors'] ?? 1), (int) $this->resolve($p['BitsPerComponent'] ?? 8));
                    }
                    break;
                case '/ASCII85Decode':
                case '/A85':
                    $data = $this->ascii85($data);
                    break;
                case '/ASCIIHexDecode':
                case '/AHx':
                    $hex  = preg_replace('/[^0-9A-Fa-f]/', '', explode('>', $data)[0]);
                    $data = (string) hex2bin(\strlen($hex) % 2 ? $hex . '0' : $hex);
                    break;
                case '/RunLengthDecode':
                case '/RL':
                    $data = $this->runLength($data);
                    break;
                default:
                    return null; // image codecs, LZW, Crypt ...
            }
        }

        return $data;
    }

    protected function inflate(string $d): ?string
    {
        $out = @gzuncompress($d);

        if ($out !== false) {
            return $out;
        }

        $out = @gzinflate(substr($d, 2));

        if ($out !== false) {
            return $out;
        }

        // Damaged / truncated stream: salvage what can be inflated.
        if (\function_exists('inflate_init')) {
            $ctx = @inflate_init(ZLIB_ENCODING_DEFLATE);

            if ($ctx !== false) {
                $res = '';
                foreach (str_split($d, 4096) as $part) {
                    $piece = @inflate_add($ctx, $part, ZLIB_SYNC_FLUSH);
                    if ($piece === false) {
                        break;
                    }
                    $res .= $piece;
                }
                if ($res !== '') {
                    return $res;
                }
            }
        }

        return null;
    }

    protected function ascii85(string $s): string
    {
        $s = preg_replace('/\s+/', '', $s);
        $s = preg_replace('/^<~/', '', $s);
        $p = strpos($s, '~>');
        if ($p !== false) {
            $s = substr($s, 0, $p);
        }

        $out   = '';
        $group = [];

        for ($i = 0, $n = \strlen($s); $i < $n; $i++) {
            $c = $s[$i];

            if ($c === 'z' && !$group) {
                $out .= "\0\0\0\0";
                continue;
            }

            $o = \ord($c) - 33;
            if ($o < 0 || $o > 84) {
                continue;
            }

            $group[] = $o;

            if (\count($group) === 5) {
                $v    = (((($group[0] * 85 + $group[1]) * 85 + $group[2]) * 85 + $group[3]) * 85) + $group[4];
                $out .= pack('N', $v);
                $group = [];
            }
        }

        if ($group) {
            $cnt = \count($group);
            while (\count($group) < 5) {
                $group[] = 84;
            }
            $v    = (((($group[0] * 85 + $group[1]) * 85 + $group[2]) * 85 + $group[3]) * 85) + $group[4];
            $out .= substr(pack('N', $v), 0, $cnt - 1);
        }

        return $out;
    }

    protected function runLength(string $d): string
    {
        $out = '';
        $i   = 0;
        $n   = \strlen($d);

        while ($i < $n) {
            $l = \ord($d[$i++]);
            if ($l === 128) {
                break;
            }
            if ($l < 128) {
                $out .= substr($d, $i, $l + 1);
                $i   += $l + 1;
            } else {
                $out .= str_repeat($d[$i++] ?? '', 257 - $l);
            }
        }

        return $out;
    }

    protected function pngPredictor(string $d, int $columns, int $colors, int $bpc): string
    {
        $bpp = max(1, (int) ceil($colors * $bpc / 8));
        $row = (int) ceil($columns * $colors * $bpc / 8);
        $out = '';
        $prev = str_repeat("\0", $row);

        for ($pos = 0, $n = \strlen($d); $pos + 1 + $row <= $n; $pos += 1 + $row) {
            $type = \ord($d[$pos]);
            $cur  = substr($d, $pos + 1, $row);
            $line = '';

            for ($i = 0; $i < $row; $i++) {
                $x = \ord($cur[$i]);
                $a = $i >= $bpp ? \ord($line[$i - $bpp]) : 0;
                $b = \ord($prev[$i]);
                $c = $i >= $bpp ? \ord($prev[$i - $bpp]) : 0;

                switch ($type) {
                    case 1: $x += $a; break;
                    case 2: $x += $b; break;
                    case 3: $x += ($a + $b) >> 1; break;
                    case 4:
                        $p  = $a + $b - $c;
                        $pa = abs($p - $a); $pb = abs($p - $b); $pc = abs($p - $c);
                        $x += ($pa <= $pb && $pa <= $pc) ? $a : (($pb <= $pc) ? $b : $c);
                        break;
                }

                $line .= \chr($x & 255);
            }

            $out .= $line;
            $prev = $line;
        }

        return $out;
    }

    // ------------------------------------------------------------------ page tree

    /** @return array<int,array{0:array,1:array}> [page dictionary, inherited resources] in reading order */
    protected function pageList(): array
    {
        $pages = [];
        $root  = null;

        if (preg_match_all('~/Root\s+(\d+)\s+\d+\s+R~', $this->raw, $m)) {
            $root = (int) end($m[1]);
        }

        if ($root !== null) {
            $cat = $this->getObject($root);

            if (\is_array($cat) && isset($cat['Pages'])) {
                $seen = [];
                $this->walkPages($cat['Pages'], [], $pages, $seen, 0);
            }
        }

        if (!$pages) {
            // No usable page tree: take every /Page object in file order.
            $nums = array_unique(array_merge(array_keys($this->objs), array_keys($this->embedded)));
            sort($nums);

            foreach ($nums as $num) {
                $d = $this->getObject($num);

                if (\is_array($d) && ($d['Type'] ?? null) === '/Page') {
                    $pages[] = [$d, $this->resolve($d['Resources'] ?? []) ?: []];
                }
            }
        }

        return $pages;
    }

    protected function walkPages($node, array $inherited, array &$pages, array &$seen, int $depth): void
    {
        if ($depth > 40 || \count($pages) > 5000) {
            return;
        }

        if (\is_array($node) && isset($node['ref'])) {
            if (isset($seen[$node['ref']])) {
                return;
            }
            $seen[$node['ref']] = true;
        }

        $d = $this->resolve($node);

        if (!\is_array($d)) {
            return;
        }

        $res = isset($d['Resources']) ? ($this->resolve($d['Resources']) ?: $inherited) : $inherited;

        if (isset($d['Kids'])) {
            foreach ((array) $this->resolve($d['Kids']) as $kid) {
                $this->walkPages($kid, $res, $pages, $seen, $depth + 1);
            }
        } elseif (($d['Type'] ?? '/Page') === '/Page') {
            $pages[] = [$d, $res];
        }
    }

    // ------------------------------------------------------------------ content streams

    protected function pageText(array $page, array $resources): string
    {
        $contents = $this->resolve($page['Contents'] ?? null);
        $refs     = \is_array($contents) && array_values($contents) === $contents ? $contents : [$page['Contents'] ?? null];
        $data     = '';

        foreach ($refs as $ref) {
            if (\is_array($ref) && isset($ref['ref'])) {
                $data .= ($this->streamData($ref['ref']) ?? '') . "\n";
            }
        }

        if (trim($data) === '') {
            return '';
        }

        $st = ['out' => '', 'nl' => false, 'moved' => false, 'font' => null, 'fs' => 10.0, 'a' => 1.0, 'e' => 0.0, 'lineE' => 0.0, 'endX' => null, 'y' => null, 'forms' => []];
        $this->interpret($data, $resources, $st, 0);

        return $st['out'];
    }

    protected function interpret(string $data, array $res, array &$st, int $depth): void
    {
        $i     = 0;
        $n     = \strlen($data);
        $stack = [];

        while ($i < $n) {
            $v = $this->parseValue($data, $i, false);

            if ($v === null && $i >= $n) {
                break;
            }

            if (!\is_array($v) || !isset($v['op'])) {
                $stack[] = $v;
                if (\count($stack) > 40) {
                    array_shift($stack);
                }
                continue;
            }

            $op = $v['op'];
            $c  = \count($stack);

            switch ($op) {
                case 'BT':
                    $st['a']     = 1.0;
                    $st['e']     = $st['lineE'] = 0.0;
                    break;
                case 'Tf':
                    if ($c >= 2 && \is_string($stack[$c - 2])) {
                        $st['font'] = $this->fontFor($res, $stack[$c - 2]);
                        $st['fs']   = abs((float) $stack[$c - 1]) ?: 10.0;
                    }
                    break;
                case 'Td':
                case 'TD':
                    if ($c >= 2) {
                        $tx = (float) $stack[$c - 2];
                        $st['lineE'] += $tx * $st['a'];
                        $st['e']      = $st['lineE'];

                        if (abs((float) $stack[$c - 1]) > 0.01) {
                            $st['nl'] = true;
                        } elseif (abs($tx) > 0.01) {
                            $st['moved'] = true;
                        }
                    }
                    break;
                case 'Tm':
                    if ($c >= 6) {
                        $y = (float) $stack[$c - 1];
                        if ($st['y'] !== null && abs($y - $st['y']) > 1.0) {
                            $st['nl'] = true;
                        } else {
                            $st['moved'] = true;
                        }
                        $st['y']     = $y;
                        $st['a']     = hypot((float) $stack[$c - 6], (float) $stack[$c - 5]) ?: 1.0;
                        $st['e']     = $st['lineE'] = (float) $stack[$c - 2];
                    }
                    break;
                case 'T*':
                    $st['nl'] = true;
                    $st['e']  = $st['lineE'];
                    break;
                case 'Tj':
                    if ($c >= 1) {
                        $this->show($st, $stack[$c - 1]);
                    }
                    break;
                case "'":
                    $st['nl'] = true;
                    $st['e']  = $st['lineE'];
                    if ($c >= 1) {
                        $this->show($st, $stack[$c - 1]);
                    }
                    break;
                case '"':
                    $st['nl'] = true;
                    $st['e']  = $st['lineE'];
                    if ($c >= 1) {
                        $this->show($st, $stack[$c - 1]);
                    }
                    break;
                case 'TJ':
                    if ($c >= 1 && \is_array($stack[$c - 1])) {
                        foreach ($stack[$c - 1] as $piece) {
                            if (\is_array($piece) && isset($piece['str'])) {
                                $this->show($st, $piece);
                            } elseif (is_numeric($piece)) {
                                // Kerning: a big negative number is how many producers draw a word space.
                                $st['e'] -= ((float) $piece / 1000) * $st['fs'] * $st['a'];
                                if ($piece < -200 && $st['out'] !== '' && !ctype_space(substr($st['out'], -1))) {
                                    $st['out'] .= ' ';
                                    $st['endX'] = $st['e'];
                                }
                            }
                        }
                    }
                    break;
                case 'Do':
                    if ($c >= 1 && \is_string($stack[$c - 1]) && $depth < 5) {
                        $this->doForm($res, $stack[$c - 1], $st, $depth);
                    }
                    break;
                case 'ID':
                    // Inline image: skip its binary data up to the EI marker.
                    if (preg_match('~\sEI(?=\s|$)~', $data, $mm, PREG_OFFSET_CAPTURE, $i)) {
                        $i = $mm[0][1] + 3;
                    } else {
                        $i = $n;
                    }
                    break;
            }

            $stack = [];
        }
    }

    protected function doForm(array $res, string $name, array &$st, int $depth): void
    {
        $xo  = $this->resolve($res['XObject'] ?? null);
        $ref = \is_array($xo) ? ($xo[ltrim($name, '/')] ?? null) : null;

        if (!\is_array($ref) || !isset($ref['ref']) || isset($st['forms'][$ref['ref']])) {
            return;
        }

        $st['forms'][$ref['ref']] = true;
        $form = $this->getObject($ref['ref']);

        if (\is_array($form) && ($form['Subtype'] ?? '') === '/Form') {
            $data = $this->streamData($ref['ref']);

            if ($data !== null) {
                $fres = isset($form['Resources']) ? ($this->resolve($form['Resources']) ?: $res) : $res;
                $this->interpret($data, $fres, $st, $depth + 1);
            }
        }

        unset($st['forms'][$ref['ref']]);
    }

    protected function show(array &$st, $str): void
    {
        if (!\is_array($str) || !isset($str['str'])) {
            return;
        }

        [$text, $width, $known] = $this->decodeString($str['str'], $st['font']);
        $em                     = $st['fs'] * $st['a'];

        if ($text !== '') {
            $this->sawText = true;
            $out           = &$st['out'];

            if ($st['nl']) {
                if ($out !== '' && substr($out, -1) !== "\n") {
                    $out .= "\n";
                }
            } elseif ($out !== '' && !ctype_space(substr($out, -1))) {
                // Separate words that were positioned separately: a real gap between where the
                // previous text ended and where this starts (needs glyph widths to be known).
                if ($known && $st['endX'] !== null) {
                    if ($st['e'] - $st['endX'] > 0.15 * $em) {
                        $out .= ' ';
                    }
                } elseif ($st['moved']) {
                    $out .= ' ';
                }
            }

            $out .= $text;
            unset($out);
        }

        $st['nl'] = $st['moved'] = false;
        $st['e'] += ($width / 1000) * $em;
        $st['endX'] = $st['e'];
    }

    // ------------------------------------------------------------------ fonts

    protected function fontFor(array $res, string $name): ?array
    {
        $fonts = $this->resolve($res['Font'] ?? null);

        if (!\is_array($fonts)) {
            return null;
        }

        $ref = $fonts[ltrim($name, '/')] ?? null;

        if ($ref === null) {
            return null;
        }

        $key = \is_array($ref) && isset($ref['ref']) ? 'r' . $ref['ref'] : 'n' . md5(serialize($ref));

        if (!\array_key_exists($key, $this->fonts)) {
            $this->fonts[$key] = $this->loadFont($this->resolve($ref));
        }

        return $this->fonts[$key];
    }

    protected function loadFont($dict): ?array
    {
        if (!\is_array($dict)) {
            return null;
        }

        $f = ['multi' => (($dict['Subtype'] ?? '') === '/Type0'), 'bytes' => 2, 'map' => null, 'enc' => null, 'ucs2' => false, 'w' => null, 'dw' => 0];
        $enc = $this->resolve($dict['Encoding'] ?? null);

        if (isset($dict['ToUnicode']) && \is_array($dict['ToUnicode']) && isset($dict['ToUnicode']['ref'])) {
            $cm = $this->streamData($dict['ToUnicode']['ref']);

            if ($cm !== null) {
                [$f['map'], $bytes] = $this->parseCMap($cm);
                if ($bytes) {
                    $f['bytes'] = $bytes;
                }
                if (!$f['multi']) {
                    $f['bytes'] = 1;
                }
            }
        }

        if ($f['multi']) {
            if (\is_string($enc) && preg_match('/UCS2|UTF16/i', $enc)) {
                $f['ucs2'] = true;
            }
        } else {
            $f['enc'] = $this->simpleEncoding($enc);
        }

        $this->loadWidths($dict, $f);

        return $f;
    }

    /** Glyph widths (1/1000 em) so the reader can tell a real gap between words from tight spacing. */
    protected function loadWidths(array $dict, array &$f): void
    {
        if ($f['multi']) {
            $desc = $this->resolve($dict['DescendantFonts'] ?? null);
            $cid  = \is_array($desc) ? $this->resolve($desc[0] ?? null) : null;

            if (!\is_array($cid)) {
                return;
            }

            $f['dw'] = (float) $this->resolve($cid['DW'] ?? 1000);
            $f['w']  = [];
            $w       = $this->resolve($cid['W'] ?? []);
            $w       = \is_array($w) ? array_values($w) : [];

            for ($i = 0, $n = \count($w); $i < $n;) {
                $c1 = $this->resolve($w[$i] ?? null);
                $nx = $this->resolve($w[$i + 1] ?? null);

                if (\is_array($nx) && !isset($nx['ref'])) {
                    foreach ($nx as $k => $wd) {
                        $f['w'][(int) $c1 + $k] = (float) $this->resolve($wd);
                    }
                    $i += 2;
                } else {
                    $wd = (float) $this->resolve($w[$i + 2] ?? 0);
                    for ($c = (int) $c1, $to = min((int) $nx, (int) $c1 + 65535); $c <= $to; $c++) {
                        $f['w'][$c] = $wd;
                    }
                    $i += 3;
                }
            }

            return;
        }

        $widths = $this->resolve($dict['Widths'] ?? null);

        if (\is_array($widths)) {
            $first   = (int) $this->resolve($dict['FirstChar'] ?? 0);
            $f['w']  = [];
            $f['dw'] = 0;

            foreach (array_values($widths) as $k => $wd) {
                $f['w'][$first + $k] = (float) $this->resolve($wd);
            }
        }
    }

    /** @return array<int,string> byte => UTF-8 character */
    protected function simpleEncoding($enc): array
    {
        static $base = null;

        if ($base === null) {
            $base = [];
            for ($b = 32; $b < 256; $b++) {
                $ch       = mb_convert_encoding(\chr($b), 'UTF-8', 'Windows-1252');
                $base[$b] = ($ch === '?' && $b !== 63) ? '' : $ch;
            }
            $base[127] = '';
            $base[160] = ' ';
        }

        $table = $base;

        if (\is_array($enc) && isset($enc['Differences'])) {
            $code = 0;

            foreach ((array) $this->resolve($enc['Differences']) as $item) {
                $item = $this->resolve($item);

                if (\is_int($item) || \is_float($item)) {
                    $code = (int) $item;
                } elseif (\is_string($item) && $item !== '' && $item[0] === '/') {
                    $ch = PdfGlyphList::lookup(substr($item, 1));
                    if ($ch !== null) {
                        $table[$code] = $ch;
                    }
                    $code++;
                }
            }
        }

        return $table;
    }

    /** @return array{0:array<int,string>,1:?int} [code => UTF-8, bytes per code] */
    protected function parseCMap(string $s): array
    {
        $map   = [];
        $bytes = null;

        if (preg_match('~begincodespacerange\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>~', $s, $m)) {
            $bytes = max(1, intdiv(\strlen($m[1]), 2));
        }

        if (preg_match_all('~beginbfchar(.*?)endbfchar~s', $s, $blocks)) {
            foreach ($blocks[1] as $b) {
                if (preg_match_all('~<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>~', $b, $pp, PREG_SET_ORDER)) {
                    foreach ($pp as $p) {
                        $map[hexdec($p[1])] = $this->utf16hex($p[2]);
                    }
                }
            }
        }

        if (preg_match_all('~beginbfrange(.*?)endbfrange~s', $s, $blocks)) {
            foreach ($blocks[1] as $b) {
                if (!preg_match_all('~<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]*>|\[[^\]]*\])~', $b, $rr, PREG_SET_ORDER)) {
                    continue;
                }

                foreach ($rr as $r) {
                    $lo = hexdec($r[1]);
                    $hi = min(hexdec($r[2]), $lo + 65535);

                    if ($r[3][0] === '[') {
                        preg_match_all('~<([0-9A-Fa-f]*)>~', $r[3], $items);
                        foreach ($items[1] as $k => $h) {
                            if ($lo + $k <= $hi) {
                                $map[$lo + $k] = $this->utf16hex($h);
                            }
                        }
                    } else {
                        $hex = substr($r[3], 1, -1);
                        $bin = (string) hex2bin(\strlen($hex) % 2 ? $hex . '0' : $hex);

                        for ($code = $lo; $code <= $hi; $code++) {
                            $off = $code - $lo;
                            $cur = $bin;

                            if ($off > 0 && \strlen($bin) >= 2) {
                                $last = (\ord($bin[\strlen($bin) - 2]) << 8 | \ord($bin[\strlen($bin) - 1])) + $off;
                                $cur  = substr($bin, 0, -2) . pack('n', $last & 0xFFFF);
                            } elseif ($off > 0 && \strlen($bin) === 1) {
                                $cur = \chr((\ord($bin) + $off) & 0xFF);
                            }

                            $map[$code] = $this->utf16bin($cur);
                        }
                    }
                }
            }
        }

        return [$map, $bytes];
    }

    protected function utf16hex(string $hex): string
    {
        return $this->utf16bin((string) hex2bin(\strlen($hex) % 2 ? $hex . '0' : $hex));
    }

    protected function utf16bin(string $bin): string
    {
        if (\strlen($bin) === 1) {
            return mb_convert_encoding($bin, 'UTF-8', 'Windows-1252');
        }

        $s = mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');

        return \is_string($s) ? $s : '';
    }

    /** @return array{0:string,1:float,2:bool} [text, total glyph width in 1/1000 em, widths known] */
    protected function decodeString(string $bytes, ?array $font): array
    {
        if ($font === null) {
            $font = ['multi' => false, 'map' => null, 'enc' => $this->simpleEncoding(null), 'bytes' => 1, 'ucs2' => false, 'w' => null, 'dw' => 0];
        }

        $out   = '';
        $len   = \strlen($bytes);
        $width = 0.0;
        $known = $font['w'] !== null;
        $w     = $font['w'] ?? [];
        $dw    = (float) $font['dw'];

        if ($font['multi']) {
            if ($font['map'] === null) {
                if ($font['ucs2']) {
                    return [(string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE'), 1000.0 * ($len / 2), false];
                }
                $this->unmappable++;

                return ['', 0.0, false];
            }

            $step = max(1, (int) $font['bytes']);

            for ($i = 0; $i + $step <= $len; $i += $step) {
                $code = 0;
                for ($k = 0; $k < $step; $k++) {
                    $code = ($code << 8) | \ord($bytes[$i + $k]);
                }
                $out   .= $font['map'][$code] ?? '';
                $width += $w[$code] ?? $dw;
            }

            return [$out, $width, $known];
        }

        for ($i = 0; $i < $len; $i++) {
            $b      = \ord($bytes[$i]);
            $out   .= $font['map'][$b] ?? ($font['enc'][$b] ?? '');
            $width += $w[$b] ?? $dw;
        }

        return [$out, $width, $known];
    }

    // ------------------------------------------------------------------ PDF syntax parser

    /**
     * Parses one PDF value starting at $i. Names are returned as "/Name" strings, indirect
     * references as ['ref'=>n], strings as ['str'=>bytes], keywords/operators as ['op'=>word].
     */
    protected function parseValue(string $s, int &$i, bool $allowRefs)
    {
        $n = \strlen($s);

        // skip whitespace and comments
        while ($i < $n) {
            $c = $s[$i];
            if ($c === '%') {
                $nl = strcspn($s, "\r\n", $i);
                $i += $nl;
            } elseif ($c === ' ' || $c === "\n" || $c === "\r" || $c === "\t" || $c === "\f" || $c === "\0") {
                $i++;
            } else {
                break;
            }
        }

        if ($i >= $n) {
            return null;
        }

        $c = $s[$i];

        if ($c === '/') {
            $len  = strcspn($s, " \t\r\n\f\0()<>[]{}/%", $i + 1);
            $name = substr($s, $i + 1, $len);
            $i   += 1 + $len;

            if (strpos($name, '#') !== false) {
                $name = preg_replace_callback('/#([0-9A-Fa-f]{2})/', static function ($m) {
                    return \chr(hexdec($m[1]));
                }, $name);
            }

            return '/' . $name;
        }

        if ($c === '<' && ($s[$i + 1] ?? '') === '<') {
            $i += 2;
            $d  = [];

            while ($i < $n) {
                $this->skipSpace($s, $i);

                if (substr($s, $i, 2) === '>>') {
                    $i += 2;
                    break;
                }

                $before = $i;
                $k      = $this->parseValue($s, $i, $allowRefs);

                if (!\is_string($k) || $k === '' || $k[0] !== '/') {
                    if ($i === $before) {
                        $i++;
                    }
                    continue;
                }

                $d[substr($k, 1)] = $this->parseValue($s, $i, $allowRefs);
            }

            return $d;
        }

        if ($c === '<') {
            $end = strpos($s, '>', $i);

            if ($end === false) {
                $i = $n;

                return null;
            }

            $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $i + 1, $end - $i - 1));
            $i   = $end + 1;

            return ['str' => (string) hex2bin(\strlen($hex) % 2 ? $hex . '0' : $hex)];
        }

        if ($c === '(') {
            return ['str' => $this->literalString($s, $i)];
        }

        if ($c === '[') {
            $i++;
            $arr = [];

            while ($i < $n) {
                $this->skipSpace($s, $i);

                if (($s[$i] ?? '') === ']') {
                    $i++;
                    break;
                }

                $before = $i;
                $arr[]  = $this->parseValue($s, $i, $allowRefs);

                if ($i === $before) {
                    $i++;
                }
            }

            return $arr;
        }

        if ($c === ']' || $c === '>' || $c === ')' || $c === '{' || $c === '}') {
            $i++;

            return null;
        }

        if (preg_match('~[+-]?(?:\d+\.?\d*|\.\d+)~A', $s, $m, 0, $i)) {
            $i += \strlen($m[0]);

            if ($allowRefs && ctype_digit($m[0]) && preg_match('~\G\s+(\d+)\s+R(?![A-Za-z0-9])~', $s, $r, 0, $i)) {
                $i += \strlen($r[0]);

                return ['ref' => (int) $m[0]];
            }

            return strpbrk($m[0], '.') === false ? (int) $m[0] : (float) $m[0];
        }

        // keyword / operator
        $len = strcspn($s, " \t\r\n\f\0()<>[]{}/%", $i);

        if ($len === 0) {
            $i++;

            return null;
        }

        $word = substr($s, $i, $len);
        $i   += $len;

        if ($allowRefs) {
            if ($word === 'true') {
                return true;
            }
            if ($word === 'false') {
                return false;
            }
            if ($word === 'null') {
                return null;
            }
        }

        return ['op' => $word];
    }

    protected function skipSpace(string $s, int &$i): void
    {
        $n = \strlen($s);

        while ($i < $n) {
            $c = $s[$i];
            if ($c === '%') {
                $i += strcspn($s, "\r\n", $i);
            } elseif ($c === ' ' || $c === "\n" || $c === "\r" || $c === "\t" || $c === "\f" || $c === "\0") {
                $i++;
            } else {
                break;
            }
        }
    }

    /** Reads a (...) string with nesting and escapes, leaving $i after the closing parenthesis. */
    protected function literalString(string $s, int &$i): string
    {
        $n     = \strlen($s);
        $depth = 0;
        $out   = '';
        $i++; // opening (
        $depth = 1;

        while ($i < $n) {
            $c = $s[$i++];

            if ($c === '\\') {
                $e = $s[$i++] ?? '';

                switch ($e) {
                    case 'n': $out .= "\n"; break;
                    case 'r': $out .= "\r"; break;
                    case 't': $out .= "\t"; break;
                    case 'b': $out .= "\x08"; break;
                    case 'f': $out .= "\f"; break;
                    case "\r":
                        if (($s[$i] ?? '') === "\n") {
                            $i++;
                        }
                        break;
                    case "\n": break;
                    default:
                        if ($e >= '0' && $e <= '7') {
                            $oct = $e;
                            for ($k = 0; $k < 2 && isset($s[$i]) && $s[$i] >= '0' && $s[$i] <= '7'; $k++) {
                                $oct .= $s[$i++];
                            }
                            $out .= \chr(octdec($oct) & 255);
                        } else {
                            $out .= $e;
                        }
                }
                continue;
            }

            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                if (--$depth === 0) {
                    break;
                }
            }

            $out .= $c;
        }

        return $out;
    }
}
