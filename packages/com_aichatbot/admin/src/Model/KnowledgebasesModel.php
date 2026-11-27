<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\ParameterType;

class KnowledgebasesModel extends ListModel
{
    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = ['id', 'title', 'type', 'status', 'created'];
        }
        parent::__construct($config);
    }

    protected function populateState($ordering = 'a.created', $direction = 'DESC')
    {
        $search = $this->getUserStateFromRequest($this->context . '.filter.search', 'filter_search', '', 'string');
        $this->setState('filter.search', $search);

        $type = $this->getUserStateFromRequest($this->context . '.filter.type', 'filter_type', '', 'string');
        $this->setState('filter.type', $type);

        $status = $this->getUserStateFromRequest($this->context . '.filter.status', 'filter_status', '', 'string');
        $this->setState('filter.status', $status);

        parent::populateState($ordering, $direction);
    }

    protected function getListQuery()
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('a.*')
            ->from($db->quoteName('#__aichatbot_kb', 'a'));

        $search = $this->getState('filter.search');
        if (!empty($search)) {
            $search = '%' . str_replace(' ', '%', trim($search)) . '%';
            $query->where('(' . $db->quoteName('a.title') . ' LIKE :search1 OR ' . $db->quoteName('a.source') . ' LIKE :search2)')
                ->bind(':search1', $search)
                ->bind(':search2', $search);
        }

        $type = $this->getState('filter.type');
        if (!empty($type)) {
            $query->where($db->quoteName('a.type') . ' = :type')
                ->bind(':type', $type);
        }

        $status = $this->getState('filter.status');
        if ($status !== '' && $status !== null) {
            $status = (int) $status;
            $query->where($db->quoteName('a.status') . ' = :status')
                ->bind(':status', $status, ParameterType::INTEGER);
        }

        $orderCol = $this->state->get('list.ordering', 'a.created');
        $orderDir = $this->state->get('list.direction', 'DESC');
        $query->order($db->escape($orderCol . ' ' . $orderDir));

        return $query;
    }
}
