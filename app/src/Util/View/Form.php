<?php

namespace Util\View;

use Handler\LoginHandler;
use Util\Text;
use Util\Http\Session;

/**
 * This class provides static methods for generating HTML form elements for:
 * - CSRF protection (token from {@see Session::csrfToken()})
 * - password and confirmation fields
 * - book subject choices (fieldset of checkboxes)
 *
 * @see self::csrfField()
 * @see self::passwordFields()
 * @see self::subjectChoices()
 */
final class Form
{
    /**
     * This method echoes HTML for a hidden input field containing the CSRF token.
     * This is used to protect against cross-site request forgery (CSRF attacks).
     * {@see Session::csrfToken()} supplies the token.
     *
     * @return void
     * @see Session::csrfToken() for generating the token.
     */
    public static function csrfField(): void
    {
        echo '<input type="hidden" name="csrf" value="' . Text::escape(Session::csrfToken()) . '">';
    }

    /**
     * This method echoes the new password and confirmation fields and shows the password length limits.
     * {@see LoginHandler} validates the password on submission.
     * The minimum is counted in characters and the maximum is counted in bytes.
     *
     * @see LoginHandler::PASSWORD_MIN
     * @see LoginHandler::PASSWORD_MAX
     * @param string $label The password label used to make both field labels.
     * @return void
     */
    public static function passwordFields(string $label): void
    {
        ?>
        <label>
            <?= Text::escape($label) ?> <small>(at least <?= LoginHandler::PASSWORD_MIN ?> characters, up to <?= LoginHandler::PASSWORD_MAX ?> bytes)</small>
            <input name="password" type="password" autocomplete="new-password" minlength="<?= LoginHandler::PASSWORD_MIN ?>" required>
        </label>
        <label>
            Confirm <?= Text::escape(lcfirst($label)) ?>
            <input name="confirm_password" type="password" autocomplete="new-password" minlength="<?= LoginHandler::PASSWORD_MIN ?>" required>
        </label>
        <?php
    }

    /**
     * This method echoes a fieldset of book subject checkboxes and marks previously selected subjects as checked.
     * {@see \Handler\BookHandler::subjectOptions()} supplies the available subjects.
     *
     * @param string $legend The label for the group of checkboxes.
     * @param string $name The form field name before the array brackets.
     * @param array<int, string> $subjects Subject names keyed by ID.
     * @param list<int> $checked The IDs of the subjects to check.
     * @return void
     */
    public static function subjectChoices(string $legend, string $name, array $subjects, array $checked): void
    {
        ?>
        <fieldset>
            <legend><?= Text::escape($legend) ?></legend>
            <div class="choices">
                <?php foreach ($subjects as $subjectId => $subject): ?>
                    <label class="choice">
                        <input type="checkbox" name="<?= Text::escape($name) ?>[]" value="<?= Text::escape($subjectId) ?>"<?= in_array($subjectId, $checked, true) ? ' checked' : '' ?>>
                        <?= Text::escape($subject) ?>
                    </label>
                <?php endforeach ?>
            </div>
        </fieldset>
        <?php
    }
}
