<?php

use Handler\{SettingsHandler, UserError};
use Util\Text;
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in.
Session::requireSignIn();

// Return to the previous page if kiosk mode is off.
$back = Url::returnTarget(Request::get('return_to'));
if (!SettingsHandler::kioskMode()) {
    Response::redirect($back, 'Kiosk mode is off. A coordinator can enable it in Settings.');
}

// Get the available volunteers and requested action.
$action = Request::action(['switch']);
$volunteers = SettingsHandler::kioskChoices();
$error = '';

// Switch the current volunteer and return to the previous page.
try {
    if ($action === 'switch') {
        $next = SettingsHandler::switchVolunteer(Request::postPositiveInt('volunteer_id'));
        Response::redirect($back, "{$next['name']} ({$next['email']}) is now the kiosk volunteer.");
    }
} catch (UserError $problem) {
    $error = $problem->getMessage();
}

Page::header('Switch volunteer', '', $error);
?>
<?php if ($volunteers === []): ?>
    <p>No other volunteers. Ask a coordinator to add one under Volunteer accounts in Settings.</p>
    <p><a href="<?= Text::escape($back) ?>">Back</a></p>
<?php else: ?>
    <p>The selected volunteer gets credit for packages you pack and book copies you restore. Your account stays signed in.</p>
    <form method="post">
        <?php Form::csrfField() ?>
        <label>
            Volunteer
            <select name="volunteer_id" required>
                <option value="">Select volunteer</option>
                <?php foreach ($volunteers as $volunteer): ?>
                    <option value="<?= Text::escape($volunteer['volunteer_id']) ?>"><?= Text::escape("{$volunteer['name']} ({$volunteer['email']})") ?></option>
                <?php endforeach ?>
            </select>
        </label>
        <p class="actions">
            <button class="primary" name="action" value="switch">Switch volunteer</button>
            <a href="<?= Text::escape($back) ?>">Cancel</a>
        </p>
    </form>
<?php endif ?>
<?php Page::footer();
