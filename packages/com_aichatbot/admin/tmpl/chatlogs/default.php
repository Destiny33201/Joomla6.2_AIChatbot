<?php
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

HTMLHelper::_('behavior.multiselect');
?>
<form action="<?php echo Route::_('index.php?option=com_aichatbot&view=chatlogs'); ?>" method="post" name="adminForm" id="adminForm">
    <div class="filter-bar mb-3">
        <input type="text" name="filter_search" placeholder="<?php echo Text::_('JSEARCH_FILTER'); ?>" value="<?php echo htmlspecialchars($this->state->get('filter.search')); ?>" class="form-control" style="max-width:260px;display:inline-block" />
        <button class="btn btn-secondary"><?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?></button>
    </div>

    <?php if (empty($this->conversations)) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_AICHATBOT_NO_CHATS'); ?></div>
    <?php else : ?>
    <table class="table">
        <thead>
            <tr>
                <td style="width:1%" class="text-center"><?php echo HTMLHelper::_('grid.checkall'); ?></td>
                <th><?php echo Text::_('COM_AICHATBOT_FIELD_FIRST_MESSAGE'); ?></th>
                <th style="width:10%" class="text-center"><?php echo Text::_('COM_AICHATBOT_FIELD_TURNS'); ?></th>
                <th style="width:18%"><?php echo Text::_('COM_AICHATBOT_FIELD_STARTED'); ?></th>
                <th style="width:18%"><?php echo Text::_('COM_AICHATBOT_FIELD_LAST_MESSAGE'); ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($this->conversations as $i => $c) : ?>
            <?php $first = $this->getModel()->getFirstUserMessage($c->conversation_id); ?>
            <tr>
                <td class="text-center"><?php echo HTMLHelper::_('grid.id', $i, $c->conversation_id); ?></td>
                <td><?php echo htmlspecialchars(mb_substr($first, 0, 120)); ?><?php echo mb_strlen($first) > 120 ? '…' : ''; ?></td>
                <td class="text-center"><?php echo (int) $c->turns; ?></td>
                <td><?php echo HTMLHelper::_('date', $c->started, Text::_('DATE_FORMAT_LC4')); ?></td>
                <td><?php echo HTMLHelper::_('date', $c->last_created, Text::_('DATE_FORMAT_LC4')); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <input type="hidden" name="task" value="" />
    <input type="hidden" name="boxchecked" value="0" />
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
