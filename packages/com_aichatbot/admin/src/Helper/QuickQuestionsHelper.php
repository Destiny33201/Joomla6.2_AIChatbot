<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * Turns the saved Quick Questions setting into a plain array the widget's JS
 * config can use directly.
 *
 * Accepts two shapes:
 *  - the current subform rows ([['label' => .., 'question' => ..], ...], arrays or
 *    stdClass objects, with arbitrary keys), and
 *  - the legacy plain-text format ("Label | Question" per line) from earlier
 *    versions, so existing settings keep working after an upgrade.
 */
class QuickQuestionsHelper
{
    /**
     * @param  mixed  $raw
     * @return array<int, array{label:string, question:string}>
     */
    public static function parse($raw): array
    {
        if (\is_string($raw)) {
            return self::parseLegacyText($raw);
        }

        if (\is_object($raw)) {
            $raw = (array) $raw;
        }

        if (!\is_array($raw)) {
            return [];
        }

        $out = [];

        foreach ($raw as $row) {
            $row      = (array) $row;
            $label    = trim((string) ($row['label'] ?? ''));
            $question = trim((string) ($row['question'] ?? ''));

            // Ignore half-filled / blank rows rather than showing an empty button.
            if ($label === '' || $question === '') {
                continue;
            }

            $out[] = ['label' => $label, 'question' => $question];
        }

        return $out;
    }

    protected static function parseLegacyText(string $raw): array
    {
        $out = [];

        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);

            if ($line === '' || strpos($line, '|') === false) {
                continue;
            }

            [$label, $question] = array_map('trim', explode('|', $line, 2));

            if ($label === '' || $question === '') {
                continue;
            }

            $out[] = ['label' => $label, 'question' => $question];
        }

        return $out;
    }
}
