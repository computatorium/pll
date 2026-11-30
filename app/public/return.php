<?php

use Handler\{PackageHandler, PrisonHandler, UserError};
use Util\{Date, Text};
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Block, Form, Page};

require __DIR__ . '/../bootstrap.php';

// Make sure the user is signed in and has permission to record returns.
Session::requirePermission('record_returns');

// Get the package ID from the request, or return a 404 error if not found.
$id = Request::getPositiveInt('package') ?? Response::notFound('package');

// Find the package in the database, or return a 404 error if not found.
$package = PackageHandler::findForReturn($id) ?? Response::notFound('package');
$back = Url::returnTarget(Request::get('return_to'), Url::page('packages.php', ['id' => $id]));

// Get the copies, book choices, and restriction types for the return form.
$copies = $package['copies'];
$workChoices = array_column($copies, null, 'work_id');
$restrictionTypes = PrisonHandler::restrictionTypes();

// Get the return details from the request.
$action = Request::action(['record_return']);
$returnedOn = $action === '' ? Date::today() : Request::post('returned_on');
$restrictionId = Request::postPositiveInt('restriction_id');
$notes = Request::post('return_notes');
$change = Request::post('restriction_action');
$limit = Request::post('limit');
$banWorkId = Request::postPositiveInt('ban_work_id');
$discardCopyIds = Request::postInts('discard');
$error = '';

// Record the return and redirect, or show the error in the form.
if ($action === 'record_return') {
    try {
        PackageHandler::recordReturn($id, $returnedOn, $restrictionId, $notes, $change, $limit, $banWorkId, $discardCopyIds);
        Response::redirect($back, "Return recorded for package #$id.");
    } catch (UserError $problem) {
        $error = $problem->getMessage();
    }
}

Page::header("Return for package #$id", 'packages.php', $error);
?>
<?php if ($package['unavailable'] !== null): ?>
    <p><?= Text::escape($package['unavailable']) ?></p>
    <p><a href="<?= Text::escape($back) ?>">Back</a></p>
<?php else: ?>
    <form method="post">
        <?php Form::csrfField() ?>
        <label>
            Return date
            <input type="date" name="returned_on" min="<?= Text::escape($package['shipped_on']) ?>" max="<?= Text::escape(Date::today()) ?>" value="<?= Text::escape($returnedOn) ?>" required>
        </label>
        <label>
            Return reason
            <select name="restriction_id">
                <option value="">Not given</option>
                <?php foreach ($restrictionTypes as $type): ?>
                    <option value="<?= Text::escape($type['restriction_id']) ?>"<?= $type['restriction_id'] === $restrictionId ? ' selected' : '' ?>><?= Text::escape($type['label']) ?></option>
                <?php endforeach ?>
            </select>
        </label>
        <label>
            Return notes
            <input name="return_notes" maxlength="<?= Text::NOTES_MAX ?>" value="<?= Text::escape($notes) ?>">
        </label>
        <fieldset>
            <legend>Restrictions at <?= Text::escape($package['prison']) ?></legend>
            <?php Block::restrictions($package['restrictions']) ?>
            <p>Select a return reason to add a restriction or change its limit.</p>
            <label>
                Restriction change
                <select name="restriction_action">
                    <option value="">No change</option>
                    <?php foreach (PackageHandler::RESTRICTION_CHANGES as $value => $text): ?>
                        <option value="<?= Text::escape($value) ?>"<?= $change === $value ? ' selected' : '' ?>><?= Text::escape($text) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <label>
                Limit (copies or oz)
                <input type="number" name="limit" min="1" max="<?= Request::INT_MAX ?>" value="<?= Text::escape($limit) ?>">
            </label>
        </fieldset>
        <label>
            Systemwide book ban (<?= Text::escape($package['system_name']) ?>)
            <select name="ban_work_id">
                <option value="">No ban</option>
                <?php foreach ($workChoices as $work): ?>
                    <option value="<?= Text::escape($work['work_id']) ?>"<?= $work['work_id'] === $banWorkId ? ' selected' : '' ?>>
                        <?= Text::escape($work['title']) ?><?= $work['authors'] === null ? '' : ' - ' . Text::escape($work['authors']) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </label>
        <fieldset>
            <legend>Discard copies</legend>
            <p>Return unchecked copies to the shelf.</p>
            <?php foreach ($copies as $copy): ?>
                <label class="choice">
                    <input type="checkbox" name="discard[]" value="<?= Text::escape($copy['copy_id']) ?>"<?= in_array($copy['copy_id'], $discardCopyIds, true) ? ' checked' : '' ?>>
                    #<?= Text::escape($copy['copy_id']) ?> - <?= Text::escape($copy['title']) ?> - <?= Text::escape(Text::humanize($copy['condition'])) ?>
                </label>
            <?php endforeach ?>
        </fieldset>
        <p class="actions">
            <button class="primary" name="action" value="record_return">Record return</button>
            <a href="<?= Text::escape($back) ?>">Cancel</a>
        </p>
    </form>
<?php endif ?>
<?php Page::footer();
