<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

class ChunkHelper
{
    /**
     * Splits text into overlapping chunks of at most $size characters.
     *
     * Cuts at the most natural boundary available - paragraph, then line, then sentence,
     * then word - and only as a last resort in the middle of a word, so a chunk can never be
     * bigger than $size no matter how the text is punctuated (JSON lines, tables, lists, PDFs...).
     * Line breaks are kept. The last ~$overlap characters of each chunk are repeated at the
     * start of the next one for context.
     *
     * @return string[]
     */
    public static function split(string $text, int $size = 900, int $overlap = 150): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text);
        $text = preg_replace('/ ?\n ?/', "\n", $text);
        $text = trim(preg_replace('/\n{3,}/', "\n\n", $text));

        if ($text === '') {
            return [];
        }

        if ($size < 200) {
            $size = 200;
        }
        if ($overlap < 0) {
            $overlap = 0;
        }
        if ($overlap >= $size) {
            $overlap = (int) ($size * 0.2);
        }

        // 1. Break the text into small "atoms" (each <= $size), remembering what separated them.
        $atoms = [];
        foreach (preg_split('/(\n\n+)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            if (trim($part) === '') {
                continue;
            }
            self::addAtoms($atoms, $part, $size, "\n\n");
        }

        // 2. Pack atoms into chunks.
        $chunks  = [];
        $current = '';
        $curLen  = 0;

        foreach ($atoms as [$atom, $sep]) {
            $len = mb_strlen($atom);
            $add = ($current === '' ? 0 : mb_strlen($sep)) + $len;

            if ($current !== '' && $curLen + $add > $size) {
                $chunks[] = $current;
                $tail     = self::tail($current, $overlap);

                if ($tail !== '' && mb_strlen($tail) + 1 + $len <= $size) {
                    $current = $tail . ' ' . $atom;
                    $curLen  = mb_strlen($tail) + 1 + $len;
                } else {
                    $current = $atom;
                    $curLen  = $len;
                }
                continue;
            }

            $current .= ($current === '' ? '' : $sep) . $atom;
            $curLen  += $add;
        }

        if (trim($current) !== '') {
            $chunks[] = $current;
        }

        return array_values(array_filter(array_map('trim', $chunks), static function ($c) {
            return $c !== '';
        }));
    }

    /**
     * Appends pieces of $text (each at most $size long) to $atoms as [text, separator-before].
     * Tries the coarsest structure that actually divides the text: lines, then sentences,
     * then words, and only as a last resort cuts in the middle of a word.
     */
    protected static function addAtoms(array &$atoms, string $text, int $size, string $sep, int $level = 0): void
    {
        $text = trim($text);

        if ($text === '') {
            return;
        }

        if (mb_strlen($text) <= $size) {
            $atoms[] = [$text, $sep];

            return;
        }

        for (; $level < 3; $level++) {
            if ($level === 0) {
                $pieces = explode("\n", $text);
                $join   = "\n";
            } elseif ($level === 1) {
                $pieces = preg_split('/(?<=[.!?。！？])\s+/u', $text) ?: [$text];
                $join   = ' ';
            } else {
                $pieces = preg_split('/\s+/u', $text) ?: [$text];
                $join   = ' ';
            }

            $pieces = array_values(array_filter($pieces, static function ($p) {
                return trim($p) !== '';
            }));

            if (\count($pieces) <= 1) {
                continue; // this level does not divide the text; try a finer one
            }

            if ($level === 2) {
                self::packWords($atoms, $pieces, $size, $sep);

                return;
            }

            $first = true;
            foreach ($pieces as $piece) {
                self::addAtoms($atoms, $piece, $size, $first ? $sep : $join, $level + 1);
                $first = false;
            }

            return;
        }

        // One unbroken run longer than the limit (long URL, base64, text without spaces): hard cut.
        for ($i = 0, $n = mb_strlen($text); $i < $n; $i += $size) {
            $atoms[] = [mb_substr($text, $i, $size), $i === 0 ? $sep : ' '];
        }
    }

    /** Joins words into runs of at most $size characters (used for long unpunctuated lines). */
    protected static function packWords(array &$atoms, array $words, int $size, string $sep): void
    {
        $run   = '';
        $first = true;

        $flush = static function () use (&$atoms, &$run, &$first, $sep) {
            if ($run !== '') {
                $atoms[] = [$run, $first ? $sep : ' '];
                $first   = false;
                $run     = '';
            }
        };

        foreach ($words as $w) {
            if (mb_strlen($w) > $size) {
                $flush();
                for ($i = 0, $n = mb_strlen($w); $i < $n; $i += $size) {
                    $atoms[] = [mb_substr($w, $i, $size), $first ? $sep : ' '];
                    $first   = false;
                }
                continue;
            }

            if ($run !== '' && mb_strlen($run) + 1 + mb_strlen($w) > $size) {
                $flush();
            }

            $run .= ($run === '' ? '' : ' ') . $w;
        }

        $flush();
    }

    /** Last ~$overlap characters of a chunk, starting at a word boundary. */
    protected static function tail(string $chunk, int $overlap): string
    {
        if ($overlap <= 0 || mb_strlen($chunk) <= $overlap) {
            return $overlap > 0 ? '' : '';
        }

        $tail = mb_substr($chunk, -$overlap);
        $tail = preg_replace('/^\S*\s+/u', '', $tail, 1) ?? $tail;

        return trim(str_replace("\n", ' ', $tail));
    }
}
