<?php
/**
 * @package     Plg_System_Aichatbot
 * @license     GNU General Public License version 2 or later
 *
 * Deliberately written as a classic (non-namespaced) Joomla plugin, the same
 * format used since Joomla 1.5/3. This system plugin runs on every single
 * front-end page load, so it avoids Joomla 4/5's PSR-4 namespace/service-
 * provider machinery entirely (no services/provider.php, no <namespace> in
 * the manifest) - there is nothing here that depends on the
 * administrator/cache/autoload_psr4.php cache being correctly built.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

class PlgSystemAichatbot extends CMSPlugin
{
    public function onAfterRender()
    {
        $app = Factory::getApplication();

        if (!$app->isClient('site') || $app->getDocument()->getType() !== 'html') {
            return;
        }

        if (!ComponentHelper::isEnabled('com_aichatbot')) {
            return;
        }

        $params = ComponentHelper::getParams('com_aichatbot');

        if (!(bool) $params->get('widget_enabled', 1)) {
            return;
        }

        if (trim((string) $params->get('ai_api_key', '')) === '') {
            // Nothing configured yet - stay silent on the front end rather than
            // showing a broken widget to visitors.
            return;
        }

        $config = [
            'ajaxUrl'        => Uri::root() . 'index.php?option=com_aichatbot&task=chat.send',
            'tokenName'      => Session::getFormToken(),
            'title'          => (string) $params->get('widget_title', 'Chat with us'),
            'welcome'        => (string) $params->get('widget_welcome', ''),
            'avatar'         => \Vendor\Component\Aichatbot\Administrator\Helper\WidgetHelper::avatarUrl($params->get('widget_avatar', '')),
            'color'          => (string) $params->get('widget_color', '#2563eb'),
            'position'       => (string) $params->get('widget_position', 'bottom-right'),
            'showSources'    => (bool) $params->get('show_sources', 1),
            'quickQuestions' => \Vendor\Component\Aichatbot\Administrator\Helper\QuickQuestionsHelper::parse(
                $params->get('quick_questions', '')
            ),
        ];

        // Version the assets by file timestamp so an update is never masked by a cached copy.
        $mediaVersion = (string) max(
            (int) @filemtime(JPATH_ROOT . '/media/com_aichatbot/js/widget.js'),
            (int) @filemtime(JPATH_ROOT . '/media/com_aichatbot/css/widget.css')
        ) ?: '1';
        $cssUrl = Uri::root() . 'media/com_aichatbot/css/widget.css?v=' . $mediaVersion;
        $jsUrl  = Uri::root() . 'media/com_aichatbot/js/widget.js?v=' . $mediaVersion;

        $snippet = '<link rel="stylesheet" href="' . htmlspecialchars($cssUrl) . '">' . "\n"
            . '<script>window.AiChatbotConfig = ' . json_encode($config) . ';</script>' . "\n"
            . '<script src="' . htmlspecialchars($jsUrl) . '" defer></script>' . "\n";

        $buffer = $app->getBody();

        if (\is_string($buffer) && stripos($buffer, '</body>') !== false) {
            $buffer = str_ireplace('</body>', $snippet . '</body>', $buffer);
            $app->setBody($buffer);
        }
    }
}
