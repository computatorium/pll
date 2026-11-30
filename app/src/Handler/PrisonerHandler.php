<?php

namespace Handler;

use Util\{Date, Text};

/**
 * This class provides prisoner profiles, placement history, and records of books sent to prisoners.
 *
 * {@see LetterHandler::log()} checks whether a prisoner can receive letters.
 */
final class PrisonerHandler
{
    /** @var string The SQL expression for a prisoner's full name. */
    public const NAME_SQL = "CONCAT(pr.first_name, ' ', pr.last_name)";
    // The latest placement remains the last recorded prison after release.
    /** @var string The most recent placement for each prisoner. */
    public const CURRENT_PLACEMENTS = '(SELECT pl.prisoner_id, pl.prison_id, pl.placed_on
        FROM placements pl
        LEFT JOIN placements later ON later.prisoner_id = pl.prisoner_id AND later.placed_on > pl.placed_on
        WHERE later.prisoner_id IS NULL)';

    /** @var string The shared query for prisoner details, latest placement, and release. */
    private const SUMMARIES = 'SELECT pr.prisoner_id, pr.prisoner_number, pr.system_id, ' . self::NAME_SQL . ' AS name,
            ps.name AS system_name, rl.released_on, cp.prison_id, cp.placed_on + INTERVAL 1 DAY AS first_free_day, lb.label AS prison_label
        FROM prisoners pr
        JOIN prison_systems ps ON ps.system_id = pr.system_id
        LEFT JOIN releases rl ON rl.prisoner_id = pr.prisoner_id
        LEFT JOIN ' . self::CURRENT_PLACEMENTS . ' cp ON cp.prisoner_id = pr.prisoner_id
        LEFT JOIN ' . PrisonHandler::LABELS . ' lb ON lb.prison_id = cp.prison_id';

    /**
     * This method counts prisoners matching a name or prisoner number search.
     * {@see self::searchConditions()} builds a WHERE clause and parameters for a prisoner search.
     *
     * @param string $search The name or prisoner number terms.
     * @return int The number of prisoners that match.
     */
    public static function countPrisoners(string $search): int
    {
        [$where, $params] = self::searchConditions($search);

        return (int) DataHandler::value("SELECT COUNT(*) FROM prisoners pr $where", $params);
    }

    /**
     * This method lists a page of matching prisoners by last name, with prison and release details.
     * {@see self::searchConditions()} builds a WHERE clause and parameters for a prisoner search.
     *
     * @param string $search The name or prisoner number terms.
     * @param int $limit The maximum number of prisoners to return.
     * @param int $offset The number of matching prisoners to skip.
     * @return list<array> The matching prisoner summaries.
     */
    public static function prisoners(string $search, int $limit, int $offset): array
    {
        [$where, $params] = self::searchConditions($search);

        $sql = self::SUMMARIES . " $where ORDER BY pr.last_name, pr.first_name, pr.prisoner_id LIMIT ? OFFSET ?";

        return DataHandler::rows($sql, [...$params, $limit, $offset]);
    }

    /**
     * This method finds a prisoner by ID and adds their earliest placement date and letter eligibility.
     * {@see self::canTransfer()} checks whether today is a valid placement date for an unreleased prisoner.
     *
     * @param int $prisonerId The prisoner to find.
     * @return array|null The prisoner profile, or null if it does not exist.
     */
    public static function find(int $prisonerId): ?array
    {
        $prisoner = DataHandler::row(self::SUMMARIES . ' WHERE pr.prisoner_id = ?', [$prisonerId]);
        if ($prisoner === null) {
            return null;
        }

        return [
            ...$prisoner,
            'first_free_day' => $prisoner['first_free_day'] ?? Date::EARLIEST,
            'can_receive_letters' => $prisoner['released_on'] === null && $prisoner['prison_id'] !== null,
        ];
    }

    /**
     * This method locks the prisoner row for the current transaction.
     * {@see self::transfer()} locks before reading the current placement.
     *
     * @param int $prisonerId The prisoner to lock.
     * @return bool Whether the prisoner exists.
     */
    public static function lock(int $prisonerId): bool
    {
        return DataHandler::value('SELECT prisoner_id FROM prisoners WHERE prisoner_id = ? FOR UPDATE', [$prisonerId]) !== null;
    }

    /**
     * This method checks whether today is a valid placement date for an unreleased prisoner.
     * {@see self::transfer()} records a first placement or transfer for an unreleased prisoner.
     *
     * @param array $prisoner The prisoner profile with release and placement details.
     * @return bool Whether the prisoner can be transferred today.
     */
    public static function canTransfer(array $prisoner): bool
    {
        return $prisoner['released_on'] === null && $prisoner['first_free_day'] <= Date::today();
    }

    /**
     * This method counts copies from unreturned packages shipped to the prisoner.
     * {@see self::booksFrom()} builds the shared SQL for shipped copies filtered by package return status.
     *
     * @param int $prisonerId The prisoner whose held copies are counted.
     * @return int The number of copies held.
     */
    public static function countBooksHeld(int $prisonerId): int
    {
        return (int) DataHandler::value('SELECT COUNT(*) ' . self::booksFrom(false), [$prisonerId]);
    }

    /**
     * This method lists a page of the prisoner's unreturned copies, starting with the latest shipments.
     * {@see self::books()} reads a page of copy details ordered by shipment or return date.
     *
     * @param int $prisonerId The prisoner whose held copies are listed.
     * @param int $limit The maximum number of copies to return.
     * @param int $offset The number of held copies to skip.
     * @return list<array> The held copies with their titles and authors.
     */
    public static function booksHeld(int $prisonerId, int $limit, int $offset): array
    {
        return self::books($prisonerId, false, $limit, $offset);
    }

    /**
     * This method counts copies from the prisoner's returned packages.
     * {@see self::booksFrom()} builds the shared SQL for shipped copies filtered by package return status.
     *
     * @param int $prisonerId The prisoner whose returned copies are counted.
     * @return int The number of copies from returned packages.
     */
    public static function countBooksReturned(int $prisonerId): int
    {
        return (int) DataHandler::value('SELECT COUNT(*) ' . self::booksFrom(true), [$prisonerId]);
    }

    /**
     * This method lists a page of copies sent to the prisoner, starting with the latest returns.
     * {@see self::books()} reads a page of copy details ordered by shipment or return date.
     *
     * @param int $prisonerId The prisoner whose returned copies are listed.
     * @param int $limit The maximum number of copies to return.
     * @param int $offset The number of returned copies to skip.
     * @return list<array> The returned copies with their titles and authors.
     */
    public static function booksReturned(int $prisonerId, int $limit, int $offset): array
    {
        return self::books($prisonerId, true, $limit, $offset);
    }

    /**
     * This method counts a prisoner's recorded placements, including the first one.
     * {@see self::placements()} lists a page of a prisoner's placement dates, prisons, and notes, newest first.
     *
     * @param int $prisonerId The prisoner whose placements are counted.
     * @return int The number of recorded placements.
     */
    public static function countPlacements(int $prisonerId): int
    {
        return (int) DataHandler::value('SELECT COUNT(*) FROM placements WHERE prisoner_id = ?', [$prisonerId]);
    }

    /**
     * This method lists a page of a prisoner's placement dates, prisons, and notes, newest first.
     * {@see self::countPlacements()} counts a prisoner's recorded placements, including the first one.
     *
     * @param int $prisonerId The prisoner whose placements are listed.
     * @param int $limit The maximum number of placements to return.
     * @param int $offset The number of placements to skip.
     * @return list<array> The placement dates, prison names, and notes.
     */
    public static function placements(int $prisonerId, int $limit, int $offset): array
    {
        $sql = 'SELECT pl.placed_on, p.name AS prison, pl.notes
            FROM placements pl
            JOIN prisons p ON p.prison_id = pl.prison_id
            WHERE pl.prisoner_id = ?
            ORDER BY pl.placed_on DESC
            LIMIT ? OFFSET ?';

        return DataHandler::rows($sql, [$prisonerId, $limit, $offset]);
    }

    /**
     * This method returns the other prisons in the same prison system, keyed by prison ID.
     * {@see self::transfer()} records a first placement or transfer for an unreleased prisoner.
     * {@link https://www.php.net/manual/en/function.array-column.php array_column()} keys the prison rows by ID.
     *
     * @param array $prisoner The prisoner profile with the system and current prison IDs.
     * @return array<int, array> The possible destinations keyed by prison ID.
     */
    public static function destinations(array $prisoner): array
    {
        // A prisoner without a recorded placement can be placed at any prison in the system.
        $sql = 'SELECT prison_id, name FROM prisons WHERE system_id = ? AND NOT (prison_id <=> ?) ORDER BY name';

        return array_column(DataHandler::rows($sql, [$prisoner['system_id'], $prisoner['prison_id']]), null, 'prison_id');
    }

    /**
     * This method records a first placement or transfer for an unreleased prisoner.
     * A transfer must follow the last placement and cannot be dated in the future.
     * {@see self::destinations()} returns the other prisons in the same prison system, keyed by prison ID.
     * {@link https://www.php.net/manual/en/function.mb-strlen.php mb_strlen()} checks the notes length in characters.
     *
     * @param int $prisonerId The prisoner being placed or transferred.
     * @param int|null $prisonId The selected destination ID, if any.
     * @param string $placedOn The submitted placement date.
     * @param string $notes The optional placement notes.
     * @return void
     * @throws UserError If the prisoner, destination, date, or notes are invalid.
     */
    public static function transfer(int $prisonerId, ?int $prisonId, string $placedOn, string $notes): void
    {
        DataHandler::transaction(function () use ($prisonerId, $prisonId, $placedOn, $notes) {
            self::lock($prisonerId);

            $prisoner = self::find($prisonerId) ?? throw new UserError('Prisoner not found.');
            if ($prisoner['released_on'] !== null) {
                throw new UserError("Cannot transfer {$prisoner['name']} because they have been released.");
            }
            if ($prisonId === null || !isset(self::destinations($prisoner)[$prisonId])) {
                throw new UserError($prisoner['prison_id'] === null
                    ? 'Choose a prison in the same prison system.'
                    : 'Choose a different prison in the same prison system.');
            }

            if (mb_strlen($notes) > Text::NOTES_MAX) {
                throw new UserError('Notes must be ' . Text::NOTES_MAX . ' characters or fewer.');
            }
            $dateProblem = Date::problem($placedOn, $prisoner['first_free_day']);
            if ($dateProblem !== null) {
                throw new UserError($dateProblem);
            }

            $sql = 'INSERT INTO placements (prisoner_id, placed_on, prison_id, notes) VALUES (?, ?, ?, ?)';
            DataHandler::run($sql, [$prisonerId, $placedOn, $prisonId, $notes]);
        });
    }

    /**
     * This method builds a WHERE clause and parameters for a prisoner search.
     * Commas and whitespace separate terms. Each term must match part of a name or prisoner number.
     * {@link https://www.php.net/manual/en/function.preg-split.php preg_split()} discards empty terms.
     * {@see self::prisoners()} lists a page of matching prisoners by last name, with prison and release details.
     *
     * @param string $search The name or prisoner number terms.
     * @return array{0: string, 1: list<string>}
     */
    private static function searchConditions(string $search): array
    {
        $words = preg_split('/[\s,]+/', $search, -1, PREG_SPLIT_NO_EMPTY);

        $conditions = [];
        $params = [];
        foreach ($words as $word) {
            $conditions[] = '(pr.first_name LIKE ? OR pr.last_name LIKE ? OR pr.prisoner_number LIKE ?)';
            array_push($params, ...array_fill(0, 3, Text::like($word)));
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }

    /**
     * This method reads a page of copy details ordered by shipment or return date.
     * {@see self::booksFrom()} builds the shared SQL for shipped copies filtered by package return status.
     *
     * @param int $prisonerId The prisoner whose packages are searched.
     * @param bool $returned Whether to list returned copies or copies still held.
     * @param int $limit The maximum number of copies to return.
     * @param int $offset The number of matching copies to skip.
     * @return list<array> The matching copies with their titles and authors.
     */
    private static function books(int $prisonerId, bool $returned, int $limit, int $offset): array
    {
        $newestFirst = $returned ? 'r.returned_on' : 's.shipped_on';

        $sql = 'SELECT c.copy_id, w.title, w.authors ' . self::booksFrom($returned) . " ORDER BY $newestFirst DESC, c.copy_id LIMIT ? OFFSET ?";

        return DataHandler::rows($sql, [$prisonerId, $limit, $offset]);
    }

    /**
     * This method builds the shared SQL for shipped copies filtered by package return status.
     * {@see self::books()} reads a page of copy details ordered by shipment or return date.
     *
     * @param bool $returned Whether to match returned copies or copies still held.
     * @return string The joins and filters shared by the count and list queries.
     */
    private static function booksFrom(bool $returned): string
    {
        $returnedTest = $returned ? 'IS NOT NULL' : 'IS NULL';

        return "FROM letters l
            JOIN packages pk ON pk.letter_id = l.letter_id
            JOIN shipments s ON s.package_id = pk.package_id
            LEFT JOIN returns r ON r.package_id = pk.package_id
            JOIN package_items i ON i.package_id = pk.package_id
            JOIN copies c ON c.copy_id = i.copy_id
            JOIN editions e ON e.edition_id = c.edition_id
            JOIN " . BookHandler::WORKS . " w ON w.work_id = e.work_id
            WHERE l.prisoner_id = ? AND r.package_id $returnedTest";
    }
}
