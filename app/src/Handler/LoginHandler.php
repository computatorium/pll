<?php

namespace Handler;

/**
 * This class signs volunteers in and out and keeps track of their permissions and activity.
 * Kiosk activity is handled with {@see SettingsHandler}.
 */
final class LoginHandler
{
    public const PASSWORD_MIN = 12;
    public const PASSWORD_MAX = 72;
    private const PASSWORD_RULE = 'Use a password of ' . self::PASSWORD_MIN . ' to ' . self::PASSWORD_MAX . ' characters.';
    private const BYTE_LIMITED_HASH_PREFIX = 'bytes:';

    private const WRONG_CREDENTIALS = 'Check your username and password. Ask a coordinator if you still cannot sign in.';

    /**
     * @var array|null The signed-in user, or null if no user is signed in.
     */
    private static ?array $user = null;

    /**
     * @var array|null The volunteer who gets credit for activity, or null if no user is signed in.
     * It is either the signed-in user or the volunteer chosen for kiosk mode.
     */
    private static ?array $actor = null;

    /**
     * This method resumes the session and checks if a user is signed in.
     * It clears the session if the saved account no longer exists or has become inactive.
     * It loads accounts with {@see self::signedInAccount()} and checks {@see SettingsHandler::kioskVolunteer()}.
     * It reads the saved session with {@link https://www.php.net/manual/en/function.session-start.php session_start()}.
     *
     * @return void
     */
    public static function resumeSession(): void
    {
        // Start the session. 'cookie_httponly' keeps JavaScript from reading the session cookie.
        session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);

        if (isset($_SESSION['volunteer_id'])) {
            self::$user = self::signedInAccount($_SESSION['volunteer_id']);
            if (self::$user === null) {
                self::signOut();
                $_SESSION['flash'] = 'Sign in again.';
            }
        }

        self::$actor = SettingsHandler::kioskVolunteer() ?? self::$user;
    }

    /**
     * This method returns the signed-in account, or null if no user is signed in.
     * The account is loaded by {@see self::resumeSession()}.
     *
     * @return array|null The signed-in account and its permissions, or null if no user is signed in.
     */
    public static function user(): ?array
    {
        return self::$user;
    }

    /**
     * This method returns the volunteer who gets credit for activity.
     * The signed-in volunteer gets credit when no kiosk volunteer is selected.
     * The selection is loaded by {@see SettingsHandler::kioskVolunteer()}.
     *
     * @return array|null The volunteer chosen for kiosk mode or the signed-in account, or null if neither is available.
     */
    public static function actor(): ?array
    {
        return self::$actor;
    }

    /**
     * This method checks whether the signed-in account has a permission, including in kiosk mode.
     * Permissions belong to the account returned by {@see self::user()}.
     *
     * @param string $permission The permission code to check.
     * @return bool Whether the signed-in account has the permission.
     */
    public static function can(string $permission): bool
    {
        return self::$user !== null && in_array($permission, self::$user['permissions'], true);
    }

    /**
     * This method signs in a volunteer with an active account and matching credentials.
     * It clears the old session before storing the volunteer ID. The next request loads the account details.
     * It checks credentials with {@see self::passwordMatches()}.
     *
     * @param string $username The username supplied on the sign-in form.
     * @param string $password The password supplied on the sign-in form.
     * @return void
     * @throws UserError If the credentials do not match an active account.
     */
    public static function signIn(string $username, string $password): void
    {
        $account = DataHandler::row('SELECT volunteer_id, password_hash, active FROM volunteer_accounts WHERE username = ?', [$username]);
        if ($account === null || !self::passwordMatches($password, $account['password_hash'])) {
            throw new UserError(self::WRONG_CREDENTIALS);
        }

        if (!$account['active']) {
            throw new UserError('Account inactive. Ask a coordinator to activate it.');
        }

        self::signOut();
        $_SESSION['volunteer_id'] = $account['volunteer_id'];
    }

    /**
     * This method signs out the current account by clearing the session data and replacing the session ID.
     * {@see self::signIn()} calls this before storing the new volunteer ID.
     * The session ID is replaced with {@link https://www.php.net/manual/en/function.session-regenerate-id.php session_regenerate_id()}.
     *
     * @return void
     */
    public static function signOut(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    /**
     * This method returns whether a given string is a valid password according to the rules ({@see self::PASSWORD_RULE}).
     * Both {@see self::hashNewPassword()} and {@see self::passwordMatches()} check this length.
     * Length is counted with {@link https://www.php.net/manual/en/function.mb-strlen.php mb_strlen()}.
     *
     * @param string $password
     * @return bool
     */
    public static function isValidPassword(string $password): bool
    {
        return mb_strlen($password) >= self::PASSWORD_MIN && mb_strlen($password) <= self::PASSWORD_MAX;
    }

    /**
     * This method checks a new password and its confirmation before hashing it.
     * It uses {@see self::isValidPassword()} and {@link https://www.php.net/manual/en/function.password-hash.php password_hash()}.
     * It counts bytes with {@link https://www.php.net/manual/en/function.strlen.php strlen()} because bcrypt only uses the first 72 bytes.
     * It prefixes the hash so {@see self::passwordMatches()} can apply the byte limit during verification.
     *
     * @param string $password The proposed password.
     * @param string $confirm The password entered in the confirmation field.
     * @return string The hash of the new password.
     * @throws UserError If the new password is invalid or the confirmation differs.
     */
    public static function hashNewPassword(string $password, string $confirm): string
    {
        $problem = match (true) {
            $password !== $confirm => 'Passwords do not match.',
            str_contains($password, "\0") => 'Remove the null character from the password.',
            trim($password) === '' => 'Enter a password with at least one non-whitespace character.',
            strlen($password) > self::PASSWORD_MAX => 'Use no more than ' . self::PASSWORD_MAX . ' bytes. Some characters use more than one byte.',
            !self::isValidPassword($password) => self::PASSWORD_RULE,
            default => null,
        };
        if ($problem !== null) {
            throw new UserError($problem);
        }

        return self::BYTE_LIMITED_HASH_PREFIX . password_hash($password, PASSWORD_DEFAULT);
    }

    /**
     * This method verifies the current password before updating the signed-in account.
     * It uses {@see self::hashNewPassword()} and {@see VolunteerHandler::setPassword()}.
     * It passes the verified hash to {@see VolunteerHandler::setPassword()} so a concurrent password change cannot be overwritten.
     *
     * @param string $current The current password supplied by the signed-in user.
     * @param string $password The proposed new password.
     * @param string $confirm The new password entered in the confirmation field.
     * @return void
     * @throws UserError If the current password is incorrect, the new password is invalid or the confirmation differs.
     * @throws UserError If the account becomes inactive or its password changes during the update.
     */
    public static function changePassword(string $current, string $password, string $confirm): void
    {
        $volunteerId = self::$user['volunteer_id'];
        $currentHash = DataHandler::value('SELECT password_hash FROM volunteer_accounts WHERE volunteer_id = ?', [$volunteerId]);
        if (!self::passwordMatches($current, $currentHash)) {
            throw new UserError('Current password is incorrect.');
        }

        VolunteerHandler::setPassword($volunteerId, self::hashNewPassword($password, $confirm), $currentHash);
    }

    /**
     * This method returns the information for a given volunteer ID.
     * The account is loaded with {@see DataHandler::row()}.
     *
     * @param int $volunteerId The volunteer ID of the signed-in account.
     * @return array|null The account's ID, username, role, name, permissions and status.
     *                    Returns null if the account is missing or inactive.
     */
    private static function signedInAccount(int $volunteerId): ?array
    {
        // This query retrieves the account information from the volunteer_accounts, volunteers, and access_roles tables.
        // It joins the volunteers and accounts on the volunteer ID, and access_roles on the volunteer's role ID.
        $sql = 'SELECT va.volunteer_id, va.username, va.active, va.role_id, v.name, ar.name AS access_role
            FROM volunteer_accounts va
            JOIN volunteers v ON v.volunteer_id = va.volunteer_id
            JOIN access_roles ar ON ar.role_id = va.role_id
            WHERE va.volunteer_id = ?';

        // Execute the query and return the account information as an associative array, or null if not found or inactive.
        $account = DataHandler::row($sql, [$volunteerId]);
        if ($account === null || !$account['active']) {
            return null;
        }

        // Retrieve the permissions for the account's role_id from the role_permissions table and add them to the account array.
        $account['permissions'] = DataHandler::column('SELECT permission_code FROM role_permissions WHERE role_id = ?', [$account['role_id']]);

        return $account;
    }

    /**
     * This method returns whether a password has the required length and matches the stored hash.
     * It uses {@see self::isValidPassword()} and {@link https://www.php.net/manual/en/function.password-verify.php password_verify()}.
     * It checks the original character limits so passwords saved before the byte limit still work.
     * It checks the byte limit for hashes prefixed by {@see self::hashNewPassword()} and removes the prefix before verification.
     *
     * @param string $password The password supplied by the user.
     * @param string|null $hash The stored password hash, or null if the account is missing.
     * @return bool Whether the password matches the stored hash.
     */
    private static function passwordMatches(string $password, ?string $hash): bool
    {
        if ($hash === null || str_contains($password, "\0") || !self::isValidPassword($password)) {
            return false;
        }

        if (str_starts_with($hash, self::BYTE_LIMITED_HASH_PREFIX)) {
            if (strlen($password) > self::PASSWORD_MAX) {
                return false;
            }

            $hash = substr($hash, strlen(self::BYTE_LIMITED_HASH_PREFIX));
        }

        return password_verify($password, $hash);
    }
}
