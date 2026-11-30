<?php

use Handler\{LoginHandler, UserError, VolunteerHandler};
use Util\Text;
use Util\Http\{Request, Response, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Return signed-in users to the requested page.
$back = Url::returnTarget(Request::get('return_to'));
if (LoginHandler::user() !== null) {
    Response::redirect($back);
}

// Get the sign-in details and check whether setup is needed.
$action = Request::action(['login', 'setup']);

$name = Request::post('name');
$email = Request::post('email');
$username = Request::post('username');
$password = Request::postRaw('password');
$error = '';

// Sign in or create the first coordinator account.
try {
    if ($action === 'login') {
        LoginHandler::signIn($username, $password);
        Response::redirect($back);
    }

    if ($action === 'setup') {
        VolunteerHandler::createFirstCoordinator($name, $email, $username, $password, Request::postRaw('confirm_password'));
        LoginHandler::signIn($username, $password);
        Response::redirect($back);
    }
} catch (UserError $problem) {
    $error = $problem->getMessage();
}

// Check whether setup is needed before showing the form because another request may have completed it.
$firstRun = !VolunteerHandler::hasAccounts();

Page::header($firstRun ? 'First coordinator' : 'Sign in', '', $error);
?>
<form method="post">
    <?php Form::csrfField() ?>
    <?php if ($firstRun): ?>
        <label>
            Name
            <input name="name" value="<?= Text::escape($name) ?>" maxlength="100" autocomplete="name" required>
        </label>
        <label>
            Email
            <input name="email" type="email" value="<?= Text::escape($email) ?>" maxlength="255" autocomplete="email" required>
        </label>
        <label>
            Username
            <input name="username" value="<?= Text::escape($username) ?>" maxlength="100" autocomplete="username" required>
        </label>
        <?php Form::passwordFields('Password') ?>
        <p class="actions"><button class="primary" name="action" value="setup">Create account</button></p>
    <?php else: ?>
        <label>
            Username
            <input name="username" value="<?= Text::escape($username) ?>" maxlength="100" autocomplete="username" required>
        </label>
        <label>
            Password
            <input name="password" type="password" autocomplete="current-password" required>
        </label>
        <p class="actions"><button class="primary" name="action" value="login">Sign in</button></p>
    <?php endif ?>
</form>
<?php Page::footer();
