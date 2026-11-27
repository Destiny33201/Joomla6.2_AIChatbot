<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;

class DisplayController extends BaseController
{
    // The component has no public "pages" of its own - the chat widget talks
    // to ChatController::send() directly. This exists only so the component
    // resolves cleanly if index.php?option=com_aichatbot is ever hit directly.
    public function display($cachable = false, $urlparams = [])
    {
        $this->app->redirect('index.php');
    }
}
