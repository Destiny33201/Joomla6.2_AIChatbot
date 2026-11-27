<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;

class RateLimitHelper
{
    /**
     * Fixed-window rate limiter. Returns true if the request is allowed.
     */
    public static function allow(string $token): bool
    {
        $params  = ComponentHelper::getParams('com_aichatbot');
        $limit   = (int) $params->get('rate_limit_count', 15);
        $window  = (int) $params->get('rate_limit_window', 60);

        if ($limit <= 0) {
            return true;
        }

        $db  = Factory::getContainer()->get('DatabaseDriver');
        $now = Factory::getDate();
        $key = md5($token);

        $query = $db->getQuery(true)
            ->select(['window_start', 'hits'])
            ->from('#__aichatbot_rate_limit')
            ->where('token = ' . $db->quote($key));
        $existing = $db->setQuery($query)->loadObject();

        if (!$existing) {
            // insertObject() takes its argument by reference, so it must be a variable.
            $row = (object) [
                'token'        => $key,
                'window_start' => $now->toSql(),
                'hits'         => 1,
            ];
            $db->insertObject('#__aichatbot_rate_limit', $row);
            return true;
        }

        $windowStart = strtotime($existing->window_start);

        if (time() - $windowStart > $window) {
            // New window
            $query = $db->getQuery(true)
                ->update('#__aichatbot_rate_limit')
                ->set('window_start = ' . $db->quote($now->toSql()))
                ->set('hits = 1')
                ->where('token = ' . $db->quote($key));
            $db->setQuery($query)->execute();
            return true;
        }

        if ((int) $existing->hits >= $limit) {
            return false;
        }

        $query = $db->getQuery(true)
            ->update('#__aichatbot_rate_limit')
            ->set('hits = hits + 1')
            ->where('token = ' . $db->quote($key));
        $db->setQuery($query)->execute();

        return true;
    }
}
