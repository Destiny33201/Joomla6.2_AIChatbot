<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;

class IngestHelper
{
    /** Relative (to JPATH_ROOT) folder that holds uploaded knowledge-base files. */
    public const UPLOAD_DIR = 'media/com_aichatbot/uploads';

    public const MAX_UPLOAD_BYTES = 20 * 1024 * 1024;

    /**
     * Runs the full ingestion pipeline for one knowledge-base item:
     * obtain raw text (from upload / crawl / API / typed text) -> chunk ->
     * embed -> store -> update the KB row's status fields.
     *
     * @return string|null  An informational note for the admin (e.g. "3 pages were skipped"), or null.
     *
     * @throws \Throwable   on any failure; the message is also saved on the row.
     */
    public static function ingest(int $kbId): ?string
    {
        $db  = Factory::getContainer()->get('DatabaseDriver');
        $row = $db->setQuery(
            $db->getQuery(true)->select('*')->from('#__aichatbot_kb')->where('id = ' . (int) $kbId)
        )->loadObject();

        if (!$row) {
            throw new \RuntimeException('Knowledge base item #' . $kbId . ' not found.');
        }

        if (\function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        self::setStatus($kbId, 'indexing', null);

        // If PHP is killed mid-way (time/memory limit) the status would stay "indexing" forever.
        $finished = false;
        register_shutdown_function(static function () use (&$finished, $kbId) {
            if ($finished) {
                return;
            }
            try {
                self::setStatus($kbId, 'error', 'Indexing was interrupted - most likely PHP ran out of time or memory. Try a smaller source or fewer pages, or ask your host to raise max_execution_time / memory_limit.');
            } catch (\Throwable $e) {
                // nothing more we can do during shutdown
            }
        });

        $note = null;

        try {
            $texts = self::collect($row); // ['label/url' => 'plain text', ...]

            $clean = [];
            foreach ($texts as $label => $t) {
                $t = TextHelper::clean((string) $t);
                if ($t !== '') {
                    $clean[$label] = $t;
                }
            }

            $fullText = implode("\n\n", $clean);

            if ($row->type === 'website' && !empty(CrawlerHelper::$report['limit'])) {
                $note = self::crawlNote(CrawlerHelper::$report);
            }

            $db->setQuery(
                $db->getQuery(true)->update('#__aichatbot_kb')
                    ->set('content = ' . $db->quote(mb_substr($fullText, 0, 4000000)))
                    ->where('id = ' . (int) $kbId)
            )->execute();

            // Every failure below THROWS (rather than quietly setting a status and
            // returning) so callers - the Reindex button, the save handler - can tell
            // that indexing failed and say so, instead of reporting success.
            if ($fullText === '') {
                throw new \RuntimeException('No content could be extracted from this source.');
            }

            $params  = ComponentHelper::getParams('com_aichatbot');
            $size    = (int) $params->get('chunk_size', 900);
            $overlap = (int) $params->get('chunk_overlap', 150);

            $chunks = ChunkHelper::split($fullText, $size, $overlap);

            if (empty($chunks)) {
                throw new \RuntimeException('Content produced no chunks to index.');
            }

            $batches = array_chunk($chunks, 50);

            // Embed the FIRST batch before touching the existing index. The usual
            // failures (wrong model name, bad key, wrong URL) all fail on this very
            // first call, and when they do the item keeps its old, working chunks
            // instead of being wiped.
            $first = AiProviderHelper::embed($batches[0]);

            if ($first['error']) {
                throw new \RuntimeException('Embedding failed: ' . $first['error']);
            }

            VectorStoreHelper::deleteForKb($kbId);

            $count = 0;
            foreach ($batches as $n => $batch) {
                $result = $n === 0 ? $first : AiProviderHelper::embed($batch);

                if ($result['error']) {
                    // Failed part-way through: keep the displayed chunk count truthful.
                    $db->setQuery(
                        $db->getQuery(true)->update('#__aichatbot_kb')
                            ->set('chunk_count = ' . (int) $count)
                            ->where('id = ' . (int) $kbId)
                    )->execute();

                    throw new \RuntimeException('Embedding failed: ' . $result['error']);
                }

                foreach ($batch as $i => $chunkText) {
                    if (!isset($result['vectors'][$i])) {
                        continue;
                    }
                    VectorStoreHelper::upsertChunk($kbId, $count, $chunkText, $result['vectors'][$i]);
                    $count++;
                }
            }

            $db->setQuery(
                $db->getQuery(true)->update('#__aichatbot_kb')
                    ->set('chunk_count = ' . (int) $count)
                    ->set('last_indexed = ' . $db->quote(Factory::getDate()->toSql()))
                    ->set('index_status = ' . $db->quote('ready'))
                    ->set('error = NULL')
                    ->where('id = ' . (int) $kbId)
            )->execute();
        } catch (\Throwable $e) {
            self::setStatus($kbId, 'error', $e->getMessage());
            $finished = true;
            throw $e;
        }

        $finished = true;

        return $note;
    }

    /**
     * @return array<string,string> label/url => extracted text
     */
    protected static function collect(object $row): array
    {
        switch ($row->type) {
            case 'text':
                if (trim((string) $row->content) === '') {
                    throw new \RuntimeException('There is no text to index. Type or paste some text first.');
                }
                return [$row->title => TextHelper::toUtf8((string) $row->content)];

            case 'document':
                $path = self::storedPath((string) $row->source);
                return [$row->source => DocumentParser::extract($path)];

            case 'website':
                if (trim((string) $row->source) === '') {
                    throw new \RuntimeException('No URL has been entered for this website source.');
                }
                return CrawlerHelper::crawl(
                    (string) $row->source,
                    (int) $row->crawl_depth,
                    (int) ($row->crawl_page_limit ?: 20)
                );

            case 'api':
                if (trim((string) $row->source) === '') {
                    throw new \RuntimeException('No URL has been entered for this API source.');
                }
                $url = HttpHelper::normalizeUrl((string) $row->source);
                return [$url => self::fetchApi($url)];

            default:
                throw new \RuntimeException('Unknown knowledge base type: ' . $row->type);
        }
    }

    /** One-line summary of a crawl for the admin (skipped links, limits reached). */
    protected static function crawlNote(array $r): ?string
    {
        $parts = [];

        if ($r['stopped'] === 'limit') {
            $parts[] = 'The crawl stopped at the limit of ' . $r['limit'] . ' pages - raise "Max Pages Per Crawl" to index more.';
        } elseif ($r['stopped'] === 'time') {
            $parts[] = 'The crawl stopped because it ran out of time; only the pages fetched so far were indexed.';
        }

        if (!empty($r['skipped'])) {
            $list = [];
            foreach (\array_slice($r['skipped'], 0, 5, true) as $url => $why) {
                $list[] = $url . ' (' . $why . ')';
            }
            $more    = \count($r['skipped']) - \count($list);
            $parts[] = \count($r['skipped']) . ' link(s) could not be indexed: ' . implode('; ', $list) . ($more > 0 ? '; and ' . $more . ' more' : '') . '.';
        }

        return $parts ? 'Indexed ' . $r['fetched'] . ' page(s). ' . implode(' ', $parts) : null;
    }

    /**
     * Downloads an API endpoint and turns the response into plain text:
     * JSON -> readable "key: value" lines, HTML -> page text, XML -> text, anything else as-is.
     */
    protected static function fetchApi(string $url): string
    {
        $r = HttpHelper::get($url, [
            'accept'    => 'application/json, text/plain;q=0.9, text/html;q=0.8, application/xml;q=0.7, */*;q=0.5',
            'timeout'   => 30,
            'max_bytes' => 5 * 1024 * 1024,
        ]);

        $err = HttpHelper::failure($r, $url);

        if ($err !== null) {
            $snip = $r['status'] >= 400 ? HttpHelper::snippet($r['body']) : '';
            throw new \RuntimeException($err . ($snip !== '' ? ' Server said: "' . $snip . '"' : ''));
        }

        if ($r['truncated']) {
            throw new \RuntimeException('The response is larger than 5 MB. Point the API link at a smaller endpoint (for example with a filter or page parameter).');
        }

        $body = TextHelper::toUtf8($r['body'], TextHelper::detectHtmlCharset('', $r['type']));
        $body = ltrim($body, "\xEF\xBB\xBF \t\r\n");
        $type = strtolower($r['type']);

        if (trim($body) === '') {
            throw new \RuntimeException('The API returned an empty response (HTTP ' . $r['status'] . ', no content).');
        }

        $looksJson = $body[0] === '{' || $body[0] === '[';

        if ($looksJson || strpos($type, 'json') !== false) {
            $json = json_decode($body, true, 512);

            if ($json === null && json_last_error() !== JSON_ERROR_NONE) {
                throw new \RuntimeException('The response is not valid JSON (' . json_last_error_msg() . '). If it is meant to be plain text, the server should send it as text/plain.');
            }

            if (\is_array($json)) {
                return self::flattenJson($json);
            }

            return \is_string($json) ? $json : json_encode($json);
        }

        if (strpos($type, 'html') !== false || preg_match('/^\s*<(!doctype html|html)\b/i', $body)) {
            return TextHelper::htmlToText($body);
        }

        if (strpos($type, 'xml') !== false || strncmp($body, '<?xml', 5) === 0) {
            $xml = preg_replace('#<(/?)([a-z0-9:_-]+)[^>]*>#i', ' ', $body) ?? $body;

            return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        return $body; // text/plain, markdown, csv ... kept exactly as sent
    }

    /**
     * JSON -> text. Every leaf becomes a "path: value" line, so each line makes sense on its own
     * ("shop.services[0].name: Repair"); each element of a list of records is separated by a blank
     * line so the chunker keeps a record together.
     */
    protected static function flattenJson($data, string $prefix = '', int $depth = 0): string
    {
        if (!\is_array($data)) {
            return self::jsonScalar($data);
        }

        if ($depth > 30) {
            return $prefix . ': ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $isList = $data === [] || array_keys($data) === range(0, \count($data) - 1);
        $lines  = [];

        foreach ($data as $key => $value) {
            $label = $isList ? $prefix . '[' . $key . ']' : ($prefix === '' ? (string) $key : $prefix . '.' . $key);

            if (\is_array($value)) {
                if ($value === []) {
                    continue; // nothing to say
                }
                $block = self::flattenJson($value, $label, $depth + 1);
                if ($block !== '') {
                    $lines[] = $block;
                }
            } else {
                $lines[] = ($label === '' ? '' : $label . ': ') . self::jsonScalar($value);
            }
        }

        // Records (list items that are themselves objects/lists) are separated by a blank line.
        $recordList = $isList && $data !== [] && \is_array(reset($data));

        return implode($recordList ? "\n\n" : "\n", $lines);
    }

    protected static function jsonScalar($v): string
    {
        if ($v === true) {
            return 'true';
        }
        if ($v === false) {
            return 'false';
        }
        if ($v === null) {
            return 'null';
        }

        return (string) $v;
    }

    protected static function setStatus(int $kbId, string $status, ?string $error): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->update('#__aichatbot_kb')
            ->set('index_status = ' . $db->quote($status))
            ->set('error = ' . ($error !== null ? $db->quote($error) : 'NULL'))
            ->where('id = ' . (int) $kbId);
        $db->setQuery($query)->execute();
    }

    // ------------------------------------------------------------------ uploaded files

    protected static function uploadDirAbs(): string
    {
        return JPATH_ROOT . '/' . self::UPLOAD_DIR;
    }

    /**
     * Absolute path of a stored upload. Refuses anything that is not a real file inside the
     * uploads folder, so a tampered "source" value can never be used to read other site files.
     */
    protected static function storedPath(string $source): string
    {
        $source = trim(str_replace('\\', '/', $source));

        if ($source === '') {
            throw new \RuntimeException('No file has been uploaded for this item. Choose a file and save again.');
        }

        $dir  = realpath(self::uploadDirAbs());
        $path = realpath(JPATH_ROOT . '/' . ltrim($source, '/'));

        if ($dir === false || $path === false || strpos(str_replace('\\', '/', $path), str_replace('\\', '/', $dir) . '/') !== 0 || !is_file($path)) {
            if ($path !== false && is_file($path)) {
                throw new \RuntimeException('Refused: this item points to a file outside the uploads folder. Upload the document again.');
            }
            throw new \RuntimeException('The uploaded file is no longer on the server (' . basename($source) . '). Upload it again.');
        }

        return $path;
    }

    /** Deletes a stored upload (used when an item is deleted or its file replaced). Never touches anything outside the uploads folder. */
    public static function deleteStoredFile(string $source): void
    {
        try {
            $path = self::storedPath($source);
        } catch (\Throwable $e) {
            return;
        }

        @unlink($path);
    }

    protected static function uploadErrorMessage(int $code): string
    {
        switch ($code) {
            case UPLOAD_ERR_INI_SIZE:
                return 'The file is larger than this server allows (upload_max_filesize is ' . ini_get('upload_max_filesize') . '). Upload a smaller file or ask your host to raise the limit.';
            case UPLOAD_ERR_FORM_SIZE:
                return 'The file is larger than the form allows.';
            case UPLOAD_ERR_PARTIAL:
                return 'The file was only partly uploaded (the connection was interrupted). Please try again.';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'The server has no temporary folder for uploads (PHP upload_tmp_dir is missing). Ask your host.';
            case UPLOAD_ERR_CANT_WRITE:
                return 'The server could not write the uploaded file to disk. Check disk space and permissions.';
            case UPLOAD_ERR_EXTENSION:
                return 'A PHP extension stopped the upload. Ask your host.';
            default:
                return 'The upload failed (error code ' . $code . ').';
        }
    }

    /**
     * Validates the KB item's file upload and stores it in the (web-protected) uploads folder.
     *
     * @return string  relative path (from JPATH_ROOT) of the stored file, or '' when no file was chosen
     *
     * @throws \RuntimeException with a specific, human-readable reason when the file is rejected
     */
    public static function handleUpload(array $files): string
    {
        $name = (string) ($files['name']['upload_file'] ?? '');
        $err  = (int) ($files['error']['upload_file'] ?? UPLOAD_ERR_NO_FILE);

        if ($name === '' || $err === UPLOAD_ERR_NO_FILE) {
            return '';
        }

        if ($err !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(self::uploadErrorMessage($err));
        }

        $tmp = (string) ($files['tmp_name']['upload_file'] ?? '');

        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new \RuntimeException('The file was not received correctly. Please try again.');
        }

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (!\in_array($ext, ['pdf', 'docx', 'txt', 'md'], true)) {
            throw new \RuntimeException('Only PDF, DOCX, TXT or MD files can be uploaded' . ($ext !== '' ? ' (this file is .' . $ext . ')' : '') . '. Old Word .doc files must be saved as .docx first.');
        }

        $size = (int) filesize($tmp);

        if ($size > self::MAX_UPLOAD_BYTES) {
            throw new \RuntimeException('The file is ' . round($size / 1048576, 1) . ' MB; the limit is 20 MB.');
        }

        // The content must match the extension (stops e.g. a script renamed to .pdf).
        $fh   = @fopen($tmp, 'rb');
        $head = $fh ? (string) fread($fh, 4096) : '';
        if ($fh) {
            fclose($fh);
        }

        if ($ext === 'pdf' && strpos(substr($head, 0, 1024), '%PDF-') === false) {
            throw new \RuntimeException('This file is not a real PDF (it does not start like one). Export it as PDF again.');
        }

        if ($ext === 'docx' && strncmp($head, "PK\x03\x04", 4) !== 0) {
            throw new \RuntimeException('This file is not a real .docx document (an old .doc file renamed to .docx will not work). Open it in Word and save it as .docx.');
        }

        if ($ext === 'txt' || $ext === 'md') {
            // Text may contain NULs only when it is UTF-16 (about half of its bytes are NULs, or it has a BOM).
            $nul = substr_count($head, "\0");

            if ($nul > 0 && !preg_match('/^(\xFF\xFE|\xFE\xFF)/', $head) && $nul < \strlen($head) * 0.3) {
                throw new \RuntimeException('This does not look like a plain text file (it contains binary data).');
            }
        }

        $dir = self::uploadDirAbs();

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create the uploads folder (' . self::UPLOAD_DIR . '). Check the permissions of the media folder.');
        }

        self::protectUploadDir($dir);

        // Harmless stored name: letters/digits/_/- only (no dots, so "x.php.txt" can never act as a script).
        $base = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', pathinfo($name, PATHINFO_FILENAME)), '_');
        $base = $base === '' ? 'file' : substr($base, 0, 60);
        $dest = $dir . '/' . $base . '_' . substr(md5(uniqid('', true)), 0, 8) . '.' . $ext;

        if (!move_uploaded_file($tmp, $dest)) {
            throw new \RuntimeException('Could not save the uploaded file. Check that ' . self::UPLOAD_DIR . ' is writable by the web server.');
        }

        @chmod($dest, 0644);

        return self::UPLOAD_DIR . '/' . basename($dest);
    }

    /**
     * Uploaded documents are only ever read by PHP, so nobody should be able to download them
     * through the web server. (Apache 2.2/2.4 via .htaccess, IIS via web.config; on Nginx add a
     * "location ~ ^/media/com_aichatbot/uploads/ { deny all; }" rule.)
     */
    protected static function protectUploadDir(string $dir): void
    {
        $ht = $dir . '/.htaccess';
        $want = "# Uploaded knowledge-base files are read by PHP only - never served directly.\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
            . "Options -Indexes\n";

        if (!is_file($ht) || strpos((string) @file_get_contents($ht), 'Require all denied') === false) {
            @file_put_contents($ht, $want);
        }

        if (!is_file($dir . '/web.config')) {
            @file_put_contents($dir . '/web.config', '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>');
        }

        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '<!DOCTYPE html><title></title>');
        }
    }
}
