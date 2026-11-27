<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\View\Settings;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

class HtmlView extends BaseHtmlView
{
    public $form;

    public function display($tpl = null)
    {
        // The settings screen contains the AI provider and vector-database credentials.
        if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_aichatbot')) {
            throw new \Exception(Factory::getApplication()->getLanguage()->_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $this->form = $this->getModel()->getForm();

        $this->addToolbar();

        return parent::display($tpl);
    }

    protected function addToolbar()
    {
        ToolbarHelper::title(Factory::getApplication()->getLanguage()->_('COM_AICHATBOT_MENU_SETTINGS'), 'cog');
        ToolbarHelper::apply('settings.save');
    }
}
