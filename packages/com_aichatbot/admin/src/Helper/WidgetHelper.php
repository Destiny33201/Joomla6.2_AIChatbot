<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Uri\Uri;

class WidgetHelper
{
    /** Image types the avatar may be. */
    protected const AVATAR_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif'];

    /**
     * Turns the Settings > Chat Widget > Profile Picture value into a full URL the
     * widget can load, or '' if none is set / the value isn't a safe image path.
     *
     * Joomla's media field stores values like
     *   images/team/logo.png#joomlaImage://local-images/team/logo.png?width=300&height=300
     * so the adapter info after '#' (and any '?' query) is stripped first. The result
     * must be a plain relative path to an image file: no scheme, no '..' segments.
     *
     * @param  mixed        $raw   The saved setting.
     * @param  string|null  $base  Site root URL (defaults to Uri::root()); injectable for tests.
     */
    public static function avatarUrl($raw, ?string $base = null): string
    {
        if (!\is_string($raw)) {
            return '';
        }

        $path = trim($raw);

        foreach (['#', '?'] as $cut) {
            if (($pos = strpos($path, $cut)) !== false) {
                $path = substr($path, 0, $pos);
            }
        }

        $path = str_replace('\\', '/', $path);

        // Reject anything that isn't a plain site-relative path BEFORE trimming the
        // leading slash, so '//host/x.png' is refused rather than quietly rewritten.
        if (strpos($path, '//') !== false) {
            return '';
        }

        $path = ltrim($path, '/');

        if ($path === ''
            || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)   // any scheme (http:, javascript:, data: ...)
            || preg_match('#(^|/)\.\.?(/|$)#', $path)         // '.' or '..' segments
        ) {
            return '';
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (!\in_array($ext, self::AVATAR_EXTENSIONS, true)) {
            return '';
        }

        // Encode each segment so spaces / special characters in filenames still work.
        $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));

        return rtrim($base ?? Uri::root(), '/') . '/' . $encoded;
    }
}
