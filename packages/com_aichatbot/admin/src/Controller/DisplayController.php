<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;

class DisplayController extends BaseController
{
    protected $default_view = 'dashboard';

    public function display($cachable = false, $urlparams = [])
    {
        return parent::display($cachable, $urlparams);
    }
}
