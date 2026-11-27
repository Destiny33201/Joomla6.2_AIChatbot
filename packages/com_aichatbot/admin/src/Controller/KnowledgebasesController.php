<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Router\Route;

class KnowledgebasesController extends AdminController
{
    protected $text_prefix = 'COM_AICHATBOT_KNOWLEDGEBASE';

    public function getModel($name = 'Knowledgebase', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Re-run ingestion for one or more selected KB items.
     */
    public function reindex()
    {
        $this->checkToken();

        // Reindexing re-fetches content and spends AI-provider credit, so it needs edit rights.
        if (!Factory::getApplication()->getIdentity()->authorise('core.edit', 'com_aichatbot')) {
            throw new \Exception(Text::_('JERROR_CORE_EDIT_NOT_PERMITTED'), 403);
        }

        $ids = (array) $this->input->get('cid', [], 'array');
        $ids = array_unique(array_filter(array_map('intval', $ids)));

        /** @var \Vendor\Component\Aichatbot\Administrator\Model\KnowledgebaseModel $model */
        $model = $this->getModel('Knowledgebase', 'Administrator', []);

        $ok = 0;
        $fail = 0;
        $firstError = '';
        foreach ($ids as $id) {
            if ($model->reindex($id)) {
                $ok++;
            } else {
                $fail++;
                if ($firstError === '') {
                    $firstError = (string) $model->getError();
                }
            }
        }

        $app = Factory::getApplication();

        foreach ($model->getNotes() as $note) {
            $app->enqueueMessage(htmlspecialchars($note, ENT_QUOTES, 'UTF-8'), 'notice');
        }

        if ($fail) {
            $msg = Text::sprintf('COM_AICHATBOT_REINDEX_PARTIAL', $ok, $fail);
            if ($firstError !== '') {
                $msg .= ' ' . htmlspecialchars($firstError, ENT_QUOTES, 'UTF-8');
            }
            $app->enqueueMessage($msg, 'warning');
        } else {
            $app->enqueueMessage(Text::sprintf('COM_AICHATBOT_REINDEX_DONE', $ok), 'message');
        }

        $this->setRedirect(Route::_('index.php?option=com_aichatbot&view=knowledgebases', false));
    }
}
