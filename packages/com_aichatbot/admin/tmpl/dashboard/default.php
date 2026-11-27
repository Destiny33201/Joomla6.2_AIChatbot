<?php
defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

$hasKey = trim((string) $this->params->get('ai_api_key', '')) !== '';
?>
<div class="row">
    <?php if (!$hasKey) : ?>
    <div class="col-12">
        <div class="alert alert-warning">
            <?php echo Text::_('COM_AICHATBOT_NO_API_KEY_WARNING'); ?>
            <a href="<?php echo Route::_('index.php?option=com_aichatbot&view=settings'); ?>"><?php echo Text::_('COM_AICHATBOT_MENU_SETTINGS'); ?></a>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-md-4 col-sm-6 mb-3">
        <div class="card text-center card-body">
            <h1><?php echo $this->stats->total_kb; ?></h1>
            <div class="text-muted"><?php echo Text::_('COM_AICHATBOT_STAT_TOTAL_KB'); ?></div>
        </div>
    </div>
    <div class="col-md-4 col-sm-6 mb-3">
        <div class="card text-center card-body">
            <h1><?php echo $this->stats->ready_kb; ?></h1>
            <div class="text-muted"><?php echo Text::_('COM_AICHATBOT_STAT_READY_KB'); ?></div>
        </div>
    </div>
    <div class="col-md-4 col-sm-6 mb-3">
        <div class="card text-center card-body">
            <h1 class="<?php echo $this->stats->error_kb ? 'text-danger' : ''; ?>"><?php echo $this->stats->error_kb; ?></h1>
            <div class="text-muted"><?php echo Text::_('COM_AICHATBOT_STAT_ERROR_KB'); ?></div>
        </div>
    </div>
    <div class="col-md-4 col-sm-6 mb-3">
        <div class="card text-center card-body">
            <h1><?php echo $this->stats->total_chunks; ?></h1>
            <div class="text-muted"><?php echo Text::_('COM_AICHATBOT_STAT_CHUNKS'); ?></div>
        </div>
    </div>
    <div class="col-md-4 col-sm-6 mb-3">
        <div class="card text-center card-body">
            <h1><?php echo $this->stats->conversations; ?></h1>
            <div class="text-muted"><?php echo Text::_('COM_AICHATBOT_STAT_CONVERSATIONS'); ?></div>
        </div>
    </div>
    <div class="col-md-4 col-sm-6 mb-3">
        <div class="card text-center card-body">
            <h1><?php echo $this->stats->messages_7d; ?></h1>
            <div class="text-muted"><?php echo Text::_('COM_AICHATBOT_STAT_MESSAGES_7D'); ?></div>
        </div>
    </div>

    <div class="col-12">
        <a class="btn btn-primary" href="<?php echo Route::_('index.php?option=com_aichatbot&task=knowledgebase.add'); ?>"><?php echo Text::_('COM_AICHATBOT_KB_NEW'); ?></a>
        <a class="btn btn-secondary" href="<?php echo Route::_('index.php?option=com_aichatbot&view=knowledgebases'); ?>"><?php echo Text::_('COM_AICHATBOT_MENU_KB'); ?></a>
        <a class="btn btn-secondary" href="<?php echo Route::_('index.php?option=com_aichatbot&view=settings'); ?>"><?php echo Text::_('COM_AICHATBOT_MENU_SETTINGS'); ?></a>
    </div>
</div>
