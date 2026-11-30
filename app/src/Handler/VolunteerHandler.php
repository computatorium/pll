<?php

namespace Handler;

use PDOException;
use Util\Text;

/**
 * This class manages volunteer records, sign-in accounts and access roles.
 * Account passwords are handled with {@see LoginHandler}.
 */
final class VolunteerHandler
{
    public const DUTIES = ['intake', 'packer', 'coordinator'];
    private const DUPLICATE_USERNAME_OR_EMAIL = 'Username or email already in use.';
    private const SEARCH_FROM = 'FROM volunteers v
        LEFT JOIN volunteer_accounts va ON va.volunteer_id = v.volunteer_id
        LEFT JOIN access_roles ar ON ar.role_id = va.role_id
        WHERE v.name LIKE ? OR v.email LIKE ? OR va.username LIKE ?';

    /**
     * This method counts volunteers whose name, email or username matches the search.
     * The matching page is returned by {@see self::volunteers()}.
     *
     * @param string $search The text to find in the name, email or username.
     * @return int The number of matching volunteers.
     */
    public static function countVolunteers(string $search): int
    {
        return (int) DataHandler::value('SELECT COUNT(*) ' . self::SEARCH_FROM, self::searchParams($search));
    }

    /**
     * This method returns one page of matching volunteers, including those with no sign-in account.
     * The matching count is returned by {@see self::countVolunteers()}.
     *
     * @param string $search The text to find in the name, email or username.
     * @param int $limit The maximum number of volunteers to return.
     * @param int $offset The number of matching volunteers to skip.
     * @return array The volunteer records and any account details, ordered by name and ID.
     */
    public static function volunteers(string $search, int $limit, int $offset): array
    {
        $sql = 'SELECT v.volunteer_id, v.name, v.email, va.username, va.active, ar.name AS access_role '
            . self::SEARCH_FROM . ' ORDER BY v.name, v.volunteer_id LIMIT ? OFFSET ?';
        return DataHandler::rows($sql, [...self::searchParams($search), $limit, $offset]);
    }

    /**
     * This method returns a volunteer's details whether or not they have a sign-in account.
     * The record can be changed with {@see self::update()}.
     *
     * @param int $volunteerId The ID of the volunteer to find.
     * @return array|null The volunteer and any account details, or null if the volunteer is missing.
     */
    public static function find(int $volunteerId): ?array
    {
        $sql = 'SELECT v.name, v.email, v.duty, va.username, va.active, va.role_id
            FROM volunteers v
            LEFT JOIN volunteer_accounts va ON va.volunteer_id = v.volunteer_id
            WHERE v.volunteer_id = ?';
        return DataHandler::row($sql, [$volunteerId]);
    }

    /**
     * This method returns the IDs and names of the available access roles, ordered by name.
     * Role permissions can be checked with {@see self::roleAllows()}.
     *
     * @return array The available access roles, each with its ID and name.
     */
    public static function accessRoles(): array
    {
        return DataHandler::rows('SELECT role_id, name FROM access_roles ORDER BY name');
    }

    /**
     * This method checks whether the given access role grants a permission.
     * Available roles are returned by {@see self::accessRoles()}.
     *
     * @param int $roleId The ID of the access role to check.
     * @param string $permission The permission code to look for.
     * @return bool Whether the role grants the permission.
     */
    public static function roleAllows(int $roleId, string $permission): bool
    {
        $sql = 'SELECT 1 FROM role_permissions WHERE role_id = ? AND permission_code = ?';
        return DataHandler::value($sql, [$roleId, $permission]) !== null;
    }

    /**
     * This method checks whether any sign-in account exists, including inactive accounts.
     * This is checked before {@see self::createFirstCoordinator()}.
     * Setup checks again while holding the settings lock, before creating the first account.
     *
     * @return bool Whether at least one sign-in account exists.
     */
    public static function hasAccounts(): bool
    {
        return DataHandler::value('SELECT 1 FROM volunteer_accounts LIMIT 1') !== null;
    }

    /**
     * This method creates an active coordinator account and its volunteer record when no account exists.
     * It checks {@see self::hasAccounts()} and uses {@see LoginHandler::hashNewPassword()}.
     * It checks for accounts and creates the new one under the same lock in {@see self::save()}.
     *
     * @param string $name The coordinator's name.
     * @param string $email The coordinator's email address.
     * @param string $username The coordinator's sign-in username.
     * @param string $password The proposed account password.
     * @param string $confirm The password entered in the confirmation field.
     * @return void
     * @throws UserError If an account already exists, the coordinator role is missing or the details are invalid.
     */
    public static function createFirstCoordinator(string $name, string $email, string $username, string $password, string $confirm): void
    {
        self::save(function () use ($name, $email, $username, $password, $confirm) {
            if (self::hasAccounts()) {
                throw new UserError('Setup is complete. Sign in.');
            }

            self::checkPerson($name, $email);
            self::checkUsername($username);
            $hash = LoginHandler::hashNewPassword($password, $confirm);

            $roleId = DataHandler::value("SELECT role_id FROM access_roles WHERE name = 'coordinator'");
            if ($roleId === null) {
                throw new UserError('Coordinator role missing. Ask your database administrator to restore it.');
            }

            self::insertVolunteer($name, $email, 'coordinator', $username, $hash, $roleId, true);
        });
    }

    /**
     * This method validates and saves a new volunteer and their sign-in account.
     * It saves both records with {@see self::insertVolunteer()}.
     *
     * @param string $name The volunteer's name.
     * @param string $email The volunteer's email address.
     * @param string $duty The volunteer's library duty.
     * @param string $username The sign-in username for the new account.
     * @param int|null $roleId The selected access role ID, or null if none was selected.
     * @param bool $active Whether the new account can sign in.
     * @param string $password The proposed account password.
     * @param string $confirm The password entered in the confirmation field.
     * @return int The new volunteer's ID.
     * @throws UserError If the details are invalid or the username or email is already in use.
     */
    public static function create(string $name, string $email, string $duty, string $username, ?int $roleId, bool $active, string $password, string $confirm): int
    {
        self::checkPerson($name, $email);
        self::checkDuty($duty);
        self::checkUsername($username);
        self::checkAccessRole($roleId);
        $hash = LoginHandler::hashNewPassword($password, $confirm);

        return self::save(fn() => self::insertVolunteer($name, $email, $duty, $username, $hash, $roleId, $active));
    }

    /**
     * This method creates a sign-in account for an existing volunteer after validating the account details.
     * It saves the account with {@see self::insertAccount()}.
     *
     * @param int $volunteerId The ID of the volunteer receiving the account.
     * @param string $username The sign-in username for the new account.
     * @param int|null $roleId The selected access role ID, or null if none was selected.
     * @param bool $active Whether the new account can sign in.
     * @param string $password The proposed account password.
     * @param string $confirm The password entered in the confirmation field.
     * @return void
     * @throws UserError If the details are invalid or the account conflicts with an existing record.
     */
    public static function createAccount(int $volunteerId, string $username, ?int $roleId, bool $active, string $password, string $confirm): void
    {
        self::checkUsername($username);
        self::checkAccessRole($roleId);
        $hash = LoginHandler::hashNewPassword($password, $confirm);

        self::save(fn() => self::insertAccount($volunteerId, $username, $hash, $roleId, $active));
    }

    /**
     * This method updates a volunteer's details and their sign-in account in the same transaction.
     * It rolls back the update if it leaves no active account with permission to manage accounts.
     * It checks {@see self::accountManagerIds()} within {@see self::save()}.
     *
     * @param int $volunteerId The ID of the volunteer to update.
     * @param string $name The updated name.
     * @param string $email The updated email address.
     * @param string $duty The updated library duty.
     * @param string $username The updated sign-in username.
     * @param int|null $roleId The selected access role ID, or null if none was selected.
     * @param bool $active Whether the account can sign in after the update.
     * @return void
     */
    public static function update(int $volunteerId, string $name, string $email, string $duty, string $username, ?int $roleId, bool $active): void
    {
        self::checkPerson($name, $email);
        self::checkDuty($duty);
        self::checkUsername($username);
        self::checkAccessRole($roleId);

        self::save(function () use ($volunteerId, $name, $email, $duty, $username, $roleId, $active) {
            DataHandler::run('UPDATE volunteers SET name = ?, email = ?, duty = ? WHERE volunteer_id = ?', [$name, $email, $duty, $volunteerId]);

            $sql = 'UPDATE volunteer_accounts SET username = ?, role_id = ?, active = ? WHERE volunteer_id = ?';
            DataHandler::run($sql, [$username, $roleId, $active, $volunteerId]);

            if (self::accountManagerIds() === []) {
                throw new UserError('Keep at least one active account with permission to manage accounts.');
            }
        });
    }

    /**
     * This method validates and hashes the new password before replacing the volunteer's password.
     * It uses {@see LoginHandler::hashNewPassword()} before saving.
     *
     * @param int $volunteerId The ID of the volunteer whose password is being reset.
     * @param string $password The proposed new password.
     * @param string $confirm The new password entered in the confirmation field.
     * @return void
     * @throws UserError If the new password is invalid or the confirmation differs.
     */
    public static function resetPassword(int $volunteerId, string $password, string $confirm): void
    {
        self::setPassword($volunteerId, LoginHandler::hashNewPassword($password, $confirm));
    }

    /**
     * This method stores an already hashed password for the given volunteer's account.
     * The hash can be created with {@see LoginHandler::hashNewPassword()}.
     * When given the current hash, it uses {@link https://www.php.net/manual/en/pdostatement.rowcount.php rowCount()} to check that the account still matches.
     *
     * @param int $volunteerId The ID of the volunteer whose password is being saved.
     * @param string $hash The new password hash to save.
     * @param string|null $currentHash The verified hash for a password change, or null for a reset.
     * @return void
     * @throws UserError If the account no longer has the verified hash or is inactive during a password change.
     */
    public static function setPassword(int $volunteerId, string $hash, ?string $currentHash = null): void
    {
        $sql = 'UPDATE volunteer_accounts SET password_hash = ? WHERE volunteer_id = ?';
        $params = [$hash, $volunteerId];

        if ($currentHash !== null) {
            $sql .= ' AND active AND CAST(password_hash AS BINARY) = ?';
            $params[] = $currentHash;
        }

        $statement = DataHandler::run($sql, $params);

        if ($currentHash !== null && $statement->rowCount() !== 1) {
            throw new UserError('The account changed. Check your current password and try again.');
        }
    }

    /**
     * This method supplies the same literal substring pattern for each of the three search fields.
     * It escapes the search with {@see Text::like()}.
     *
     * @param string $search The text to find in each search field.
     * @return list<string> The three search patterns in query order.
     */
    private static function searchParams(string $search): array
    {
        return array_fill(0, 3, Text::like($search));
    }

    /**
     * This method returns the IDs of volunteers with active accounts that can manage accounts.
     * This is checked by {@see self::update()}.
     *
     * @return list<int> The volunteer IDs of the active account managers.
     */
    private static function accountManagerIds(): array
    {
        $sql = "SELECT va.volunteer_id FROM volunteer_accounts va
            JOIN role_permissions rp ON rp.role_id = va.role_id
            WHERE va.active AND rp.permission_code = 'manage_accounts'";
        return DataHandler::column($sql);
    }

    /**
     * This method inserts a volunteer and their account together so that both records are saved or both are rolled back.
     * It inserts the account with {@see self::insertAccount()}.
     * It runs inside the transaction started by {@see self::save()}.
     *
     * @param string $name The volunteer's name.
     * @param string $email The volunteer's email address.
     * @param string $duty The volunteer's library duty.
     * @param string $username The account's sign-in username.
     * @param string $hash The account's password hash.
     * @param int $roleId The account's access role ID.
     * @param bool $active Whether the new account can sign in.
     * @return int The new volunteer's ID.
     */
    private static function insertVolunteer(string $name, string $email, string $duty, string $username, string $hash, int $roleId, bool $active): int
    {
        DataHandler::run('INSERT INTO volunteers (name, email, duty) VALUES (?, ?, ?)', [$name, $email, $duty]);
        $volunteerId = DataHandler::lastId();

        self::insertAccount($volunteerId, $username, $hash, $roleId, $active);

        return $volunteerId;
    }

    /**
     * This method inserts the sign-in account with an existing volunteer ID and password hash.
     * This is used by {@see self::createAccount()}.
     *
     * @param int $volunteerId The ID of the volunteer receiving the account.
     * @param string $username The account's sign-in username.
     * @param string $hash The account's password hash.
     * @param int $roleId The account's access role ID.
     * @param bool $active Whether the new account can sign in.
     * @return void
     */
    private static function insertAccount(int $volunteerId, string $username, string $hash, int $roleId, bool $active): void
    {
        $sql = 'INSERT INTO volunteer_accounts (volunteer_id, username, password_hash, role_id, active) VALUES (?, ?, ?, ?, ?)';
        DataHandler::run($sql, [$volunteerId, $username, $hash, $roleId, $active]);
    }

    /**
     * This method runs a volunteer write in a transaction and turns duplicate key errors into a message for the user.
     * It runs the write with {@see DataHandler::transaction()}.
     *
     * @param callable $work The write operation to run after locking the settings row.
     * @return mixed The result of the write operation.
     * @throws UserError If the write hits a duplicate key.
     * @throws UserError If the instance settings row is missing.
     * @throws PDOException If the write fails for another database reason.
     */
    private static function save(callable $work): mixed
    {
        try {
            return DataHandler::transaction(function () use ($work) {
                // Lock the settings row before reading accounts so each write checks the result of the last one.
                $sql = 'SELECT instance_id FROM instance_settings WHERE instance_id = 1 FOR UPDATE';
                if (DataHandler::value($sql) === null) {
                    throw new UserError('Instance settings missing. Ask your database administrator to restore them.');
                }

                return $work();
            });
        } catch (PDOException $problem) {
            if (!DataHandler::isDuplicateKey($problem)) {
                throw $problem;
            }
            throw new UserError(self::DUPLICATE_USERNAME_OR_EMAIL);
        }
    }

    /**
     * This method checks the name and email against their length and format requirements.
     * This is checked by {@see self::create()}. Email format uses {@link https://www.php.net/manual/en/function.filter-var.php filter_var()}.
     *
     * @param string $name The volunteer's name to validate.
     * @param string $email The volunteer's email address to validate.
     * @return void
     * @throws UserError If the name is empty or too long, or the email is invalid or too long.
     */
    private static function checkPerson(string $name, string $email): void
    {
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('Enter a name of 100 characters or fewer.');
        }

        if (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new UserError('Enter a valid email address.');
        }
    }

    /**
     * This method checks whether the library duty is one of the supported values.
     * The supported values are listed in {@see self::DUTIES}.
     *
     *
     * @param string $duty The library duty to validate.
     * @return void
     * @throws UserError If the duty is unsupported.
     */
    private static function checkDuty(string $duty): void
    {
        if (!in_array($duty, self::DUTIES, true)) {
            throw new UserError('Select a library duty.');
        }
    }

    /**
     * This method checks the username length and allows only ASCII letters, digits and the listed punctuation.
     * This is checked by {@see self::createAccount()}. The D modifier is described in the {@link https://www.php.net/manual/en/reference.pcre.pattern.modifiers.php PCRE modifiers documentation}.
     *
     * @param string $username The proposed sign-in username.
     * @return void
     * @throws UserError If the username is not valid.
     */
    private static function checkUsername(string $username): void
    {
        // The D modifier makes $ match only at the end, so a final newline fails validation.
        if (preg_match('/^[A-Za-z0-9._@+-]{1,100}$/D', $username) !== 1) {
            throw new UserError('Enter a username of 1 to 100 characters. Use A-Z, a-z, 0-9, periods, underscores, @, + or hyphens.');
        }
    }

    /**
     * This method checks whether the selected access role exists.
     * The valid roles come from {@see self::accessRoles()}.
     *
     *
     * @param int|null $roleId The selected access role ID, or null if none was selected.
     * @return void
     * @throws UserError If the role is missing or unknown.
     */
    private static function checkAccessRole(?int $roleId): void
    {
        if (!in_array($roleId, array_column(self::accessRoles(), 'role_id'), true)) {
            throw new UserError('Select an access role.');
        }
    }
}
