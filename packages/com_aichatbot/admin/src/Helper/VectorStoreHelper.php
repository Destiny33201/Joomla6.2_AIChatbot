<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;

/**
 * Two interchangeable storage/retrieval backends, chosen by the admin in
 * Settings > Storage:
 *  - "mysql"  : embeddings are stored as JSON in #__aichatbot_chunks and
 *               similarity search is a PHP-side cosine-similarity scan.
 *               Zero extra services required; fine up to a few thousand chunks.
 *  - "vector" : embeddings are pushed to an external vector database
 *               (Pinecone or Qdrant REST API) and retrieval is delegated to it.
 */
class VectorStoreHelper
{
    protected static function params()
    {
        return ComponentHelper::getParams('com_aichatbot');
    }

    public static function mode(): string
    {
        return self::params()->get('storage_mode', 'mysql');
    }

    /**
     * Store one chunk's embedding for a KB item.
     */
    public static function upsertChunk(int $kbId, int $chunkIndex, string $text, array $embedding): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $vectorId = null;

        if (self::mode() === 'vector') {
            $vectorId = 'kb' . $kbId . '_c' . $chunkIndex;
            self::pushToVectorDb($vectorId, $embedding, [
                'kb_id' => $kbId,
                'chunk_index' => $chunkIndex,
                'text' => mb_substr($text, 0, 2000),
            ]);
        }

        $row = (object) [
            'kb_id'        => $kbId,
            'chunk_index'  => $chunkIndex,
            'chunk_text'   => $text,
            'embedding'    => self::mode() === 'mysql' ? json_encode($embedding) : null,
            'vector_id'    => $vectorId,
            'token_count'  => (int) ceil(mb_strlen($text) / 4),
            'created'      => Factory::getDate()->toSql(),
        ];

        $db->insertObject('#__aichatbot_chunks', $row);
    }

    public static function deleteForKb(int $kbId): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        if (self::mode() === 'vector') {
            $query = $db->getQuery(true)
                ->select('vector_id')
                ->from('#__aichatbot_chunks')
                ->where('kb_id = ' . (int) $kbId);
            $ids = $db->setQuery($query)->loadColumn();
            if ($ids) {
                self::deleteFromVectorDb($ids);
            }
        }

        $query = $db->getQuery(true)->delete('#__aichatbot_chunks')->where('kb_id = ' . (int) $kbId);
        $db->setQuery($query)->execute();
    }

    /**
     * @return array<int, array{text:string, kb_id:int, score:float}>
     */
    public static function search(array $queryEmbedding, int $topK = 5): array
    {
        if (self::mode() === 'vector') {
            return self::searchVectorDb($queryEmbedding, $topK);
        }

        return self::searchMysql($queryEmbedding, $topK);
    }

    protected static function searchMysql(array $queryEmbedding, int $topK): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->getQuery(true)
            ->select(['c.chunk_text', 'c.embedding', 'c.kb_id'])
            ->from('#__aichatbot_chunks AS c')
            ->innerJoin('#__aichatbot_kb AS k ON k.id = c.kb_id')
            ->where('k.status = 1');
        $rows = $db->setQuery($query)->loadObjectList();

        $scored = [];
        foreach ($rows as $row) {
            $vec = json_decode((string) $row->embedding, true);
            if (!\is_array($vec)) {
                continue;
            }
            $scored[] = [
                'text'  => $row->chunk_text,
                'kb_id' => (int) $row->kb_id,
                'score' => self::cosineSimilarity($queryEmbedding, $vec),
            ];
        }

        usort($scored, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return \array_slice($scored, 0, $topK);
    }

    protected static function cosineSimilarity(array $a, array $b): float
    {
        $dot = 0.0;
        $magA = 0.0;
        $magB = 0.0;
        $len = min(\count($a), \count($b));

        for ($i = 0; $i < $len; $i++) {
            $dot  += $a[$i] * $b[$i];
            $magA += $a[$i] * $a[$i];
            $magB += $b[$i] * $b[$i];
        }

        if ($magA <= 0 || $magB <= 0) {
            return 0.0;
        }

        return $dot / (sqrt($magA) * sqrt($magB));
    }

    protected static function pushToVectorDb(string $id, array $embedding, array $metadata): void
    {
        $params   = self::params();
        $provider = $params->get('vector_provider', 'pinecone');

        if ($provider === 'qdrant') {
            self::qdrantRequest('PUT', '/points', [
                'points' => [[
                    'id'      => crc32($id),
                    'vector'  => $embedding,
                    'payload' => $metadata + ['ext_id' => $id],
                ]],
            ]);
        } else {
            self::pineconeRequest('/vectors/upsert', [
                'vectors'   => [[
                    'id'       => $id,
                    'values'   => $embedding,
                    'metadata' => $metadata,
                ]],
                'namespace' => $params->get('vector_namespace', 'default'),
            ]);
        }
    }

    protected static function deleteFromVectorDb(array $ids): void
    {
        $params   = self::params();
        $provider = $params->get('vector_provider', 'pinecone');

        if ($provider === 'qdrant') {
            $qdrantIds = array_map(static fn ($id) => crc32($id), $ids);
            self::qdrantRequest('POST', '/points/delete', ['points' => $qdrantIds]);
        } else {
            self::pineconeRequest('/vectors/delete', [
                'ids'       => array_values($ids),
                'namespace' => $params->get('vector_namespace', 'default'),
            ]);
        }
    }

    protected static function searchVectorDb(array $queryEmbedding, int $topK): array
    {
        $params   = self::params();
        $provider = $params->get('vector_provider', 'pinecone');

        if ($provider === 'qdrant') {
            $res = self::qdrantRequest('POST', '/points/search', [
                'vector'       => $queryEmbedding,
                'limit'        => $topK,
                'with_payload' => true,
            ]);
            $out = [];
            foreach ($res['result'] ?? [] as $r) {
                $out[] = [
                    'text'  => $r['payload']['text'] ?? '',
                    'kb_id' => (int) ($r['payload']['kb_id'] ?? 0),
                    'score' => (float) ($r['score'] ?? 0),
                ];
            }
            return $out;
        }

        $res = self::pineconeRequest('/query', [
            'vector'          => $queryEmbedding,
            'topK'             => $topK,
            'includeMetadata' => true,
            'namespace'       => $params->get('vector_namespace', 'default'),
        ]);
        $out = [];
        foreach ($res['matches'] ?? [] as $m) {
            $out[] = [
                'text'  => $m['metadata']['text'] ?? '',
                'kb_id' => (int) ($m['metadata']['kb_id'] ?? 0),
                'score' => (float) ($m['score'] ?? 0),
            ];
        }
        return $out;
    }

    protected static function pineconeRequest(string $path, array $payload): array
    {
        $params = self::params();
        return self::httpJson(
            rtrim($params->get('vector_endpoint', ''), '/') . $path,
            $payload,
            ['Api-Key: ' . $params->get('vector_api_key', '')]
        );
    }

    protected static function qdrantRequest(string $method, string $path, array $payload): array
    {
        $params = self::params();
        return self::httpJson(
            rtrim($params->get('vector_endpoint', ''), '/') . $path,
            $payload,
            ['api-key: ' . $params->get('vector_api_key', '')],
            $method
        );
    }

    protected static function httpJson(string $url, array $payload, array $headers, string $method = 'POST'): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $body   = curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        // A failed call must surface. Swallowing it used to mark items "ready" although nothing had
        // been stored, and made search silently return nothing.
        if ($errno !== 0) {
            throw new \RuntimeException('Could not reach the vector database: ' . ($error !== '' ? $error : 'connection error ' . $errno));
        }

        if ($status >= 400) {
            $detail = HttpHelper::snippet((string) $body);
            throw new \RuntimeException('The vector database returned HTTP ' . $status . ($detail !== '' ? ' - ' . $detail : '') . '. Check the endpoint, API key and index/collection name.');
        }

        $decoded = json_decode((string) $body, true);
        return \is_array($decoded) ? $decoded : [];
    }
}
