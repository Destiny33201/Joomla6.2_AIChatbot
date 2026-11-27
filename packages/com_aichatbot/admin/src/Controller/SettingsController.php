<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

class SettingsController extends BaseController
{
    public function save()
    {
        $this->checkToken();

        if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_aichatbot')) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $data = $this->input->post->get('jform', [], 'array');

        /** @var \Vendor\Component\Aichatbot\Administrator\Model\SettingsModel $model */
        $model = $this->getModel('Settings', 'Administrator', []);

        if ($model->save($data)) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_AICHATBOT_SETTINGS_SAVED'), 'message');
        } else {
            Factory::getApplication()->enqueueMessage($model->getError() ?: Text::_('JERROR_AN_ERROR_HAS_OCCURRED'), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_aichatbot&view=settings', false));
    }

    /**
     * Sends a tiny test request to the configured AI provider so the admin can
     * verify the API key/base URL/model without leaving the settings page.
     *
     * Output-buffered and wrapped in try/catch so this endpoint ALWAYS returns
     * clean JSON to the fetch() call in the Settings template - never an HTML
     * redirect (e.g. from an expired CSRF token) or a stray PHP notice that
     * would otherwise break JSON.parse() on the client.
     */
    public function test()
    {
        Factory::getApplication()->input->set('format', 'json');

        ob_start();

        $response = ['success' => false, 'message' => ''];

        try {
            if (!Session::checkToken('post')) {
                throw new \RuntimeException(Text::_('JINVALID_TOKEN_NOTICE'));
            }

            if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_aichatbot')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }

            $data = $this->input->post->get('jform', [], 'array');

            /** @var \Vendor\Component\Aichatbot\Administrator\Model\SettingsModel $model */
            $model = $this->getModel('Settings', 'Administrator', []);

            // Testing must NEVER write anything: the admin may be trying out values they have not
            // decided to keep (a wrong key would otherwise replace a working one and break the chat).
            $data = $model->fillSecrets($data);

            // Use the values currently in the form (not saved), so a test never changes settings.
            \Vendor\Component\Aichatbot\Administrator\Helper\AiProviderHelper::useParams($data);

            $result = \Vendor\Component\Aichatbot\Administrator\Helper\AiProviderHelper::chat([
                ['role' => 'user', 'content' => 'Reply with the single word: OK'],
            ]);

            if ($result['error']) {
                throw new \RuntimeException($result['error']);
            }

            $response['success'] = true;
            $response['message'] = $result['content'];
        } catch (\Throwable $e) {
            $response['message'] = $e->getMessage();
        }

        // Discard any warnings/notices/HTML that leaked out above - only the
        // JSON we build ourselves should ever reach the browser.
        ob_end_clean();

        echo json_encode($response);
        Factory::getApplication()->close();
    }

    /**
     * "Check what the chatbot would find": runs the real knowledge-base search for a
     * typed question and returns the top matches with their scores. Same
     * always-clean-JSON pattern as test().
     */
    public function testsearch()
    {
        Factory::getApplication()->input->set('format', 'json');

        ob_start();

        $response = ['success' => false, 'message' => '', 'matches' => []];

        try {
            if (!Session::checkToken('post')) {
                throw new \RuntimeException(Text::_('JINVALID_TOKEN_NOTICE'));
            }

            if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_aichatbot')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }

            $data     = $this->getModel('Settings', 'Administrator', [])->fillSecrets($this->input->post->get('jform', [], 'array'));
            $question = trim((string) $this->input->post->get('question', '', 'string'));

            if ($question === '') {
                throw new \RuntimeException(Text::_('COM_AICHATBOT_SEARCHCHECK_ERR_EMPTY'));
            }

            // Use the values currently in the form (provider, model, business description).
            \Vendor\Component\Aichatbot\Administrator\Helper\AiProviderHelper::useParams($data);

            $response['matches'] = \Vendor\Component\Aichatbot\Administrator\Helper\ChatHelper::previewMatches(
                $question,
                (string) ($data['business_context'] ?? '')
            );
            $response['success'] = true;
        } catch (\Throwable $e) {
            $response['message'] = $e->getMessage();
        }

        ob_end_clean();

        echo json_encode($response);
        Factory::getApplication()->close();
    }
}
