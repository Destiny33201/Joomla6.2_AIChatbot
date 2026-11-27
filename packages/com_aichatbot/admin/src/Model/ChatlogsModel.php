<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\ListModel;

class ChatlogsModel extends ListModel
{
    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = ['conversation_id', 'created'];
        }
        parent::__construct($config);
    }

    protected function populateState($ordering = 'created', $direction = 'DESC')
    {
        $search = $this->getUserStateFromRequest($this->context . '.filter.search', 'filter_search', '', 'string');
        $this->setState('filter.search', $search);

        parent::populateState($ordering, $direction);
    }

    /**
     * Groups raw chat rows into conversations for the list view.
     *
     * @return array<int, object{conversation_id:string, turns:int, first_message:string, last_created:string}>
     */
    public function getConversations(): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                'conversation_id',
                'COUNT(*) AS turns',
                'MIN(created) AS started',
                'MAX(created) AS last_created',
            ])
            ->from('#__aichatbot_chats')
            ->group('conversation_id')
            ->order('last_created DESC');

        $search = $this->getState('filter.search');
        if (!empty($search)) {
            $query->where('conversation_id LIKE ' . $db->quote('%' . $search . '%'));
        }

        $this->getDatabase()->setQuery($query, (int) ($this->getStart() ?? 0), (int) $this->getState('list.limit', 20));

        return $db->loadObjectList();
    }

    public function getFirstUserMessage(string $conversationId): string
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('message')
            ->from('#__aichatbot_chats')
            ->where('conversation_id = ' . $db->quote($conversationId))
            ->where('role = ' . $db->quote('user'))
            ->order('created ASC')
            ->setLimit(1);

        return (string) $db->setQuery($query)->loadResult();
    }

    protected function getListQuery()
    {
        // Not used directly; getConversations() drives the view instead.
        $db = $this->getDatabase();
        return $db->getQuery(true)->select('*')->from('#__aichatbot_chats');
    }
}
