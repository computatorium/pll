<?php

use Handler\{LoginHandler, UserError, VolunteerHandler};
use Util\Text;
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user can manage accounts.
Session::requirePermission('manage_accounts');

// Load the volunteer and determine whether this is the user's own account.
$roles = VolunteerHandler::accessRoles();
$volunteerId = Request::getPositiveInt('id');
$volunteer = $volunteerId === null ? null : (VolunteerHandler::find($volunteerId) ?? Response::notFound('volunteer'));
$hasAccount = isset($volunteer['username']);
$ownAccount = $volunteerId === LoginHandler::user()['volunteer_id'];

// Choose the form mode and allowed actions for this volunteer.
$mode = match (true) {
    $hasAccount => 'update',
    $volunteer !== null => 'create_account',
    default => 'create',
};
$buttons = ['create' => 'Add volunteer', 'create_account' => 'Create account', 'update' => 'Save changes'];

$canReset = $hasAccount && !$ownAccount;
$action = Request::action($canReset ? [$mode, 'reset'] : [$mode]);
$back = Url::returnTarget(Request::get('return_to'), 'volunteers.php');

// Fill the form from the existing volunteer and submitted values.
$name = $volunteer['name'] ?? '';
$email = $volunteer['email'] ?? '';
$duty = $volunteer['duty'] ?? '';
$username = $volunteer['username'] ?? '';
$active = !$hasAccount || (bool) $volunteer['active'];
$dutyRoleId = array_column($roles, 'role_id', 'name')[$duty] ?? null;
$roleId = $volunteer['role_id'] ?? $dutyRoleId;

if ($action === 'create' || $action === 'update') {
    $name = Request::post('name');
    $email = Request::post('email');
    $duty = Request::post('duty');
}

if ($action === $mode) {
    $username = Request::post('username');
    $active = Request::post('active') === '1';
    $roleId = Request::postPositiveInt('role_id');
}

$password = Request::postRaw('password');
$confirm = Request::postRaw('confirm_password');

// Perform the requested action and keep any validation error for the form.
$message = '';
$error = '';

try {
    if ($action === 'create') {
        $volunteerId = VolunteerHandler::create($name, $email, $duty, $username, $roleId, $active, $password, $confirm);
        $message = 'Volunteer added.';
    } elseif ($action === 'create_account') {
        VolunteerHandler::createAccount($volunteerId, $username, $roleId, $active, $password, $confirm);
        $message = 'Account created.';
    } elseif ($action === 'update') {
        VolunteerHandler::update($volunteerId, $name, $email, $duty, $username, $roleId, $active);
        $message = 'Account saved.';
    } elseif ($action === 'reset') {
        VolunteerHandler::resetPassword($volunteerId, $password, $confirm);
        $message = 'Password reset.';
    }
} catch (UserError $problem) {
    $error = $problem->getMessage();
}

// Redirect after a successful change, accounting for changes to the user's own access.
if ($message !== '') {
    if ($ownAccount && !$active) {
        LoginHandler::signOut();
        Response::redirect('login.php', 'Your account is inactive. You were signed out.');
    }

    if ($ownAccount && !VolunteerHandler::roleAllows($roleId, 'manage_accounts')) {
        Response::redirect('index.php', $message);
    }

    Response::redirect(Url::page('volunteer.php', ['id' => $volunteerId, 'return_to' => $back]), $message);
}

Page::header($volunteer['name'] ?? 'New volunteer', 'settings.php', $error);
?>
<p><a href="<?= Text::escape($back) ?>">Volunteer accounts</a></p>
<?php if ($mode === 'create_account'): ?>
    <dl><dt>Email</dt><dd><?= Text::escape($email) ?></dd></dl>
<?php endif ?>

<form method="post">
    <?php Form::csrfField() ?>
    <?php if ($mode !== 'create_account'): ?>
        <label>
            Name
            <input name="name" value="<?= Text::escape($name) ?>" maxlength="100" required>
        </label>
        <label>
            Email
            <input name="email" type="email" value="<?= Text::escape($email) ?>" maxlength="255" required>
        </label>
        <label>
            Library duty
            <select name="duty" required>
                <option value="">Select duty</option>
                <?php foreach (VolunteerHandler::DUTIES as $code): ?>
                    <option value="<?= Text::escape($code) ?>"<?= $code === $duty ? ' selected' : '' ?>><?= Text::escape(Text::humanize($code)) ?></option>
                <?php endforeach ?>
            </select>
        </label>
    <?php endif ?>
    <label>
        Username
        <input name="username" value="<?= Text::escape($username) ?>" maxlength="100" autocomplete="off" required>
    </label>
    <label>
        Access role
        <select name="role_id" required>
            <option value="">Select role</option>
            <?php foreach ($roles as $role): ?>
                <option value="<?= Text::escape($role['role_id']) ?>"<?= $role['role_id'] === $roleId ? ' selected' : '' ?>><?= Text::escape(Text::humanize($role['name'])) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label class="choice"><input name="active" type="checkbox" value="1"<?= $active ? ' checked' : '' ?>> Allow sign-in</label>
    <?php if (!$hasAccount): ?>
        <?php Form::passwordFields('Password') ?>
    <?php endif ?>
    <p class="actions">
        <button class="primary" name="action" value="<?= Text::escape($mode) ?>"><?= Text::escape($buttons[$mode]) ?></button>
    </p>
</form>

<?php if ($canReset): ?>
    <h2>Reset password</h2>
    <form method="post">
        <?php Form::csrfField() ?>
        <?php Form::passwordFields('New password') ?>
        <p class="actions"><button class="primary" name="action" value="reset">Reset password</button></p>
    </form>
<?php elseif ($hasAccount): ?>
    <p><a href="settings.php#change-password">Change password</a></p>
<?php endif ?>
<?php Page::footer();
