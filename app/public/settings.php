<?php

use Handler\{LoginHandler, SettingsHandler, UserError};
use Util\Text;
use Util\Http\{Request, Response, Session};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in.
Session::requireSignIn();

// Get the current account, settings, and requested action.
$user = LoginHandler::user();
$action = Request::action(['change_password', 'save']);
$organizationName = SettingsHandler::settings()['organization_name'];
$kioskDisplay = SettingsHandler::kioskMode();
$error = '';

// Change the password or save the library settings.
try {
    if ($action === 'change_password') {
        LoginHandler::changePassword(Request::postRaw('current_password'), Request::postRaw('password'), Request::postRaw('confirm_password'));
        Response::redirect('settings.php', 'Password changed.');
    }

    if ($action === 'save') {
        Session::requirePermission('manage_settings');
        $organizationName = Request::post('organization_name');
        $kioskDisplay = Request::post('kiosk_display') === '1';
        SettingsHandler::save($organizationName, $kioskDisplay);
        Response::redirect('settings.php', 'Settings saved.');
    }
} catch (UserError $problem) {
    $error = $problem->getMessage();
}

Page::header('Settings', 'settings.php', $error);
?>
<section>
    <h2>Signed-in account</h2>
    <dl>
        <dt>Name</dt><dd><?= Text::escape($user['name']) ?></dd>
        <dt>Username</dt><dd><?= Text::escape($user['username']) ?></dd>
        <dt>Access role</dt><dd><?= Text::escape(Text::humanize($user['access_role'])) ?></dd>
    </dl>
    <h3>Change password</h3>
    <form id="change-password" method="post">
        <?php Form::csrfField() ?>
        <label>
            Current password
            <input name="current_password" type="password" autocomplete="current-password" required>
        </label>
        <?php Form::passwordFields('New password') ?>
        <p class="actions"><button class="primary" name="action" value="change_password">Change password</button></p>
    </form>
</section>

<?php if (LoginHandler::can('manage_settings') || LoginHandler::can('manage_accounts')): ?>
    <section>
        <h2>Library settings</h2>
        <?php if (LoginHandler::can('manage_settings')): ?>
            <form method="post">
                <?php Form::csrfField() ?>
                <label>
                    Organization name
                    <input name="organization_name" value="<?= Text::escape($organizationName) ?>" maxlength="100" placeholder="<?= Text::escape(SettingsHandler::DEFAULT_NAME) ?>">
                </label>
                <label class="choice">
                    <input name="kiosk_display" type="checkbox" value="1"<?= $kioskDisplay ? ' checked' : '' ?>> Kiosk mode
                </label>
                <p class="actions"><button class="primary" name="action" value="save">Save settings</button></p>
            </form>
        <?php endif ?>
        <?php if (LoginHandler::can('manage_accounts')): ?>
            <p><a class="button" href="volunteers.php">Volunteer accounts</a></p>
        <?php endif ?>
    </section>
<?php endif ?>
<?php Page::footer();
