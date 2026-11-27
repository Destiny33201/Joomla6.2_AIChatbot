<?php
/**
 * @package     Mod_Aichatbot
 * @license     GNU General Public License version 2 or later
 *
 * Entry file. Without it Joomla's legacy module dispatcher (used because this module has
 * no namespaced Dispatcher class) finds nothing to run and the module renders as blank.
 *
 * @var \stdClass                  $module
 * @var \Joomla\Registry\Registry  $params
 */

defined('_JEXEC') or die;

use Joomla\CMS\Helper\ModuleHelper;

require ModuleHelper::getLayoutPath('mod_aichatbot', $params->get('layout', 'default'));
