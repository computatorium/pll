<?php

use Handler\{BookHandler, LetterHandler, LoginHandler, UserError};
use Util\{Date, Text};
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Get the letter ID from the request GET params.
$letterId = Request::getPositiveInt('letter');

// If the letter ID is null, we are logging a new letter; otherwise, we are editing an existing letter.
$logging = $letterId === null;

// Ensure the user has permission to log or correct letters.
Session::requirePermission($logging ? 'log_letters' : 'correct_letters');
$letter = $logging ? null : LetterHandler::find($letterId) ?? Response::notFound('letter');

// Get the return target and submitted form values.
$back = Url::returnTarget(Request::get('return_to'));
$action = Request::action([$logging ? 'log' : 'correct']);
$requested = Request::postInts('requested');
$unavailable = '';
$error = '';

// Log a new letter or add requested subjects to an existing one.
if ($logging) {
    // Get the available subjects and prisoners.
    $subjects = BookHandler::subjectOptions();
    $prisoners = LetterHandler::loggablePrisoners();
    if ($prisoners === []) {
        $unavailable = 'No prisoners are eligible. To log a letter, the prisoner must be incarcerated and have a current prison on record.';
    }

    // Use the supplied prisoner and today's date for a new form.
    if ($action === '') {
        $prisonerId = Request::getPositiveInt('prisoner');
        $receivedOn = Date::today();
    } else {
        $prisonerId = Request::postPositiveInt('prisoner_id');
        $receivedOn = Request::post('received_on');
    }

    // Get the remaining letter details from the form.
    $notes = Request::post('notes');
    $doNotSend = Request::postInts('do_not_send');

    // Save the letter and return to the previous page.
    if ($action === 'log' && $unavailable === '') {
        try {
            LetterHandler::log($prisonerId, $receivedOn, $notes, $requested, $doNotSend);
            Response::redirect($back, 'Letter logged.');
        } catch (UserError $problem) {
            $error = $problem->getMessage();
        }
    }
} else {
    // Check whether subjects can be added to this letter.
    if (LetterHandler::hasRequestedSubjects($letterId)) {
        $unavailable = LetterHandler::ALREADY_HAS_SUBJECTS;
    }

    // Get the subject choices and unblock confirmation.
    ['do_not_send' => $doNotSend, 'every_subject_blocked' => $everySubjectBlocked, 'choices' => $choices] = LetterHandler::requestableSubjects($letterId);
    $confirmUnblock = Request::post('confirm_unblock') === '1';

    // Save the requested subjects and continue to packing when permitted.
    if ($action === 'correct') {
        try {
            LetterHandler::addRequestedSubjects($letterId, $requested, $confirmUnblock);

            $next = LoginHandler::can('pack_packages') ? Url::page('pick.php', ['letter' => $letterId, 'return_to' => $back]) : $back;
            Response::redirect($next, 'Requested subjects saved.');
        } catch (UserError $problem) {
            $error = $problem->getMessage();
        }
    }
}

Page::header($logging ? 'Log letter' : 'Add subjects', 'index.php', $error);
?>
<?php if (!$logging): ?>
    <dl>
        <dt>Prisoner</dt>
        <dd><?= Text::escape($letter['prisoner']) ?></dd>
        <dt>Received</dt>
        <dd><time><?= Text::escape($letter['received_on']) ?></time></dd>
        <dt>Do not send</dt>
        <dd><?= Text::escape($doNotSend === [] ? 'None recorded' : implode(', ', $doNotSend)) ?></dd>
        <dt>Notes</dt>
        <dd><?= nl2br(Text::escape($letter['notes'] === '' ? 'None recorded' : $letter['notes']), false) ?></dd>
    </dl>
<?php endif ?>
<?php if ($unavailable !== ''): ?>
    <?php if ($unavailable !== $error): ?>
        <p><?= Text::escape($unavailable) ?></p>
    <?php endif ?>
    <p><a href="<?= Text::escape($back) ?>">Back</a></p>
<?php elseif ($logging): ?>
    <form method="post">
        <?php Form::csrfField() ?>
        <label>
            Prisoner
            <select name="prisoner_id" required>
                <option value="">Select prisoner</option>
                <?php foreach ($prisoners as $prisoner): ?>
                    <option value="<?= Text::escape($prisoner['prisoner_id']) ?>"<?= $prisoner['prisoner_id'] === $prisonerId ? ' selected' : '' ?>><?= Text::escape($prisoner['label']) ?></option>
                <?php endforeach ?>
            </select>
        </label>
        <label>
            Date received
            <input type="date" name="received_on" min="<?= Text::escape(Date::EARLIEST) ?>" max="<?= Text::escape(Date::today()) ?>" value="<?= Text::escape($receivedOn) ?>" required>
        </label>
        <?php Form::subjectChoices('Requested subjects (at least one)', 'requested', $subjects, $requested) ?>
        <?php Form::subjectChoices('Do not send', 'do_not_send', $subjects, $doNotSend) ?>
        <label>
            Notes
            <textarea name="notes" rows="4" maxlength="<?= LetterHandler::NOTES_MAX ?>"><?= Text::escape($notes) ?></textarea>
        </label>
        <p class="actions">
            <button class="primary" name="action" value="log">Log letter</button>
            <a href="<?= Text::escape($back) ?>">Cancel</a>
        </p>
    </form>
<?php else: ?>
    <form method="post">
        <?php Form::csrfField() ?>
        <?php Form::subjectChoices('Requested subjects (at least one)', 'requested', $choices, $requested) ?>
        <?php if ($everySubjectBlocked): ?>
            <p id="confirm-change-help">All subjects are marked "Do not send". Saving moves the selected subjects to "Requested subjects".</p>
            <label class="choice">
                <input type="checkbox" name="confirm_unblock" value="1"<?= $confirmUnblock ? ' checked' : '' ?> aria-describedby="confirm-change-help" required>
                Move subjects
            </label>
        <?php endif ?>
        <p class="actions">
            <button class="primary" name="action" value="correct">Save subjects</button>
            <a href="<?= Text::escape($back) ?>">Cancel</a>
        </p>
    </form>
<?php endif ?>
<?php Page::footer();
