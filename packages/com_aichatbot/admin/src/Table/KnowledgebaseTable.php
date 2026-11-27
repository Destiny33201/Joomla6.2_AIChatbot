<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;
use Vendor\Component\Aichatbot\Administrator\Helper\CrawlerHelper;
use Vendor\Component\Aichatbot\Administrator\Helper\HttpHelper;

class KnowledgebaseTable extends Table
{
    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__aichatbot_kb', 'id', $db);
        $this->setColumnAlias('published', 'status');
    }

    public function check()
    {
        $this->title = trim((string) $this->title);

        if ($this->title === '') {
            $this->setError('Title is required.');
            return false;
        }

        $type = (string) $this->type;

        // Website / API links: a usable http(s) address ("example.com" becomes "https://example.com").
        if ($type === 'website' || $type === 'api') {
            try {
                $this->source = HttpHelper::normalizeUrl((string) $this->source);
            } catch (\RuntimeException $e) {
                $this->setError($e->getMessage());
                return false;
            }
        }

        if ($type === 'website') {
            $this->crawl_depth = max(0, min(3, (int) $this->crawl_depth));
            $limit             = (int) $this->crawl_page_limit;
            $this->crawl_page_limit = $limit < 1 ? 20 : min(CrawlerHelper::MAX_PAGES, $limit);
        }

        if ($type === 'text' && trim((string) $this->content) === '') {
            $this->setError('Please enter the text to index.');
            return false;
        }

        if (empty($this->created)) {
            $this->created = Factory::getDate()->toSql();
        }

        return true;
    }

    public function store($updateNulls = false)
    {
        $date = Factory::getDate()->toSql();

        if ($this->id) {
            $this->modified = $date;
        } else {
            if (empty($this->created)) {
                $this->created = $date;
            }
        }

        return parent::store($updateNulls);
    }
}
