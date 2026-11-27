<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;

/**
 * Fetches web pages and extracts readable text, optionally following internal links
 * up to a depth / page limit. Runs synchronously and is bounded by depth, page limit
 * and a time budget so it stays safe within shared-hosting execution limits.
 */
class CrawlerHelper
{
    public const MAX_PAGES = 200;
    public const MAX_DEPTH = 5;

    /** Links to files that are not web pages are not worth a request. */
    protected const SKIP_EXT = '#\.(?:jpe?g|png|gif|webp|svg|ico|bmp|tiff?|pdf|docx?|xlsx?|pptx?|zip|rar|7z|gz|tar|mp3|mp4|avi|mov|wmv|flv|wav|ogg|css|js|json|xml|rss|atom|exe|dmg|apk|iso|woff2?|ttf|eot)$#i';

    /**
     * What happened during the last crawl (for the admin notice shown after indexing).
     *
     * @var array{fetched:int,skipped:array<string,string>,stopped:?string,limit:int}
     */
    public static $report = ['fetched' => 0, 'skipped' => [], 'stopped' => null, 'limit' => 0];

    /**
     * @return array<string,string> map of final URL => extracted plain text
     *
     * @throws \RuntimeException when the START page cannot be used (message explains why).
     */
    public static function crawl(string $startUrl, int $depth = 0, ?int $pageLimit = null, ?bool $sameDomainOnly = null): array
    {
        $params         = ComponentHelper::getParams('com_aichatbot');
        $startUrl       = HttpHelper::normalizeUrl($startUrl);
        $depth          = max(0, min(self::MAX_DEPTH, $depth));
        $pageLimit      = max(1, min(self::MAX_PAGES, $pageLimit ?? 25));
        $sameDomainOnly = $sameDomainOnly ?? (bool) $params->get('crawl_same_domain_only', 1);
        $deadline       = microtime(true) + self::timeBudget();

        self::$report = ['fetched' => 0, 'skipped' => [], 'stopped' => null, 'limit' => $pageLimit];

        $visited  = [];
        $seenText = [];
        $pages    = [];
        $queue    = [[$startUrl, 0]];
        $first    = true;
        $baseHost = '';

        while (!empty($queue)) {
            if (\count($pages) >= $pageLimit) {
                self::$report['stopped'] = 'limit';
                break;
            }

            if (microtime(true) > $deadline) {
                self::$report['stopped'] = 'time';
                break;
            }

            [$url, $d] = array_shift($queue);
            $key       = HttpHelper::urlKey($url);

            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;

            $r   = HttpHelper::get($url, ['accept' => 'text/html,application/xhtml+xml;q=0.9,text/plain;q=0.8,*/*;q=0.5']);
            $err = HttpHelper::failure($r, $url);

            if ($err === null && !HttpHelper::isTextual($r['type'])) {
                $kind = trim(explode(';', $r['type'])[0]);
                $err  = $first
                    ? 'This address returned a file of type "' . $kind . '", not a web page. To index a file, use the Document type and upload it.'
                    : 'not a web page (' . $kind . ')';
            }

            if ($err !== null) {
                if ($first) {
                    throw new \RuntimeException($err);
                }
                self::$report['skipped'][$url] = $err;
                continue;
            }

            // Pages are known by the address they ended up at (after redirects).
            $effective            = $r['url'];
            $visited[HttpHelper::urlKey($effective)] = true;

            if ($first) {
                $baseHost = HttpHelper::hostKey($effective);
                $first    = false;
            }

            $text = TextHelper::htmlToText($r['body'], $r['type']);

            if ($text === '') {
                self::$report['skipped'][$effective] = 'no readable text (the page may be built with JavaScript)';
            } elseif (!isset($seenText[md5($text)])) {
                $seenText[md5($text)] = true;
                $pages[$effective]    = $text;
            }

            if ($d < $depth && \count($queue) < 5000) {
                foreach (self::extractLinks($r['body'], $effective) as $link) {
                    if ($sameDomainOnly && HttpHelper::hostKey($link) !== $baseHost) {
                        continue;
                    }
                    if (!isset($visited[HttpHelper::urlKey($link)])) {
                        $queue[] = [$link, $d + 1];
                    }
                }
            }
        }

        if (empty($pages)) {
            throw new \RuntimeException('The page was loaded but no readable text was found on it. If it is built with JavaScript, the crawler cannot read it.');
        }

        self::$report['fetched'] = \count($pages);

        return $pages;
    }

    /** Seconds the crawl may use, kept well inside PHP's max_execution_time. */
    protected static function timeBudget(): float
    {
        $max = (int) ini_get('max_execution_time');

        return $max > 0 ? (float) max(10, min(60, (int) ($max * 0.5))) : 60.0;
    }

    /**
     * @return string[] absolute http(s) page URLs linked from the page
     */
    protected static function extractLinks(string $html, string $baseUrl): array
    {
        $base = $baseUrl;

        if (preg_match('/<base\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $html, $bm)) {
            $b = HttpHelper::resolveUrl(html_entity_decode($bm[1] !== '' ? $bm[1] : ($bm[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $baseUrl);
            if ($b) {
                $base = $b;
            }
        }

        $links = [];

        if (preg_match_all('/<a\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $href = $hit[1] !== '' ? $hit[1] : (($hit[2] ?? '') !== '' ? $hit[2] : ($hit[3] ?? ''));
                $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $abs  = HttpHelper::resolveUrl($href, $base);

                if ($abs === null || preg_match(self::SKIP_EXT, (string) parse_url($abs, PHP_URL_PATH))) {
                    continue;
                }

                $links[$abs] = true;
            }
        }

        return array_keys($links);
    }
}
