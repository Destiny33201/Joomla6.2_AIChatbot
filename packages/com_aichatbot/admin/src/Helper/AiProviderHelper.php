<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\Registry\Registry;

/**
 * Thin client for any OpenAI-compatible /chat/completions and /embeddings API
 * (OpenAI, Azure OpenAI proxies, local LLM servers such as LM Studio / Ollama's
 * OpenAI-compatible endpoint, OpenRouter, etc). The admin configures the base
 * URL, API key and model names in Components > AI Chatbot > Settings.
 */
class AiProviderHelper
{
    /** @var Registry|null Values to use instead of the (cached) saved settings, e.g. for Test Connection. */
    protected static ?Registry $override = null;

    /**
     * Use these values (merged over the saved settings) for all calls in this request.
     * Needed because Joomla caches component params at bootstrap, so a settings
     * change saved earlier in the SAME request would otherwise be ignored.
     */
    public static function useParams(array $data): void
    {
        $merged = clone ComponentHelper::getParams('com_aichatbot');
        $merged->merge(new Registry($data));
        self::$override = $merged;
    }

    protected static function params(): Registry
    {
        return self::$override ?? ComponentHelper::getParams('com_aichatbot');
    }

    protected static function baseUrl(): string
    {
        return rtrim(self::params()->get('ai_base_url', 'https://api.openai.com/v1'), '/');
    }

    protected static function apiKey(): string
    {
        return (string) self::params()->get('ai_api_key', '');
    }

    /**
     * @param array $messages OpenAI-style [['role' => 'system'|'user'|'assistant', 'content' => '...'], ...]
     * @return array{content:string, error:?string}
     */
    public static function chat(array $messages): array
    {
        $params = self::params();
        $model  = $params->get('ai_chat_model', 'gpt-4o-mini');

        $payload = [
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => (float) $params->get('ai_temperature', 0.3),
            'max_tokens'  => (int) $params->get('ai_max_tokens', 800),
        ];

        [$status, $body, $err] = self::request('/chat/completions', $payload);

        if ($err) {
            return ['content' => '', 'error' => $err];
        }

        $decoded = json_decode($body, true);

        if ($status >= 400 || !isset($decoded['choices'][0]['message']['content'])) {
            return ['content' => '', 'error' => self::describeError($decoded, $body, $status, '/chat/completions')];
        }

        return ['content' => trim($decoded['choices'][0]['message']['content']), 'error' => null];
    }

    /**
     * @param string[] $texts
     * @return array{vectors:array<int,array<float>>, error:?string}
     */
    public static function embed(array $texts): array
    {
        if (empty($texts)) {
            return ['vectors' => [], 'error' => null];
        }

        $params = self::params();
        $model  = $params->get('ai_embedding_model', 'text-embedding-3-small');

        $payload = [
            'model' => $model,
            'input' => array_values($texts),
        ];

        [$status, $body, $err] = self::request('/embeddings', $payload);

        if ($err) {
            return ['vectors' => [], 'error' => $err];
        }

        $decoded = json_decode($body, true);

        if ($status >= 400 || !isset($decoded['data']) || !\is_array($decoded['data'])) {
            return ['vectors' => [], 'error' => self::describeError($decoded, $body, $status, '/embeddings')];
        }

        // Preserve input order using the "index" field the API returns.
        $vectors = [];
        foreach ($decoded['data'] as $row) {
            $vectors[$row['index'] ?? \count($vectors)] = $row['embedding'];
        }
        ksort($vectors);

        return ['vectors' => array_values($vectors), 'error' => null];
    }

    /**
     * Builds a readable error including the exact URL called and the provider's own message.
     * Handles both {"error":{"message":..}} and Gemini's [{"error":{..}}] shapes.
     */
    protected static function describeError($decoded, string $body, int $status, string $path): string
    {
        $providerMsg = null;

        if (\is_array($decoded)) {
            $providerMsg = $decoded['error']['message']
                ?? $decoded[0]['error']['message']
                ?? null;
        }

        if ($providerMsg === null) {
            $providerMsg = trim(mb_substr(strip_tags($body), 0, 200));
        }

        return 'HTTP ' . $status . ' from ' . self::baseUrl() . $path
            . ($providerMsg !== '' ? ' - ' . $providerMsg : '');
    }

    /**
     * @return array{0:int,1:string,2:?string} [http status, raw body, error message or null]
     */
    protected static function request(string $path, array $payload): array
    {
        $url = self::baseUrl() . $path;
        $key = self::apiKey();

        if ($key === '') {
            return [0, '', 'No AI API key configured. Set one in Components > AI Chatbot > Settings.'];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $key,
            ],
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);

        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return [0, '', 'Connection to AI provider failed: ' . $curlErr];
        }

        return [$status, $body, null];
    }
}
