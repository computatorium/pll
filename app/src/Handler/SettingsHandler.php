<?php

namespace Handler;

/**
 * This class stores library settings and manages volunteer selection in kiosk mode.
 * Kiosk selection works with {@see LoginHandler}.
 */
final class SettingsHandler
{
    public const DEFAULT_NAME = 'Prisoner Lending Library';

    private static ?array $settings = null;

    /**
     * This method loads the organization name and kiosk setting once per request.
     * It reads the settings with {@see DataHandler::row()}.
     *
     * @return array The organization name and kiosk display setting.
     */
    public static function settings(): array
    {
        return self::$settings ??= DataHandler::row('SELECT organization_name, kiosk_display FROM instance_settings WHERE instance_id = 1');
    }

    /**
     * This method saves the organization name and kiosk setting. A blank name restores the default name.
     * The default name is {@see self::DEFAULT_NAME}.
     * {@see mb_strlen()} counts the characters in the name.
     *
     * @param string $organizationName The library name, or an empty string to restore the default.
     * @param bool $kioskDisplay Whether the library enables kiosk mode.
     * @return void
     * @throws UserError If the organization name exceeds 100 characters.
     */
    public static function save(string $organizationName, bool $kioskDisplay): void
    {
        if (mb_strlen($organizationName) > 100) {
            throw new UserError('Organization name must be 100 characters or fewer.');
        }

        $sql = 'UPDATE instance_settings SET organization_name = ?, kiosk_display = ? WHERE instance_id = 1';
        DataHandler::run($sql, [$organizationName === '' ? null : $organizationName, $kioskDisplay]);
    }

    /**
     * This method returns whether the library has enabled kiosk mode.
     * It reads the value from {@see self::settings()}.
     *
     * @return bool Whether kiosk mode is enabled.
     */
    public static function kioskMode(): bool
    {
        return (bool) self::settings()['kiosk_display'];
    }

    /**
     * This method queries and returns an array of other volunteers that can be chosen in kiosk mode.
     * The selected volunteer can be changed with {@see self::switchVolunteer()}.
     *
     * @return array An array of volunteers that can be chosen for kiosk mode, excluding the current actor.
     */
    public static function kioskChoices(): array
    {
        $sql = 'SELECT volunteer_id, name, email FROM volunteers WHERE volunteer_id <> ? ORDER BY name, volunteer_id';
        return DataHandler::rows($sql, [LoginHandler::actor()['volunteer_id']]);
    }

    /**
     * This method changes who gets credit for kiosk activity while keeping the same account signed in.
     * The choices come from {@see self::kioskChoices()}, excluding {@see LoginHandler::actor()}.
     *
     * {@see session_regenerate_id()} gives the session a new ID and removes the old ID.
     *
     *
     * @param int|null $volunteerId The volunteer to select, or null when no volunteer is selected.
     * @return array The selected volunteer's ID, name and email.
     * @throws UserError If the selection is missing, unknown or already selected.
     */
    public static function switchVolunteer(?int $volunteerId): array
    {
        $sql = 'SELECT volunteer_id, name, email FROM volunteers WHERE volunteer_id = ? AND volunteer_id <> ?';
        $next = $volunteerId === null ? null : DataHandler::row($sql, [$volunteerId, LoginHandler::actor()['volunteer_id']]);
        if ($next === null) {
            throw new UserError('Select a volunteer from the list.');
        }

        session_regenerate_id(true);
        $_SESSION['kiosk_volunteer_id'] = $next['volunteer_id'];

        return $next;
    }

    /**
     * This method returns the selected volunteer when kiosk mode is enabled and an account is signed in.
     * It clears the stored selection if the volunteer no longer exists.
     * It reads the selection saved by {@see self::switchVolunteer()} when {@see self::kioskMode()} is enabled.
     *
     * @return array|null The volunteer's ID and name, or null when no kiosk volunteer is in use.
     */
    public static function kioskVolunteer(): ?array
    {
        $volunteerId = $_SESSION['kiosk_volunteer_id'] ?? null;
        if (LoginHandler::user() === null || $volunteerId === null || !self::kioskMode()) {
            return null;
        }

        $volunteer = DataHandler::row('SELECT volunteer_id, name FROM volunteers WHERE volunteer_id = ?', [$volunteerId]);
        if ($volunteer === null) {
            unset($_SESSION['kiosk_volunteer_id']);
        }

        return $volunteer;
    }
}
