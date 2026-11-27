<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Model\AdminModel;
use Vendor\Component\Aichatbot\Administrator\Helper\IngestHelper;
use Vendor\Component\Aichatbot\Administrator\Helper\VectorStoreHelper;

class KnowledgebaseModel extends AdminModel
{
    public $typeAlias = 'com_aichatbot.knowledgebase';

    /** @var string[] informational notes from indexing (e.g. skipped crawl links) */
    protected $notes = [];

    public function getNotes(): array
    {
        return $this->notes;
    }

    public function getTable($type = 'Knowledgebase', $prefix = 'Administrator', $config = [])
    {
        return parent::getTable($type, $prefix, $config);
    }

    public function getForm($data = [], $loadData = true)
    {
        $form = $this->loadForm('com_aichatbot.knowledgebase', 'knowledgebase', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        return $form;
    }

    protected function loadFormData()
    {
        $data = Factory::getApplication()->getUserState('com_aichatbot.edit.knowledgebase.data', []);

        if (empty($data)) {
            $data = $this->getItem();
        }

        return $data;
    }

    /**
     * Save the KB item, then (re)ingest its content — parse document / crawl website /
     * fetch API / store raw text, chunk it, and generate embeddings.
     *
     * This bypasses parent AdminModel::save() and writes directly to the Table.
     * Two reasons:
     *  1. The form's read-only "status" fields (index_status, chunk_count,
     *     last_indexed, error) are display-only, populated by the indexing
     *     pipeline - but they still get submitted as empty strings and would
     *     otherwise overwrite real values, including forcing the DATETIME
     *     column last_indexed to '' which MySQL strict mode rejects outright.
     *  2. Reading the saved record's ID back via getState($this->getName().'.id')
     *     after parent::save() is unreliable for newly-created records (this is
     *     a known inconsistency in Joomla core's AdminModel, not just here) -
     *     reading $table->id directly after store() is always correct.
     */
    public function save($data)
    {
        /** @var \Vendor\Component\Aichatbot\Administrator\Table\KnowledgebaseTable $table */
        $table = $this->getTable();
        $pk    = (int) ($data['id'] ?? 0);
        $isNew = empty($pk);

        if (!$isNew && !$table->load($pk)) {
            $this->setError($table->getError());
            return false;
        }

        $oldType   = $isNew ? '' : (string) $table->type;
        $oldSource = $isNew ? '' : (string) $table->source;
        $newFile   = '';

        if (($data['type'] ?? '') === 'document') {
            // The stored file path is NEVER taken from the form (it is a hidden field the browser could
            // alter). It comes only from a fresh upload, or from what is already stored for this item.
            try {
                $newFile = IngestHelper::handleUpload($_FILES['jform'] ?? []);
            } catch (\RuntimeException $e) {
                $this->setError($e->getMessage());
                return false;
            }

            $data['source'] = $newFile !== '' ? $newFile : ($oldType === 'document' ? $oldSource : '');

            if ($data['source'] === '') {
                $this->setError('Please choose a file to upload (PDF, DOCX, TXT or MD, up to 20 MB).');
                return false;
            }
        }

        // Item switched away from "document": the old file path would just be posted back by the hidden
        // field, so clear it (the file itself is removed below once the change is saved).
        if ($oldType === 'document' && ($data['type'] ?? '') !== 'document' && ($data['source'] ?? $oldSource) === $oldSource) {
            $data['source'] = '';
        }

        // Read-only display fields - never let a blank submitted value overwrite the real column.
        unset($data['index_status'], $data['chunk_count'], $data['last_indexed'], $data['error']);

        if (empty($data['created_by'])) {
            $data['created_by'] = (int) Factory::getApplication()->getIdentity()->id;
        }

        if (!$table->bind($data) || !$table->check() || !$table->store()) {
            $this->setError($table->getError());

            if ($newFile !== '') {
                IngestHelper::deleteStoredFile($newFile); // do not leave an orphan upload behind
            }

            return false;
        }

        $id = (int) $table->id;
        $this->setState($this->getName() . '.id', $id);
        $this->setState($this->getName() . '.new', $isNew);

        // A replaced (or no longer used) upload is removed from disk.
        if ($oldType === 'document' && $oldSource !== '' && $oldSource !== (string) $table->source) {
            IngestHelper::deleteStoredFile($oldSource);
        }

        $app = Factory::getApplication();

        try {
            $note = IngestHelper::ingest($id);

            if ($note) {
                $app->enqueueMessage(htmlspecialchars($note, ENT_QUOTES, 'UTF-8'), 'notice');
            }
        } catch (\Throwable $e) {
            // Don't block saving the record if ingestion fails; the error is stored
            // on the row itself (see IngestHelper) and shown in the list view.
            $app->enqueueMessage(
                $app->getLanguage()->_('COM_AICHATBOT_WARN_INGEST_FAILED') . ' ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                'warning'
            );
        }

        return true;
    }

    /**
     * Re-run ingestion for an existing item (used by the "Reindex" toolbar button).
     */
    public function reindex(int $id): bool
    {
        try {
            $note = IngestHelper::ingest($id);

            if ($note) {
                $this->notes[] = $note;
            }

            return true;
        } catch (\Throwable $e) {
            $this->setError($e->getMessage());
            return false;
        }
    }

    protected function canDelete($record)
    {
        return Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_aichatbot');
    }

    public function delete(&$pks)
    {
        $db = $this->getDatabase();

        // Remember uploaded files before the rows disappear.
        $files = [];
        foreach ((array) $pks as $pk) {
            $row = $this->getTable();

            if ($row->load((int) $pk) && $row->type === 'document' && !empty($row->source)) {
                $files[] = (string) $row->source;
            }
        }

        $result = parent::delete($pks);

        if ($result) {
            foreach ((array) $pks as $pk) {
                // Removes the chunks (and, in Pinecone/Qdrant mode, the vectors) so deleted content can never be answered from.
                try {
                    VectorStoreHelper::deleteForKb((int) $pk);
                } catch (\Throwable $e) {
                    $query = $db->getQuery(true)
                        ->delete($db->quoteName('#__aichatbot_chunks'))
                        ->where($db->quoteName('kb_id') . ' = ' . (int) $pk);
                    $db->setQuery($query)->execute();

                    Factory::getApplication()->enqueueMessage(
                        'The item was deleted, but its vectors could not be removed from the external vector database: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                        'warning'
                    );
                }

                $query = $db->getQuery(true)
                    ->delete($db->quoteName('#__aichatbot_crawl_queue'))
                    ->where($db->quoteName('kb_id') . ' = ' . (int) $pk);
                $db->setQuery($query)->execute();
            }

            foreach ($files as $file) {
                IngestHelper::deleteStoredFile($file);
            }
        }

        return $result;
    }
}
