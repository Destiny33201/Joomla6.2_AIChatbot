<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Router\Route;

class KnowledgebaseController extends FormController
{
    protected $text_prefix = 'COM_AICHATBOT_KNOWLEDGEBASE';

    /**
     * When an upload is bigger than PHP's post_max_size, PHP silently drops the WHOLE request, and
     * Joomla then reports a baffling "invalid security token". Detect that and explain it.
     */
    public function save($key = null, $urlVar = null)
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && empty($_POST) && empty($_FILES)) {
            Factory::getApplication()->enqueueMessage(
                'The file is larger than this server accepts (post_max_size is ' . ini_get('post_max_size') . ', upload_max_filesize is ' . ini_get('upload_max_filesize')
                . '). Upload a smaller file, or ask your host to raise both limits.',
                'error'
            );
            $this->setRedirect(Route::_('index.php?option=com_aichatbot&view=knowledgebases', false));

            return false;
        }

        return parent::save($key, $urlVar);
    }

    public function getModel($name = 'Knowledgebase', $prefix = 'Administrator', $config = ['ignore_request' => false])
    {
        return parent::getModel($name, $prefix, $config);
    }
}
