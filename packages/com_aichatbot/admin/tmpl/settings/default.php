<?php
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

HTMLHelper::_('behavior.formvalidator');

$testUrl = Route::_('index.php?option=com_aichatbot&task=settings.test&' . Session::getFormToken() . '=1', false);

// "Check what the chatbot would find" panel (shown under the Fallback section).
$searchCheck = [
    'url'      => Route::_('index.php?option=com_aichatbot&task=settings.testsearch&' . Session::getFormToken() . '=1', false),
    'minField' => 'jform_min_match_score',
    'strings'  => [
        'used'          => Text::_('COM_AICHATBOT_SEARCHCHECK_USED'),
        'ignored'       => Text::_('COM_AICHATBOT_SEARCHCHECK_IGNORED'),
        'none'          => Text::_('COM_AICHATBOT_SEARCHCHECK_NONE'),
        'summaryUsed'   => Text::_('COM_AICHATBOT_SEARCHCHECK_SUMMARY_USED'),
        'summaryNone'   => Text::_('COM_AICHATBOT_SEARCHCHECK_SUMMARY_NONE'),
        'colScore'      => Text::_('COM_AICHATBOT_SEARCHCHECK_COL_SCORE'),
        'colResult'     => Text::_('COM_AICHATBOT_SEARCHCHECK_COL_RESULT'),
        'colSource'     => Text::_('COM_AICHATBOT_SEARCHCHECK_COL_SOURCE'),
        'colExcerpt'    => Text::_('COM_AICHATBOT_SEARCHCHECK_COL_EXCERPT'),
        'checking'      => Text::_('COM_AICHATBOT_SEARCHCHECK_CHECKING'),
        'errEmpty'      => Text::_('COM_AICHATBOT_SEARCHCHECK_ERR_EMPTY'),
        'errRequest'    => Text::_('COM_AICHATBOT_SEARCHCHECK_ERR_REQUEST'),
        'errUnexpected' => Text::_('COM_AICHATBOT_SEARCHCHECK_ERR_UNEXPECTED'),
    ],
];

$searchJs  = '/media/com_aichatbot/js/admin-settings.js';
$searchVer = (int) @filemtime(JPATH_ROOT . $searchJs);
?>
<form action="<?php echo Route::_('index.php?option=com_aichatbot&task=settings.save'); ?>" method="post" name="adminForm" id="settings-form" class="form-validate">
    <div class="row">
        <div class="col-lg-9">
            <?php foreach ($this->form->getFieldsets() as $fieldset) : ?>
                <div class="card card-body mb-3">
                    <h3><?php echo Text::_($fieldset->label ?? $fieldset->name); ?></h3>
                    <?php foreach ($this->form->getFieldset($fieldset->name) as $field) : ?>
                        <div class="mb-3 row">
                            <div class="col-md-4"><?php echo $field->label; ?></div>
                            <div class="col-md-8"><?php echo $field->input; ?></div>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($fieldset->name === 'fallback') : ?>
                        <hr>
                        <div id="aichatbot-searchcheck" data-config="<?php echo htmlspecialchars(json_encode($searchCheck), ENT_QUOTES, 'UTF-8'); ?>">
                            <h4 class="h5"><?php echo Text::_('COM_AICHATBOT_SEARCHCHECK_TITLE'); ?></h4>
                            <p class="small text-muted"><?php echo Text::_('COM_AICHATBOT_SEARCHCHECK_HELP'); ?></p>
                            <div class="input-group mb-3">
                                <input type="text" class="form-control aichatbot-sc-input" autocomplete="off"
                                       placeholder="<?php echo htmlspecialchars(Text::_('COM_AICHATBOT_SEARCHCHECK_PLACEHOLDER'), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="button" class="btn btn-outline-primary aichatbot-sc-btn">
                                    <?php echo Text::_('COM_AICHATBOT_SEARCHCHECK_BUTTON'); ?>
                                </button>
                            </div>
                            <div class="aichatbot-sc-out"></div>
                        </div>
                    <?php endif; ?>

                    <?php if ($fieldset->name === 'aiprovider') : ?>
                        <div>
                            <button type="button" class="btn btn-outline-primary" id="aichatbot-test-btn">
                                <?php echo Text::_('COM_AICHATBOT_TEST_CONNECTION'); ?>
                            </button>
                            <span id="aichatbot-test-result" class="ms-2"></span>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="col-lg-3">
            <div class="card card-body">
                <p class="small text-muted"><?php echo Text::_('COM_AICHATBOT_SETTINGS_HELP'); ?></p>
            </div>
        </div>
    </div>

    <input type="hidden" name="task" value="" />
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

<script src="<?php echo Uri::root(true) . $searchJs . '?v=' . $searchVer; ?>"></script>
<script>
document.getElementById('aichatbot-test-btn').addEventListener('click', function () {
    var resultEl = document.getElementById('aichatbot-test-result');
    resultEl.textContent = '...';
    var form = document.getElementById('settings-form');
    var fd = new FormData(form);
    // The form's hidden "task" field (used by the normal Save button) is empty
    // and would otherwise override the task in the URL below once merged into
    // POST, routing this request to the default dashboard view instead of our
    // controller. Force it to the correct task explicitly.
    fd.set('task', 'settings.test');

    fetch('<?php echo $testUrl; ?>', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.text(); })
        .then(function (text) {
            var data;
            try {
                // Joomla may prepend a JSON hardening prefix; strip it if present.
                data = JSON.parse(text.replace(/^\)\]\}',?\n/, ''));
            } catch (e) {
                resultEl.textContent = 'Unexpected response';
                resultEl.className = 'ms-2 text-danger';
                return;
            }
            resultEl.textContent = data.message;
            resultEl.className = 'ms-2 ' + (data.success ? 'text-success' : 'text-danger');
        })
        .catch(function () {
            resultEl.textContent = 'Request failed';
            resultEl.className = 'ms-2 text-danger';
        });
});
</script>
