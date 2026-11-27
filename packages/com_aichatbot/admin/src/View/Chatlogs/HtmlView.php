<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\View\Chatlogs;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

class HtmlView extends BaseHtmlView
{
    public $conversations;
    public $state;

    public function display($tpl = null)
    {
        /** @var \Vendor\Component\Aichatbot\Administrator\Model\ChatlogsModel $model */
        $model = $this->getModel();

        // Apply the "Keep Chat Logs For (days)" setting so expired chats never show up here.
        try {
            \Vendor\Component\Aichatbot\Administrator\Helper\ChatHelper::purgeOld();
        } catch (\Throwable $e) {
            // Never let housekeeping stop the page from loading.
        }

        $this->state         = $model->getState();
        $this->conversations = $model->getConversations();

        $this->addToolbar();

        return parent::display($tpl);
    }

    protected function addToolbar()
    {
        ToolbarHelper::title(Factory::getApplication()->getLanguage()->_('COM_AICHATBOT_MENU_CHATLOGS'), 'comments');

        if (Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_aichatbot')) {
            ToolbarHelper::deleteList('COM_AICHATBOT_CONFIRM_DELETE', 'chatlogs.delete');
            ToolbarHelper::custom('chatlogs.purge', 'trash', '', 'COM_AICHATBOT_PURGE_ALL', false);
        }
    }
}
