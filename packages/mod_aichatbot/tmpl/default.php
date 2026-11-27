<?php
/**
 * @package     Mod_Aichatbot
 * @license     GNU General Public License version 2 or later
 *
 * @var \Joomla\Registry\Registry $params
 */

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

if (!ComponentHelper::isEnabled('com_aichatbot')) {
    return;
}

$cParams = ComponentHelper::getParams('com_aichatbot');

if (trim((string) $cParams->get('ai_api_key', '')) === '') {
    if (Factory::getApplication()->getIdentity()->authorise('core.admin')) {
        echo '<div class="alert alert-warning">AI Chatbot: no API key configured yet.</div>';
    }
    return;
}

$instanceId = 'AiChatbotModuleConfig' . (int) $module->id;
$height     = (int) $params->get('height', 520);

$config = [
    'ajaxUrl'        => Uri::root() . 'index.php?option=com_aichatbot&task=chat.send',
    'tokenName'      => Session::getFormToken(),
    'title'          => $params->get('title_override', '') ?: (string) $cParams->get('widget_title', 'Chat with us'),
    'welcome'        => (string) $cParams->get('widget_welcome', ''),
    'avatar'         => \Vendor\Component\Aichatbot\Administrator\Helper\WidgetHelper::avatarUrl($cParams->get('widget_avatar', '')),
    'color'          => (string) $cParams->get('widget_color', '#2563eb'),
    'position'       => 'inline',
    'showSources'    => (bool) $cParams->get('show_sources', 1),
    'quickQuestions' => \Vendor\Component\Aichatbot\Administrator\Helper\QuickQuestionsHelper::parse(
        $cParams->get('quick_questions', '')
    ),
];

$doc = Factory::getApplication()->getDocument();
$doc->getWebAssetManager()->registerAndUseStyle('aichatbot.widget', 'media/com_aichatbot/css/widget.css', ['version' => 'auto']);
$doc->getWebAssetManager()->registerAndUseScript('aichatbot.widget', 'media/com_aichatbot/js/widget.js', ['version' => 'auto'], ['defer' => true]);
?>
<script>window.<?php echo $instanceId; ?> = <?php echo json_encode($config); ?>;</script>
<div data-aichatbot-module="<?php echo $instanceId; ?>" style="height:<?php echo $height; ?>px"></div>
