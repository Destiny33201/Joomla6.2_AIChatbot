<?php
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

$user = Factory::getApplication()->getIdentity();
$listOrder = $this->state->get('list.ordering');
$listDirn  = $this->state->get('list.direction');

HTMLHelper::_('bootstrap.tooltip');
HTMLHelper::_('behavior.multiselect');

$typeLabels = [
    'text'     => Text::_('COM_AICHATBOT_TYPE_TEXT'),
    'document' => Text::_('COM_AICHATBOT_TYPE_DOCUMENT'),
    'website'  => Text::_('COM_AICHATBOT_TYPE_WEBSITE'),
    'api'      => Text::_('COM_AICHATBOT_TYPE_API'),
];
$statusLabels = [
    'ready'    => ['label' => Text::_('COM_AICHATBOT_STATUS_READY'), 'class' => 'success'],
    'indexing' => ['label' => Text::_('COM_AICHATBOT_STATUS_INDEXING'), 'class' => 'info'],
    'pending'  => ['label' => Text::_('COM_AICHATBOT_STATUS_PENDING'), 'class' => 'secondary'],
    'error'    => ['label' => Text::_('COM_AICHATBOT_STATUS_ERROR'), 'class' => 'danger'],
];
?>
<form action="<?php echo Route::_('index.php?option=com_aichatbot&view=knowledgebases'); ?>" method="post" name="adminForm" id="adminForm">
    <div class="row">
        <div class="col-md-12">
            <div id="j-main-container" class="j-main-container">
                <div class="filter-bar d-flex mb-3 gap-2">
                    <input type="text" name="filter_search" id="filter_search" placeholder="<?php echo Text::_('JSEARCH_FILTER'); ?>" value="<?php echo htmlspecialchars($this->state->get('filter.search')); ?>" class="form-control" style="max-width:260px" />
                    <select name="filter_type" class="form-select" style="max-width:200px" onchange="this.form.submit()">
                        <option value="">- <?php echo Text::_('COM_AICHATBOT_FIELD_TYPE'); ?> -</option>
                        <?php foreach ($typeLabels as $val => $label) : ?>
                            <option value="<?php echo $val; ?>" <?php echo $this->state->get('filter.type') === $val ? 'selected' : ''; ?>><?php echo $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-secondary"><?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?></button>
                </div>

                <?php if (empty($this->items)) : ?>
                    <div class="alert alert-info"><?php echo Text::_('COM_AICHATBOT_NO_ITEMS'); ?></div>
                <?php else : ?>
                <table class="table" id="knowledgebaseList">
                    <thead>
                        <tr>
                            <td style="width:1%" class="text-center"><?php echo HTMLHelper::_('grid.checkall'); ?></td>
                            <th><?php echo Text::_('COM_AICHATBOT_FIELD_TITLE'); ?></th>
                            <th style="width:10%"><?php echo Text::_('COM_AICHATBOT_FIELD_TYPE'); ?></th>
                            <th style="width:15%"><?php echo Text::_('COM_AICHATBOT_FIELD_SOURCE'); ?></th>
                            <th style="width:10%" class="text-center"><?php echo Text::_('COM_AICHATBOT_FIELD_CHUNK_COUNT'); ?></th>
                            <th style="width:12%" class="text-center"><?php echo Text::_('COM_AICHATBOT_FIELD_INDEX_STATUS'); ?></th>
                            <th style="width:8%" class="text-center"><?php echo Text::_('JSTATUS'); ?></th>
                            <th style="width:12%"><?php echo Text::_('JDATE'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($this->items as $i => $item) : ?>
                        <tr>
                            <td class="text-center"><?php echo HTMLHelper::_('grid.id', $i, $item->id); ?></td>
                            <td>
                                <a href="<?php echo Route::_('index.php?option=com_aichatbot&task=knowledgebase.edit&id=' . $item->id); ?>">
                                    <?php echo htmlspecialchars($item->title); ?>
                                </a>
                                <?php if (!empty($item->error)) : ?>
                                    <div class="small text-danger" title="<?php echo htmlspecialchars($item->error); ?>">
                                        <?php echo Text::_('COM_AICHATBOT_STATUS_ERROR'); ?>: <?php echo htmlspecialchars(mb_substr($item->error, 0, 80)); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge bg-secondary"><?php echo $typeLabels[$item->type] ?? $item->type; ?></span></td>
                            <td class="small text-truncate" style="max-width:220px" title="<?php echo htmlspecialchars($item->source); ?>"><?php echo htmlspecialchars($item->source ?: '—'); ?></td>
                            <td class="text-center"><?php echo (int) $item->chunk_count; ?></td>
                            <td class="text-center">
                                <?php $s = $statusLabels[$item->index_status] ?? ['label' => $item->index_status, 'class' => 'secondary']; ?>
                                <span class="badge bg-<?php echo $s['class']; ?>"><?php echo $s['label']; ?></span>
                            </td>
                            <td class="text-center">
                                <?php echo $item->status ? '<span class="badge bg-success">' . Text::_('JPUBLISHED') . '</span>' : '<span class="badge bg-secondary">' . Text::_('JUNPUBLISHED') . '</span>'; ?>
                            </td>
                            <td><?php echo HTMLHelper::_('date', $item->created, Text::_('DATE_FORMAT_LC4')); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php echo $this->pagination->getListFooter(); ?>
                <?php endif; ?>

                <input type="hidden" name="task" value="" />
                <input type="hidden" name="boxchecked" value="0" />
                <?php echo HTMLHelper::_('form.token'); ?>
            </div>
        </div>
    </div>
</form>
