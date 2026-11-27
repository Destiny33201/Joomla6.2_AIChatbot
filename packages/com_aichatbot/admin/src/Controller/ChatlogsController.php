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

class ChatlogsController extends AdminController
{
    protected $text_prefix = 'COM_AICHATBOT_CHATLOG';

    public function getModel($name = 'Chatlogs', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    public function purge()
    {
        $this->checkToken();
        $this->assertCanDelete();

        $db = Factory::getContainer()->get('DatabaseDriver');
        $db->setQuery($db->getQuery(true)->delete('#__aichatbot_chats'))->execute();

        Factory::getApplication()->enqueueMessage(Text::_('COM_AICHATBOT_CHATLOGS_PURGED'), 'message');
        $this->setRedirect(Route::_('index.php?option=com_aichatbot&view=chatlogs', false));
    }

    public function delete()
    {
        $this->checkToken();
        $this->assertCanDelete();

        $ids = (array) $this->input->get('cid', [], 'array');
        $db  = Factory::getContainer()->get('DatabaseDriver');

        foreach ($ids as $conversationId) {
            $query = $db->getQuery(true)
                ->delete('#__aichatbot_chats')
                ->where('conversation_id = ' . $db->quote($conversationId));
            $db->setQuery($query)->execute();
        }

        Factory::getApplication()->enqueueMessage(Text::_('JGLOBAL_ITEMS_DELETED'), 'message');
        $this->setRedirect(Route::_('index.php?option=com_aichatbot&view=chatlogs', false));
    }

    /** Toolbar buttons are hidden without core.delete, but the URL can still be called directly. */
    protected function assertCanDelete(): void
    {
        if (!Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_aichatbot')) {
            throw new \Exception(Text::_('JERROR_CORE_DELETE_NOT_PERMITTED'), 403);
        }
    }
}
