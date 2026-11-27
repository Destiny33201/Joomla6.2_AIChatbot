<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\View\Knowledgebases;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

class HtmlView extends BaseHtmlView
{
    protected $items;
    protected $pagination;
    protected $state;
    protected $filterForm;
    protected $activeFilters;

    public function display($tpl = null)
    {
        $this->items         = $this->get('Items');
        $this->pagination     = $this->get('Pagination');
        $this->state          = $this->get('State');
        $this->filterForm     = $this->get('FilterForm');
        $this->activeFilters  = $this->get('ActiveFilters');

        $this->addToolbar();

        return parent::display($tpl);
    }

    protected function addToolbar()
    {
        ToolbarHelper::title(Factory::getApplication()->getLanguage()->_('COM_AICHATBOT_MENU_KB'), 'robot aichatbot');

        if (Factory::getApplication()->getIdentity()->authorise('core.create', 'com_aichatbot')) {
            ToolbarHelper::addNew('knowledgebase.add');
        }
        if (Factory::getApplication()->getIdentity()->authorise('core.edit.state', 'com_aichatbot')) {
            ToolbarHelper::publish('knowledgebases.publish', 'JTOOLBAR_PUBLISH', true);
            ToolbarHelper::unpublish('knowledgebases.unpublish', 'JTOOLBAR_UNPUBLISH', true);
            ToolbarHelper::custom('knowledgebases.reindex', 'refresh', '', 'COM_AICHATBOT_TOOLBAR_REINDEX', true);
        }
        if (Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_aichatbot')) {
            ToolbarHelper::deleteList('COM_AICHATBOT_CONFIRM_DELETE', 'knowledgebases.delete');
        }
    }
}
