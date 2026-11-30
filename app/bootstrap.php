<?php

use Handler\{DataHandler, LoginHandler};
use Util\Http\{Request, Response, Session};

// Don't show errors directly in response to the user. Kinda bad for security.
ini_set('display_errors', '0');

// Set timezone to avoid timezone warnings. Chicago closest to Winona/MN
date_default_timezone_set('America/Chicago');

// This loads all the classes in the app/src directory. It avoids having a ton of require statements at the top of each file.
spl_autoload_register(fn(string $class) => require __DIR__ . '/src/' . str_replace('\\', '/', $class) . '.php');

// If an uncaught exception occurs, log the error and respond with 500 (Internal Server Error).
set_exception_handler(function (Throwable $e) {
    error_log((string) $e);
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo 'Something went wrong. Try again. If the problem keeps happening, tell a coordinator.';
});

// Connect to the database.
DataHandler::connect(require __DIR__ . '/config.php');

LoginHandler::resumeSession();

if (Request::isPost() && !Session::csrfValid(Request::postRaw('csrf'))) {
    Response::badRequest('We could not verify this form. Go back, reload the form, and submit it again.');
}
