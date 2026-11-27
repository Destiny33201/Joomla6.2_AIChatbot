<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\View\Knowledgebase;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

class HtmlView extends BaseHtmlView
{
    protected $item;
    protected $form;

    public function display($tpl = null)
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');

        $this->addToolbar();

        return parent::display($tpl);
    }

    protected function addToolbar()
    {
        $isNew = empty($this->item->id);
        ToolbarHelper::title(Factory::getApplication()->getLanguage()->_($isNew ? 'COM_AICHATBOT_KB_NEW' : 'COM_AICHATBOT_KB_EDIT'), 'robot aichatbot');
        ToolbarHelper::apply('knowledgebase.apply');
        ToolbarHelper::save('knowledgebase.save');
        ToolbarHelper::save2new('knowledgebase.save2new');
        ToolbarHelper::cancel('knowledgebase.cancel', $isNew ? 'JTOOLBAR_CANCEL' : 'JTOOLBAR_CLOSE');
    }
}
