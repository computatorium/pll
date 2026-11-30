<?php

use Handler\LoginHandler;
use Util\Http\{Request, Response};

require __DIR__ . '/../bootstrap.php';

// Logout is POST-only. Redirect to the index otherwise.
if (!Request::isPost()) {
    Response::redirect('index.php');
}

// Sign the user out, clear their session data, and regenerate the session ID.
LoginHandler::signOut();
// Flash a message to notify the user they signed out.
Response::redirect('login.php', 'Signed out.');
