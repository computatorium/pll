<?php

use Handler\{BookHandler, LoginHandler, UserError};
use Util\Text;
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user can manage inventory.
Session::requirePermission('manage_inventory');

// Find the requested copy and return destination.
$copyId = Request::getPositiveInt('copy') ?? Response::notFound('book copy');
$copy = BookHandler::findCopy($copyId) ?? Response::notFound('book copy');
$copyName = "copy #$copyId of \"{$copy['title']}\"";
$back = Url::returnTarget(Request::get('return_to'), 'books.php');

// Get the requested action and discard details.
$action = Request::action(['discard', 'restore']);
$reason = Request::post('reason');
$otherReason = Request::post('other');
$error = BookHandler::discardProblem($copy['status']) ?? '';

// Discard or restore the copy.
try {
    if ($action === 'restore') {
        BookHandler::restore($copyId, LoginHandler::actor()['volunteer_id']);
        Response::redirect($back, "Restored $copyName.");
    }
    if ($action === 'discard') {
        BookHandler::discard($copyId, $reason, $otherReason);
        Response::redirect($back, "Discarded $copyName.");
    }
} catch (UserError $problem) {
    $error = $problem->getMessage();
}

Page::header("Discard copy #$copyId", 'books.php', $error);
?>
<dl>
    <dt>Title</dt><dd><?= Text::escape($copy['title']) ?></dd>
    <dt>Condition</dt><dd><?= Text::escape(Text::humanize($copy['condition'])) ?></dd>
</dl>

<?php if ($copy['status'] !== 'shelf'): ?>
    <p><a href="<?= Text::escape($back) ?>">Back</a></p>
<?php else: ?>
    <form method="post">
        <?php Form::csrfField() ?>
        <fieldset>
            <legend>Reason</legend>
            <?php foreach (BookHandler::DISCARD_REASONS as $option): ?>
                <label class="choice">
                    <input type="radio" name="reason" value="<?= Text::escape($option) ?>"<?= $reason === $option ? ' checked' : '' ?> required>
                    <?= Text::escape($option) ?>
                </label>
            <?php endforeach ?>
            <label>
                Other reason
                <input name="other" maxlength="<?= Text::NOTES_MAX ?>" value="<?= Text::escape($otherReason) ?>">
            </label>
        </fieldset>
        <p class="actions">
            <button class="danger" name="action" value="discard">Discard copy</button>
            <a href="<?= Text::escape($back) ?>">Cancel</a>
        </p>
    </form>
<?php endif ?>
<?php Page::footer();
