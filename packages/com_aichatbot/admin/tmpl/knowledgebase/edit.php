<?php
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');
?>
<form action="<?php echo Route::_('index.php?option=com_aichatbot&task=knowledgebase.save&id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="knowledgebase-form" class="form-validate" enctype="multipart/form-data">

    <div class="row">
        <div class="col-lg-9">
            <div class="card card-body mb-3">
                <?php foreach ($this->form->getFieldset('basic') as $field) : ?>
                    <div class="mb-3">
                        <?php echo $field->label; ?>
                        <?php echo $field->input; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if (!empty($this->item->id)) : ?>
            <div class="card card-body mb-3">
                <h3><?php echo Text::_('COM_AICHATBOT_FIELDSET_INDEX_STATUS'); ?></h3>
                <?php foreach ($this->form->getFieldset('status_info') as $field) : ?>
                    <div class="mb-3">
                        <?php echo $field->label; ?>
                        <?php echo $field->input; ?>
                    </div>
                <?php endforeach; ?>
                <a class="btn btn-outline-primary" href="<?php echo Route::_('index.php?option=com_aichatbot&task=knowledgebases.reindex&cid[]=' . (int) $this->item->id . '&' . Session::getFormToken() . '=1'); ?>">
                    <?php echo Text::_('COM_AICHATBOT_TOOLBAR_REINDEX'); ?>
                </a>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-3">
            <div class="card card-body">
                <p class="small text-muted"><?php echo Text::_('COM_AICHATBOT_KB_HELP'); ?></p>
            </div>
        </div>
    </div>

    <input type="hidden" name="task" value="" />
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
