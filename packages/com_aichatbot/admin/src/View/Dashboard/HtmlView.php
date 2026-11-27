<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\View\Dashboard;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

class HtmlView extends BaseHtmlView
{
    public $stats;
    public $params;

    public function display($tpl = null)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $this->params = ComponentHelper::getParams('com_aichatbot');

        $this->stats = (object) [
            'total_kb'     => (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from('#__aichatbot_kb'))->loadResult(),
            'ready_kb'     => (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from('#__aichatbot_kb')->where("index_status = 'ready'"))->loadResult(),
            'error_kb'     => (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from('#__aichatbot_kb')->where("index_status = 'error'"))->loadResult(),
            'total_chunks' => (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from('#__aichatbot_chunks'))->loadResult(),
            'conversations'=> (int) $db->setQuery($db->getQuery(true)->select('COUNT(DISTINCT conversation_id)')->from('#__aichatbot_chats'))->loadResult(),
            'messages_7d'  => (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from('#__aichatbot_chats')->where('created >= ' . $db->quote(Factory::getDate('-7 days')->toSql())))->loadResult(),
        ];

        $this->addToolbar();

        return parent::display($tpl);
    }

    protected function addToolbar()
    {
        ToolbarHelper::title(Factory::getApplication()->getLanguage()->_('COM_AICHATBOT'), 'robot aichatbot');
    }
}
