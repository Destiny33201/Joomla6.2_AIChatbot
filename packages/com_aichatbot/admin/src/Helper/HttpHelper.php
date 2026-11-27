<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * One HTTP client + URL toolkit used by both the website crawler and the API source,
 * so both behave the same way and report problems in plain language.
 */
class HttpHelper
{
    public const USER_AGENT = 'JoomlaAiChatbot/1.0 (+knowledge-base-indexer)';

    /**
     * Validates a user-entered address and returns it ready to use.
     * "example.com/page" becomes "https://example.com/page". Only http(s) is allowed.
     *
     * @throws \RuntimeException with a message that tells the admin what to fix.
     */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            throw new \RuntimeException('No URL has been entered for this source.');
        }

        if (preg_match('#^([a-z][a-z0-9+.\-]*):(?://|(?!\d+(?:/|$)))#i', $url, $m)) {
            if (!\in_array(strtolower($m[1]), ['http', 'https'], true)) {
                throw new \RuntimeException('Only http:// and https:// addresses are supported (this one starts with "' . $m[1] . ':").');
            }
        } else {
            $url = 'https://' . ltrim($url, '/');
        }

        $url   = str_replace(' ', '%20', $url);
        $parts = parse_url($url);

        if (!$parts || empty($parts['host'])) {
            throw new \RuntimeException('"' . $url . '" is not a valid web address. Enter it like https://www.example.com/page');
        }

        return $url;
    }

    /**
     * Downloads a URL.
     *
     * @return array{body:string,status:int,type:string,url:string,truncated:bool,errno:int,curl_error:string}
     */
    public static function get(string $url, array $o = []): array
    {
        $o += ['timeout' => 20, 'connect_timeout' => 10, 'max_bytes' => 5 * 1024 * 1024, 'accept' => '*/*', 'max_redirects' => 5];

        $body      = '';
        $truncated = false;
        $max       = (int) $o['max_bytes'];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_WRITEFUNCTION  => static function ($ch, $chunk) use (&$body, &$truncated, $max) {
                if (strlen($body) + strlen($chunk) > $max) {
                    $body     .= substr($chunk, 0, max(0, $max - strlen($body)));
                    $truncated = true;

                    return -1; // abort the transfer: the response is bigger than we accept
                }
                $body .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => (int) $o['max_redirects'],
            CURLOPT_TIMEOUT        => (int) $o['timeout'],
            CURLOPT_CONNECTTIMEOUT => (int) $o['connect_timeout'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => self::USER_AGENT,
            CURLOPT_HTTPHEADER     => ['Accept: ' . $o['accept']],
            // Never let a redirect (or a typed address) switch to file://, gopher://, etc.
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);

        curl_exec($ch);
        $errno  = curl_errno($ch);
        $cerr   = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type   = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $eff    = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($truncated && $errno === 23) {
            $errno = 0; // our own abort, not a failure
            $cerr  = '';
        }

        return ['body' => $body, 'status' => $status, 'type' => $type, 'url' => $eff !== '' ? $eff : $url,
                'truncated' => $truncated, 'errno' => $errno, 'curl_error' => $cerr];
    }

    /**
     * Plain-language reason why a response is unusable, or null when it is fine.
     */
    public static function failure(array $r, string $url): ?string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);
        $hp   = $host . ($port ? ':' . $port : '');

        switch ($r['errno']) {
            case 0:
                break;
            case 3:
                return 'The address is not valid: ' . $url;
            case 6:
                return 'Could not find the server "' . $host . '" (DNS lookup failed). Check the address for typos, and that this server can reach the internet.';
            case 7:
                return 'Could not connect to ' . $hp . ' (connection refused or blocked by a firewall).';
            case 28:
                return 'The server at ' . $host . ' did not answer in time (timeout).';
            case 35: case 51: case 53: case 54: case 58: case 59: case 60: case 77: case 82: case 83: case 90: case 91:
                return 'A secure (HTTPS) connection to ' . $host . ' could not be made: ' . $r['curl_error']
                    . '. The site\'s certificate may be expired, self-signed or not trusted by this server.';
            case 47:
                return 'The address redirected too many times (possible redirect loop).';
            case 52: case 56:
                return 'The server at ' . $host . ' closed the connection without answering (' . $r['curl_error'] . ').';
            default:
                return 'The request failed: ' . $r['curl_error'] . ' (curl error ' . $r['errno'] . ').';
        }

        $s = (int) $r['status'];

        if ($s >= 400) {
            switch (true) {
                case $s === 401:
                    return 'The server asked for a login or API key (HTTP 401 Unauthorized). Authenticated sources are not supported - use an address that is publicly readable.';
                case $s === 403:
                    return 'Access to this address is forbidden (HTTP 403). The page may be private, or the server blocks automated requests.';
                case $s === 404:
                    return 'The page was not found (HTTP 404). Check the address.';
                case $s === 410:
                    return 'The page no longer exists (HTTP 410).';
                case $s === 429:
                    return 'The server is limiting how often it can be called (HTTP 429). Try again later.';
                case $s >= 500:
                    return 'The server reported an error (HTTP ' . $s . ').';
                default:
                    return 'The server answered with HTTP ' . $s . '.';
            }
        }

        return null;
    }

    /**
     * Short human-readable excerpt of an error body (JSON "message"/"error" fields when present).
     */
    public static function snippet(string $body, int $max = 200): string
    {
        $body = trim($body);

        if ($body === '') {
            return '';
        }

        $text = null;
        $json = json_decode(ltrim($body, "\xEF\xBB\xBF"), true);

        if (\is_array($json)) {
            foreach (['message', 'error_description', 'detail', 'error', 'title'] as $k) {
                if (isset($json[$k])) {
                    $v    = $json[$k];
                    $text = \is_scalar($v) ? (string) $v : (isset($v['message']) && \is_scalar($v['message']) ? (string) $v['message'] : null);
                    if ($text !== null) {
                        break;
                    }
                }
            }
        }

        if ($text === null) {
            $text = strip_tags($body);
        }

        $text = trim(preg_replace('/\s+/u', ' ', TextHelper::toUtf8($text)));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '...' : $text;
    }

    // ---------------------------------------------------------------- URL toolkit

    /**
     * Resolves a link found on $base into an absolute http(s) URL (RFC 3986 style):
     * keeps the port, handles "../", "./", "?query", "//host", "/abs" and directory-relative links,
     * drops #fragments. Returns null for links that are not web pages (mailto:, tel:, javascript:, #...).
     */
    public static function resolveUrl(string $ref, string $base): ?string
    {
        $ref = trim($ref);

        if ($ref === '' || $ref[0] === '#') {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $ref)) {
            if (!preg_match('#^https?://#i', $ref)) {
                return null;
            }
            $abs = $ref;
        } else {
            $b = parse_url($base);

            if (!$b || empty($b['host'])) {
                return null;
            }

            $scheme = $b['scheme'] ?? 'http';
            $auth   = $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
            $bpath  = $b['path'] ?? '/';

            if (strncmp($ref, '//', 2) === 0) {
                $abs = $scheme . ':' . $ref;
            } elseif ($ref[0] === '/') {
                $abs = $scheme . '://' . $auth . $ref;
            } elseif ($ref[0] === '?') {
                $abs = $scheme . '://' . $auth . $bpath . $ref;
            } else {
                $dir = substr($bpath, 0, (int) strrpos($bpath, '/') + 1);
                $abs = $scheme . '://' . $auth . ($dir === '' ? '/' : $dir) . $ref;
            }
        }

        $abs = preg_replace('/#.*$/s', '', $abs);
        $p   = parse_url($abs);

        if (!$p || empty($p['host'])) {
            return null;
        }

        $scheme = strtolower($p['scheme'] ?? 'http');
        $port   = $p['port'] ?? null;

        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme . '://' . strtolower($p['host']) . ($port ? ':' . $port : '')
            . self::removeDotSegments($p['path'] ?? '/') . (isset($p['query']) && $p['query'] !== '' ? '?' . $p['query'] : '');
    }

    protected static function removeDotSegments(string $path): string
    {
        $out = [];

        foreach (explode('/', $path) as $i => $seg) {
            if ($seg === '..') {
                if (\count($out) > 1) {
                    array_pop($out);
                }
            } elseif ($seg !== '.') {
                $out[] = $seg;
            }
        }

        $res = implode('/', $out);

        if ($res === '' || $res[0] !== '/') {
            $res = '/' . $res;
        }

        // "a/b/." and "a/b/.." end with a directory
        $last = basename($path);
        if (($last === '.' || $last === '..') && substr($res, -1) !== '/') {
            $res .= '/';
        }

        return $res;
    }

    /** Identity of a page for "have I been here already?" (case of the PATH matters, host case does not). */
    public static function urlKey(string $url): string
    {
        $abs = self::resolveUrl($url, $url) ?? $url;
        $abs = preg_replace('#^https?://#', '', $abs);

        return ($abs !== '/' ) ? rtrim($abs, '/') : $abs;
    }

    /** Host used for the "stay on same domain" rule: lower-case, without a leading "www.". */
    public static function hostKey(string $url): string
    {
        $h = strtolower((string) parse_url($url, PHP_URL_HOST));

        return strncmp($h, 'www.', 4) === 0 ? substr($h, 4) : $h;
    }

    public static function isTextual(string $contentType): bool
    {
        return $contentType === '' || (bool) preg_match('#(html|xml|text/|json)#i', $contentType);
    }
}
