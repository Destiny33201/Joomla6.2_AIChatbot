<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Session\Session;
use Vendor\Component\Aichatbot\Administrator\Helper\ChatHelper;
use Vendor\Component\Aichatbot\Administrator\Helper\RateLimitHelper;

class ChatController extends BaseController
{
    /**
     * POST index.php?option=com_aichatbot&task=chat.send
     * Public endpoint (guest access, no login required).
     */
    /**
     * Hands out the CSRF token for THIS visitor's session. The page itself may have come from a
     * page cache / CDN (so the token embedded in it can belong to someone else); this endpoint is
     * never cached and always answers for the current session.
     */
    public function token()
    {
        $app = Factory::getApplication();
        $app->input->set('format', 'json');
        self::jsonHeaders();

        echo json_encode(['success' => true, 'token' => Session::getFormToken()]);
        $app->close();
    }

    public function send()
    {
        $app = Factory::getApplication();
        $app->input->set('format', 'json');
        self::jsonHeaders();

        $lang     = $app->getLanguage();
        $response = ['success' => false, 'data' => null, 'message' => '', 'code' => ''];

        try {
            // CSRF. Checked by hand (instead of Session::checkToken) because checkToken() REDIRECTS to
            // the home page when the session has expired, and an AJAX caller needs JSON, not HTML.
            $tokenName = Session::getFormToken();
            $input     = $this->input;

            if ($input->post->get($tokenName, '', 'alnum') !== '1' && $input->get->get($tokenName, '', 'alnum') !== '1') {
                $response['code'] = 'invalid_token';
                throw new \InvalidArgumentException($lang->_('JINVALID_TOKEN'));
            }

            $message        = trim((string) $input->post->get('message', '', 'string'));
            $conversationId = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $input->post->get('conversation_id', '', 'string'));
            $historyRaw     = $input->post->get('history', '[]', 'raw');

            if ($conversationId === '') {
                $conversationId = bin2hex(random_bytes(16));
            }

            if ($message === '') {
                throw new \InvalidArgumentException($lang->_('COM_AICHATBOT_ERROR_EMPTY_MESSAGE'));
            }

            if (mb_strlen($message) > 4000) {
                throw new \InvalidArgumentException($lang->_('COM_AICHATBOT_ERROR_MESSAGE_TOO_LONG'));
            }

            $ip = $input->server->getString('REMOTE_ADDR', 'unknown');

            if (!RateLimitHelper::allow($ip)) {
                throw new \InvalidArgumentException($lang->_('COM_AICHATBOT_ERROR_RATE_LIMITED'));
            }

            $history = json_decode($historyRaw, true);
            $history = \is_array($history) ? \array_slice($history, -8) : [];
            $history = array_map(static function ($turn) {
                return [
                    'role'    => ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user',
                    'message' => mb_substr((string) ($turn['message'] ?? ''), 0, 4000),
                ];
            }, $history);

            $result = ChatHelper::reply($conversationId, $message, $history);

            if ($result['error']) {
                // Provider/DB details (URLs, key fragments, SQL) are for the administrator, never the visitor.
                self::logError((string) $result['error']);
                $response['message'] = $lang->_('COM_AICHATBOT_ERROR_GENERIC');
            } else {
                $response['success'] = true;
                $response['data']    = [
                    'answer'          => $result['answer'],
                    'sources'         => $result['sources'],
                    'conversation_id' => $conversationId,
                ];
            }
        } catch (\InvalidArgumentException $e) {
            // Deliberate, visitor-safe messages thrown above (empty message, rate limit, bad token...).
            $response['message'] = $e->getMessage();
        } catch (\Throwable $e) {
            // Anything unexpected (database error, provider crash...): log it, show a generic message.
            self::logError(get_class($e) . ': ' . $e->getMessage());
            $response['message'] = $lang->_('COM_AICHATBOT_ERROR_GENERIC');
        }

        echo json_encode($response);
        $app->close();
    }

    protected static function jsonHeaders(): void
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
        }
    }

    protected static function logError(string $message): void
    {
        try {
            Log::addLogger(['text_file' => 'com_aichatbot.log.php'], Log::ERROR, ['com_aichatbot']);
            Log::add($message, Log::ERROR, 'com_aichatbot');
        } catch (\Throwable $e) {
            // Logging must never break the chat response.
        }
    }
}
