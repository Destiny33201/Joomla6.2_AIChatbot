<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Registry\Registry;
use Vendor\Component\Aichatbot\Administrator\Helper\QuickQuestionsHelper;

class SettingsModel extends BaseDatabaseModel
{
    /** Credentials that are never written back into the page. */
    public const SECRET_FIELDS = ['ai_api_key', 'vector_api_key'];

    public function getForm(): Form
    {
        /** @var FormFactoryInterface $formFactory */
        $formFactory = Factory::getContainer()->get(FormFactoryInterface::class);
        $form = $formFactory->createForm('com_aichatbot.config', ['control' => 'jform']);
        $form->loadFile(JPATH_ADMINISTRATOR . '/components/com_aichatbot/config.xml');
        $form->bind($this->getData());

        // The stored keys are not placed in the page source. Tell the admin one is saved instead.
        $saved = ComponentHelper::getParams('com_aichatbot');
        foreach (self::SECRET_FIELDS as $field) {
            if (trim((string) $saved->get($field, '')) !== '') {
                $form->setFieldAttribute($field, 'hint', Factory::getApplication()->getLanguage()->_('COM_AICHATBOT_KEY_SAVED_HINT'));
            }
        }

        return $form;
    }

    public function getData(): Registry
    {
        $params = clone ComponentHelper::getParams('com_aichatbot');

        // Earlier versions stored Quick Questions as one "Label | Question" per
        // line of text. Convert that into rows so the new row editor shows
        // (and keeps) the buttons the admin already set up.
        $qq = $params->get('quick_questions');

        if (\is_string($qq)) {
            $rows = [];

            foreach (QuickQuestionsHelper::parse($qq) as $i => $row) {
                $rows['quick_questions' . $i] = $row;
            }

            $params->set('quick_questions', $rows);
        }

        // Never echo credentials into the HTML (a masked field still carries the value in its source).
        foreach (self::SECRET_FIELDS as $field) {
            $params->set($field, '');
        }

        return $params;
    }

    public function save(array $data): bool
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select(['extension_id', 'params'])
            ->from('#__extensions')
            ->where('element = ' . $db->quote('com_aichatbot'))
            ->where('type = ' . $db->quote('component'));
        $row = $db->setQuery($query)->loadObject();

        if (!$row) {
            $this->setError('Component record not found in #__extensions.');
            return false;
        }

        // A blank credential field means "keep the saved one" (the form never shows the real value).
        $stored = new Registry($row->params);
        foreach (self::SECRET_FIELDS as $field) {
            if (trim((string) ($data[$field] ?? '')) === '') {
                $data[$field] = (string) $stored->get($field, '');
            }
        }

        $registry = new Registry($data);

        $query = $db->getQuery(true)
            ->update('#__extensions')
            ->set('params = ' . $db->quote($registry->toString('JSON')))
            ->where('extension_id = ' . (int) $row->extension_id);
        $db->setQuery($query)->execute();

        // Clear the component params cache so the new values apply immediately.
        ComponentHelper::getParams('com_aichatbot', true);

        try {
            $cache = Factory::getCache('_system', '');
            $cache->clean();
        } catch (\Throwable $e) {
            // Cache clearing is best-effort only.
        }

        return true;
    }

    /**
     * For the Test buttons: blank credential fields fall back to the saved values, so testing works
     * without re-typing keys the form (deliberately) does not display. Nothing is saved.
     */
    public function fillSecrets(array $data): array
    {
        $saved = ComponentHelper::getParams('com_aichatbot');

        foreach (self::SECRET_FIELDS as $field) {
            if (trim((string) ($data[$field] ?? '')) === '') {
                $data[$field] = (string) $saved->get($field, '');
            }
        }

        return $data;
    }
}
