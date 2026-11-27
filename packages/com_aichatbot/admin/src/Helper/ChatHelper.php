<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;

class ChatHelper
{
    /**
     * @param array<int,array{role:string,message:string}> $history previous turns (most recent last)
     * @return array{answer:string, sources:string[], error:?string}
     */
    public static function reply(string $conversationId, string $userMessage, array $history): array
    {
        $params = ComponentHelper::getParams('com_aichatbot');

        // The admin's short description of the business. Visitors rarely name it
        // ("What services do you offer?"), so we add it to the search query and tell
        // the AI that every question is implicitly about this business.
        $businessContext = trim((string) $params->get('business_context', ''));

        $retrievalQuery = self::buildRetrievalQuery($userMessage, $businessContext);

        // 1. Embed the (context-enriched) question and retrieve the most relevant chunks.
        $embedResult = AiProviderHelper::embed([$retrievalQuery]);
        $contextText = '';
        $sourceKbIds = [];
        $foundRelevantContent = false;

        if (!$embedResult['error'] && !empty($embedResult['vectors'][0])) {
            $topK    = (int) $params->get('top_k', 5);
            try {
                $matches = VectorStoreHelper::search($embedResult['vectors'][0], $topK);
            } catch (\Throwable $e) {
                // Do not quietly answer without the knowledge base when it is unreachable.
                return ['answer' => '', 'sources' => [], 'error' => 'Knowledge base search failed: ' . $e->getMessage()];
            }

            // Drop weak matches: anything at/below zero, or below the admin's
            // "Minimum Match Score" (0 = no extra filtering).
            $matches = self::filterMatches($matches, self::minScore($params));

            $parts = [];
            foreach ($matches as $m) {
                $parts[]       = $m['text'];
                $sourceKbIds[] = $m['kb_id'];
            }
            $contextText          = implode("\n---\n", $parts);
            $foundRelevantContent = $contextText !== '';
        }

        // 1b. "Restrict Answers To Knowledge Base Only": if the embedding step ran
        // successfully but genuinely found nothing relevant, skip the AI call
        // entirely and return the configured fallback reply. (If embedding itself
        // failed - a misconfiguration, not "the visitor asked something unrelated" -
        // we fall through to the normal AI call below instead of masking the error.)
        if (!$embedResult['error'] && !$foundRelevantContent && (bool) $params->get('strict_kb_mode', 0)) {
            $fallback = (string) $params->get(
                'fallback_reply',
                "I'm sorry, I don't have information about that yet. Feel free to ask something else, or contact us directly for further help."
            );

            if ((bool) $params->get('log_chats', 1)) {
                self::logTurn($conversationId, $userMessage, $fallback);
            }

            return ['answer' => $fallback, 'sources' => [], 'error' => null];
        }

        // 2. Build the messages array: system prompt (+ retrieved context), history, new question.
        $systemPrompt = (string) $params->get(
            'ai_system_prompt',
            'You are a helpful assistant for this website. Answer using the provided knowledge base context when relevant.'
        );

        if ($businessContext !== '') {
            $systemPrompt .= "\n\nAbout the business you represent: " . $businessContext
                . "\nVisitors are chatting on this business's website, so assume every question is about this "
                . "business unless they clearly say otherwise. When they say things like \"the services\", "
                . "\"your prices\" or \"the company\", they mean this business - they do not need to name it.";
        }

        if ($contextText !== '') {
            $systemPrompt .= "\n\nRelevant knowledge base context:\n" . mb_substr($contextText, 0, 12000);
        } else {
            // No relevant KB content for this question (and strict mode is off,
            // otherwise we'd have returned above) - guide the AI to use the
            // admin's configured fallback wording instead of inventing an answer.
            $fallback = (string) $params->get('fallback_reply', '');
            if ($fallback !== '') {
                $systemPrompt .= "\n\nNo relevant knowledge base context was found for this question. "
                    . "If you don't already know the answer from general knowledge, respond with something "
                    . "close to this fallback message instead of guessing: \"" . $fallback . '"';
            }
        }

        $messages = [['role' => 'system', 'content' => $systemPrompt]];

        foreach (\array_slice($history, -8) as $turn) {
            $role = $turn['role'] === 'assistant' ? 'assistant' : 'user';
            $messages[] = ['role' => $role, 'content' => (string) $turn['message']];
        }

        $messages[] = ['role' => 'user', 'content' => $userMessage];

        // 3. Ask the AI provider.
        $result = AiProviderHelper::chat($messages);

        if ($result['error']) {
            return ['answer' => '', 'sources' => [], 'error' => $result['error']];
        }

        // 4. Resolve friendly titles for cited sources.
        $sources = [];
        if ((bool) $params->get('show_sources', 1) && !empty($sourceKbIds)) {
            $db    = Factory::getContainer()->get('DatabaseDriver');
            $ids   = array_values(array_unique(array_filter($sourceKbIds)));
            if ($ids) {
                $query = $db->getQuery(true)
                    ->select(['id', 'title', 'type', 'source'])
                    ->from('#__aichatbot_kb')
                    ->whereIn('id', $ids);
                foreach ($db->setQuery($query)->loadObjectList() as $row) {
                    $sources[] = $row->title;
                }
            }
        }

        // 5. Persist the conversation turn if logging is enabled.
        if ((bool) $params->get('log_chats', 1)) {
            self::logTurn($conversationId, $userMessage, $result['content']);
        }

        return ['answer' => $result['content'], 'sources' => array_unique($sources), 'error' => null];
    }

    protected static function log(string $conversationId, string $role, string $message): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        // insertObject() takes its argument by reference, so it must be a variable.
        $row = (object) [
            'conversation_id' => $conversationId,
            'role'            => $role,
            'message'         => $message,
            'ip'              => md5(Factory::getApplication()->input->server->getString('REMOTE_ADDR', '')),
            'created'         => Factory::getDate()->toSql(),
        ];
        $db->insertObject('#__aichatbot_chats', $row);
    }

    /** Logs one question/answer pair, then occasionally tidies up old data. */
    protected static function logTurn(string $conversationId, string $userMessage, string $answer): void
    {
        self::log($conversationId, 'user', $userMessage);
        self::log($conversationId, 'assistant', $answer);

        // No scheduler is needed: about 1 chat in 50 runs the cleanup. It is a cheap,
        // indexed DELETE, and a failure here must never break the visitor's chat.
        try {
            if (random_int(1, 50) === 1) {
                self::purgeOld();
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /**
     * Deletes chat logs older than Settings > Keep Chat Logs For (0 = keep forever)
     * and stale rate-limit counters. Runs as visitors chat and whenever the admin
     * opens Chat Logs.
     */
    public static function purgeOld(): void
    {
        $params = ComponentHelper::getParams('com_aichatbot');
        $days   = (int) $params->get('chat_history_days', 30);
        $db     = Factory::getContainer()->get('DatabaseDriver');

        if ($days > 0) {
            $cut = Factory::getDate('-' . $days . ' days')->toSql();
            $db->setQuery(
                $db->getQuery(true)->delete('#__aichatbot_chats')->where('created < ' . $db->quote($cut))
            )->execute();
        }

        // Rate-limit windows last seconds or minutes, so counters older than a day
        // are meaningless. Without this the table gains one row per distinct visitor forever.
        $old = Factory::getDate('-1 day')->toSql();
        $db->setQuery(
            $db->getQuery(true)->delete('#__aichatbot_rate_limit')->where('window_start < ' . $db->quote($old))
        )->execute();
    }

    /** The text that is embedded and searched: the question, plus the business description if set. */
    public static function buildRetrievalQuery(string $message, string $businessContext): string
    {
        $businessContext = trim($businessContext);

        if ($businessContext === '') {
            return $message;
        }

        return mb_substr($businessContext, 0, 200) . '. Question: ' . $message;
    }

    /** Settings > Minimum Match Score, clamped to 0..1. */
    public static function minScore($params): float
    {
        return max(0.0, min(1.0, (float) $params->get('min_match_score', 0)));
    }

    /**
     * Keeps only matches that are positive AND at least $minScore.
     *
     * @param  array<int, array{text:string, kb_id:int, score:float}>  $matches
     * @return array<int, array{text:string, kb_id:int, score:float}>
     */
    public static function filterMatches(array $matches, float $minScore): array
    {
        $kept = [];

        foreach ($matches as $m) {
            $score = (float) ($m['score'] ?? 0);

            if ($score <= 0 || $score < $minScore) {
                continue;
            }

            $kept[] = $m;
        }

        return $kept;
    }

    /**
     * Runs the real search for a question and returns the top matches WITH their
     * scores, unfiltered - used by Settings > "Check what the chatbot would find"
     * so the admin can choose a sensible Minimum Match Score.
     *
     * @return array<int, array{score:float, title:string, snippet:string}>
     */
    public static function previewMatches(string $question, string $businessContext, int $limit = 8): array
    {
        $embed = AiProviderHelper::embed([self::buildRetrievalQuery($question, $businessContext)]);

        if ($embed['error']) {
            throw new \RuntimeException('Embedding failed: ' . $embed['error']);
        }

        if (empty($embed['vectors'][0])) {
            throw new \RuntimeException('The AI provider returned no embedding for this question.');
        }

        $matches = VectorStoreHelper::search($embed['vectors'][0], $limit);

        $titles = [];
        $ids    = array_values(array_unique(array_filter(array_map(static fn ($m) => (int) $m['kb_id'], $matches))));

        if ($ids) {
            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)->select(['id', 'title'])->from('#__aichatbot_kb')->whereIn('id', $ids);

            foreach ($db->setQuery($query)->loadObjectList() as $row) {
                $titles[(int) $row->id] = (string) $row->title;
            }
        }

        $out = [];

        foreach ($matches as $m) {
            $out[] = [
                'score'   => round((float) $m['score'], 4),
                'title'   => $titles[(int) $m['kb_id']] ?? ('#' . (int) $m['kb_id']),
                'snippet' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $m['text'])), 0, 180),
            ];
        }

        return $out;
    }
}
