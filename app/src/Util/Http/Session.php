<?php

namespace Util\Http;

use Handler\LoginHandler;
use Random\RandomException;

/**
 * This class checks sign-in and permissions and manages the session's CSRF token.
 * Use {@see self::requirePermission()} for actions that require a specific permission.
 *
 * @see LoginHandler
 */
final class Session
{
    /**
     * This method checks if the user is signed in. If not it redirects them to the login page.
     * Because it uses {@see Response::redirect()}, it will exit the script after redirecting.
     * The return_to GET parameter redirects the user back to the page they were trying to go to after they log in.
     *
     * @return void
     */
    public static function requireSignIn(): void
    {
        if (LoginHandler::user() === null) {
            Response::redirect(Url::page('login.php', ['return_to' => Url::current()]));
        }
    }

    /**
     * This method requires sign-in and checks the signed-in account's permissions.
     * Permissions are checked through {@see \Handler\LoginHandler::can()}.
     * It sends a 403 response if the account lacks the required permission.
     *
     * @param string $permission The permission code required for the action.
     * @return void
     */
    public static function requirePermission(string $permission): void
    {
        self::requireSignIn();

        if (!LoginHandler::can($permission)) {
            Response::fail(403, 'Access denied', 'Your account does not have permission for this action. Ask a coordinator for access.');
        }
    }

    /**
     * This method generates and stores, or retrieves, a CSRF token from the session.
     * Forms include this token through {@see \Util\View\Form::csrfField()}.
     * This is used to protect against Cross-Site Request Forgery (CSRF attacks).
     * By embedding it in forms and verifying it on submission, we can help verify that the request came from a form in this session.
     * If token generation fails, the error is logged and the request ends.
     * {@see \random_bytes()} supplies 32 random bytes for a new token.
     *
     * @return string The CSRF token.
     *
     * @see self::csrfValid()
     * @see https://www.php.net/manual/en/function.random-bytes.php
     */
    public static function csrfToken(): string
    {
        try {
            return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        } catch (RandomException $e) {
            error_log((string) $e);
            if (!headers_sent()) {
                http_response_code(500);
            }
            exit('Could not load the form. Try again. If the problem keeps happening, tell a coordinator.');
        }
    }

    /**
     * This method compares the submitted CSRF token with the session token using {@see \hash_equals()}.
     * The stored token is provided by {@see self::csrfToken()}.
     *
     * @param string $token The token submitted with the form.
     * @return bool True if the session token exists and matches the submitted token.
     *
     * @see https://www.php.net/manual/en/function.hash-equals.php
     */
    public static function csrfValid(string $token): bool
    {
        return isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }
}
