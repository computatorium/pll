<?php

namespace Handler;

use Util\{Date, Isbn, Text};

/**
 * This class contains methods for handling books, editions, and copies in the system.
 * It includes methods for importing, finding, and managing editions and copies, as well as validating their weights and conditions.
 * {@see BookHandler::COPY_STATUS} derives inventory status from the discard and package records.
 *
 * @see BookHandler::importEdition() for importing an edition from Open Library.
 */
final class BookHandler
{
    /** @var list<string> The conditions accepted for donated copies. */
    public const CONDITIONS = ['new', 'good', 'worn', 'highlighted'];
    /** @var string The condition selected on the donation form. */
    public const DEFAULT_CONDITION = 'good';
    /** @var list<string> The standard reasons for a discard. */
    public const DISCARD_REASONS = ['Water damage', 'Too worn', 'Missing pages', self::OTHER_REASON];
    /** @var array<string, string> The labels for derived copy statuses. */
    public const COPY_STATUSES = ['shelf' => 'On shelf', 'packed' => 'Packed', 'shipped' => 'Shipped', 'discarded' => 'Discarded'];
    /** @var float The lightest allowed edition weight in ounces. */
    public const MIN_WEIGHT_OZ = 0.5;
    /** @var int The heaviest allowed edition weight in ounces. */
    public const MAX_WEIGHT_OZ = 400;
    /** @var string The work details with author names in alphabetical order. */
    public const WORKS = "(SELECT w.work_id, w.ol_key, w.title, w.first_published, w.has_maps,
            (SELECT GROUP_CONCAT(a.name ORDER BY a.name SEPARATOR ', ')
                FROM work_authors wa
                JOIN authors a ON a.author_id = wa.author_id
                WHERE wa.work_id = w.work_id) AS authors
        FROM works w)";
    /** @var string The current status of each copy based on discards and packages. */
    public const COPY_STATUS = "(SELECT c.copy_id,
            CASE
                WHEN EXISTS (SELECT 1 FROM discards d WHERE d.copy_id = c.copy_id) THEN 'discarded'
                WHEN EXISTS (SELECT 1 FROM package_items i
                    JOIN " . PackageHandler::UNRETURNED . " up ON up.package_id = i.package_id
                    JOIN shipments s ON s.package_id = i.package_id
                    WHERE i.copy_id = c.copy_id) THEN 'shipped'
                WHEN EXISTS (SELECT 1 FROM package_items i
                    JOIN " . PackageHandler::UNRETURNED . " up ON up.package_id = i.package_id
                    WHERE i.copy_id = c.copy_id) THEN 'packed'
                ELSE 'shelf'
            END AS status
        FROM copies c)";

    /** @var string The discard choice that requires a separate reason. */
    private const OTHER_REASON = 'Other';

    /** @var string The shared joins for the inventory list and count queries. */
    private const COPIES_FROM = 'FROM copies c
        JOIN ' . self::COPY_STATUS . ' cs ON cs.copy_id = c.copy_id
        JOIN editions e ON e.edition_id = c.edition_id
        JOIN works w ON w.work_id = e.work_id
        LEFT JOIN discards d ON d.copy_id = c.copy_id';

    /** @var string The shared edition and work details for catalog lookups. */
    private const EDITION_DETAILS = 'SELECT e.edition_id, e.work_id, e.isbn, e.ol_key, e.format, e.weight_oz,
            w.title, w.ol_key AS work_key, w.authors
        FROM editions e
        JOIN ' . self::WORKS . ' w ON w.work_id = e.work_id';

    /**
     * This method turns an ISBN or Open Library ID or URL into a catalog key.
     * {@see Isbn::normalize()} checks ISBNs before Open Library IDs.
     *
     * @param string $typed The ISBN, Open Library ID, or URL entered by the user.
     * @return string|null The normalized catalog key, or null if the input is invalid.
     */
    public static function catalogKey(string $typed): ?string
    {
        return Isbn::normalize($typed) ?? OpenLibraryHandler::id($typed);
    }

    /**
     * This method returns a weight in ounces within the allowed range and precision, or null.
     * {@see BookHandler::saveWeight()} uses this to validate the entered weight.
     * {@link https://www.php.net/manual/en/function.round.php round()} checks whether the value fits the stored precision.
     *
     * @param string $text The weight entered in ounces.
     * @return float|null The valid weight, or null if the input is invalid.
     */
    public static function validWeightOunces(string $text): ?float
    {
        if (!is_numeric($text)) {
            return null;
        }

        $ounces = (float) $text;
        $fitsLimits = $ounces >= self::MIN_WEIGHT_OZ && $ounces <= self::MAX_WEIGHT_OZ;
        return $fitsLimits && $ounces === round($ounces, 1) ? $ounces : null;
    }

    /**
     * This method finds an edition in the database using either an ISBN or an Open Library ID (OLID).
     * {@see BookHandler::editionByKeys()} performs the catalog lookup.
     * {@link https://www.php.net/manual/en/function.ctype-digit.php ctype_digit()} identifies an ISBN by its digits.
     * @param string $key The ISBN or Open Library ID of the edition to find.
     * @return array|null The edition details if found, or null if not found.
     */
    public static function findEdition(string $key): ?array
    {
        return ctype_digit($key) ? self::editionByKeys($key, null) : self::editionByKeys(null, $key);
    }

    /**
     * This method imports an edition from Open Library using the provided key (ISBN or OLID).
     * If it does not exist, it saves the edition to the database.
     * {@see BookHandler::saveEdition()} stores a new edition and its work.
     *
     * @see OpenLibraryHandler::fetchEdition() for fetching edition details from Open Library.
     * @param string $key The ISBN or Open Library ID of the edition to import.
     * @param string|null $workKey The selected Open Library work ID, if the edition comes from the picker.
     * @return array The edition details from the library database after import.
     * @throws UserError if the edition cannot be imported or if there is a mismatch with existing data.
     */
    public static function importEdition(string $key, ?string $workKey = null): array
    {
        // Fetch the edition detail
        $book = OpenLibraryHandler::fetchEdition($key)
            ?? throw new UserError('Edition not found in Open Library. Check the ISBN or edition ID.');

        if ($workKey !== null && $book['work_key'] !== $workKey) {
            throw new UserError('Open Library links this edition to a different book. Choose another edition.');
        }

        try {
            return self::saveEdition($book);
        } catch (\PDOException $problem) {
            if (!DataHandler::isDuplicateKey($problem)) {
                throw $problem;
            }

            // An import for another work may claim the same edition key while this one is saving.
            return self::saveEdition($book);
        }
    }

    /**
     * This method validates and saves the weight in ounces for an edition.
     * {@see BookHandler::validWeightOunces()} checks the range and precision.
     *
     * @param int $editionId The edition whose weight is saved.
     * @param string $text The entered weight in ounces.
     * @return void
     * @throws UserError If the input is not numeric, is out of range, or has more than one decimal place.
     */
    public static function saveWeight(int $editionId, string $text): void
    {
        $ounces = self::validWeightOunces($text);
        if ($ounces === null) {
            throw new UserError('Enter ' . self::MIN_WEIGHT_OZ . ' to ' . self::MAX_WEIGHT_OZ . ' oz with at most one decimal place.');
        }

        DataHandler::run('UPDATE editions SET weight_oz = ? WHERE edition_id = ?', [$ounces, $editionId]);
    }

    /**
     * This method returns the subject names assigned to a work in alphabetical order.
     * {@see BookHandler::addCopy()} checks these before assigning subjects.
     *
     * @param int $workId The work whose subjects are listed.
     * @return list<string> The assigned subject names.
     */
    public static function subjects(int $workId): array
    {
        $sql = 'SELECT su.name FROM work_subjects ws JOIN subjects su ON su.subject_id = ws.subject_id
            WHERE ws.work_id = ? ORDER BY su.name';
        return DataHandler::column($sql, [$workId]);
    }

    /**
     * This method returns all subject names in alphabetical order, keyed by subject ID.
     * {@see BookHandler::addCopy()} validates selected subjects against these options.
     * {@link https://www.php.net/manual/en/function.array-column.php array_column()} keys the names by subject ID.
     *
     * @return array<int, string> The subject names keyed by ID.
     */
    public static function subjectOptions(): array
    {
        return array_column(DataHandler::rows('SELECT subject_id, name FROM subjects ORDER BY name'), 'name', 'subject_id');
    }

    /**
     * This method adds a copy and returns its ID. It assigns the selected subjects if the work has none.
     * {@see BookHandler::subjects()} checks whether the work needs subjects.
     * {@link https://www.php.net/manual/en/function.array-diff.php array_diff()} finds subject IDs outside the available choices.
     *
     * @param array $edition The catalog edition and its work ID.
     * @param string $condition The selected condition of the donated copy.
     * @param string $notes The optional notes about the copy.
     * @param list<int> $subjectIds The selected subject IDs.
     * @return int The new copy ID.
     * @throws UserError If the condition, notes, or subjects fail validation.
     */
    public static function addCopy(array $edition, string $condition, string $notes, array $subjectIds): int
    {
        if (!in_array($condition, self::CONDITIONS, true)) {
            throw new UserError('Choose a condition.');
        }
        if (mb_strlen($notes) > Text::NOTES_MAX) {
            throw new UserError('Notes can be up to ' . Text::NOTES_MAX . ' characters.');
        }
        if (array_diff($subjectIds, array_keys(self::subjectOptions())) !== []) {
            throw new UserError('Some subjects are unavailable. Choose from the current list.');
        }

        return DataHandler::transaction(function () use ($edition, $condition, $notes, $subjectIds) {
            DataHandler::value('SELECT work_id FROM works WHERE work_id = ? FOR UPDATE', [$edition['work_id']]);

            if (self::subjects($edition['work_id']) === []) {
                if ($subjectIds === []) {
                    throw new UserError('Choose at least one subject.');
                }

                foreach ($subjectIds as $subjectId) {
                    DataHandler::run('INSERT INTO work_subjects (work_id, subject_id) VALUES (?, ?)', [$edition['work_id'], $subjectId]);
                }
            }

            $sql = 'INSERT INTO copies (edition_id, `condition`, notes, received_on) VALUES (?, ?, ?, ?)';
            DataHandler::run($sql, [$edition['edition_id'], $condition, $notes, Date::today()]);
            return DataHandler::lastId();
        });
    }

    /**
     * This method returns the five most recently added copies by copy ID.
     * {@see DataHandler::rows()} returns the matching copies.
     *
     * @return list<array> The recent copies with their conditions and titles.
     */
    public static function recentCopies(): array
    {
        return DataHandler::rows('SELECT c.copy_id, c.`condition`, w.title ' . self::COPIES_FROM . ' ORDER BY c.copy_id DESC LIMIT 5');
    }

    /**
     * This method counts copies that match the title or ISBN search and optional status.
     * {@see BookHandler::copyFilter()} builds the shared search conditions.
     *
     * @param string $search The title fragment or ISBN.
     * @param string $status The copy status, or an empty string for all statuses.
     * @return int The number of matching copies.
     */
    public static function countCopies(string $search, string $status): int
    {
        [$where, $params] = self::copyFilter($search, $status);
        return (int) DataHandler::value('SELECT COUNT(*) ' . self::COPIES_FROM . " $where", $params);
    }

    /**
     * This method returns one page of matching copies in descending copy ID order.
     * {@see BookHandler::countCopies()} counts the same filtered results.
     *
     * @param string $search The title fragment or ISBN.
     * @param string $status The copy status, or an empty string for all statuses.
     * @param int $limit The maximum number of copies to return.
     * @param int $offset The number of matching copies to skip.
     * @return list<array> The matching copies and their status details.
     */
    public static function copies(string $search, string $status, int $limit, int $offset): array
    {
        [$where, $params] = self::copyFilter($search, $status);
        $sql = 'SELECT c.copy_id, c.`condition`, w.title, cs.status, d.reason, d.discarded_on '
            . self::COPIES_FROM . " $where ORDER BY c.copy_id DESC LIMIT ? OFFSET ?";
        return DataHandler::rows($sql, [...$params, $limit, $offset]);
    }

    /**
     * This method finds a copy by ID with its catalog details and any current discard.
     * {@see DataHandler::row()} returns the copy and catalog details.
     *
     * @param int $copyId The copy to find.
     * @return array|null The copy and its details, or null if it does not exist.
     */
    public static function findCopy(int $copyId): ?array
    {
        $sql = 'SELECT c.copy_id, c.`condition`, c.received_on, c.notes, cs.status, d.reason, d.discarded_on,
                e.isbn, e.format, e.weight_oz, w.work_id, w.title, w.first_published, w.has_maps, w.ol_key, w.authors
            FROM copies c
            JOIN ' . self::COPY_STATUS . ' cs ON cs.copy_id = c.copy_id
            JOIN editions e ON e.edition_id = c.edition_id
            JOIN ' . self::WORKS . ' w ON w.work_id = e.work_id
            LEFT JOIN discards d ON d.copy_id = c.copy_id
            WHERE c.copy_id = ?';
        return DataHandler::row($sql, [$copyId]);
    }

    /**
     * This method returns the copy's previous discards in reverse order of restoration.
     * {@see BookHandler::restore()} records entries in this history.
     *
     * @param int $copyId The copy whose discard history is listed.
     * @return list<array> The archived discards with restoration dates and volunteer names.
     */
    public static function discardHistory(int $copyId): array
    {
        $sql = 'SELECT rd.discarded_on, rd.reason, rd.restored_on, v.name
            FROM restored_discards rd
            JOIN volunteers v ON v.volunteer_id = rd.restored_by
            WHERE rd.copy_id = ?
            ORDER BY rd.restore_number DESC';
        return DataHandler::rows($sql, [$copyId]);
    }

    /**
     * This method lists packages that contained the copy, with any shipment and return dates.
     * {@see PackageHandler} manages the packages in this history.
     *
     * @param int $copyId The copy whose package history is listed.
     * @return list<array> The packages with their packing, shipment, and return dates.
     */
    public static function packageHistory(int $copyId): array
    {
        $sql = 'SELECT pk.package_id, pk.packed_on, s.shipped_on, r.returned_on
            FROM package_items i
            JOIN packages pk ON pk.package_id = i.package_id
            LEFT JOIN shipments s ON s.package_id = pk.package_id
            LEFT JOIN returns r ON r.package_id = pk.package_id
            WHERE i.copy_id = ?
            ORDER BY pk.packed_on DESC, pk.package_id DESC';
        return DataHandler::rows($sql, [$copyId]);
    }

    /**
     * This method returns the reason a copy cannot be discarded, or null if it is on the shelf.
     * {@see BookHandler::discard()} uses this check before recording a discard.
     *
     * @param string $status The current status of the copy.
     * @return string|null The reason the discard is unavailable, or null if it is allowed.
     */
    public static function discardProblem(string $status): ?string
    {
        if ($status === 'shelf') {
            return null;
        }
        if ($status === 'discarded') {
            return 'Copy already discarded. Choose "Restore copy" on the book page.';
        }
        return 'This copy is ' . strtolower(self::COPY_STATUSES[$status]) . '. Only copies on the shelf can be discarded.';
    }

    /**
     * This method locks copy rows in ascending ID order for the current transaction.
     * {@see PackageHandler::pack()} uses the same order as the other copy updates.
     * {@link https://www.php.net/manual/en/function.sort.php sort()} orders the IDs numerically.
     *
     * @param list<int> $copyIds The copies to lock.
     * @return void
     */
    public static function lockCopies(array $copyIds): void
    {
        sort($copyIds, SORT_NUMERIC);

        foreach ($copyIds as $copyId) {
            DataHandler::value('SELECT copy_id FROM copies WHERE copy_id = ? FOR UPDATE', [$copyId]);
        }
    }

    /**
     * This method records a discard for today after checking the reason and that the copy is on the shelf.
     * {@see BookHandler::discardProblem()} checks whether the copy can be discarded.
     * {@link https://www.php.net/manual/en/function.mb-strlen.php mb_strlen()} counts characters in a custom reason.
     *
     * @param int $copyId The copy to discard.
     * @param string $reason The selected discard reason.
     * @param string $otherReason The custom discard reason if the selected reason is Other.
     * @return void
     * @throws UserError If the reason is invalid or the copy cannot be discarded.
     */
    public static function discard(int $copyId, string $reason, string $otherReason): void
    {
        if (!in_array($reason, self::DISCARD_REASONS, true)) {
            throw new UserError('Choose a discard reason.');
        }
        if ($reason === self::OTHER_REASON) {
            if ($otherReason === '') {
                throw new UserError('Enter the other reason.');
            }
            if (mb_strlen($otherReason) > Text::NOTES_MAX) {
                throw new UserError('Other reason can be up to ' . Text::NOTES_MAX . ' characters.');
            }
            $reason = $otherReason;
        }

        DataHandler::transaction(function () use ($copyId, $reason) {
            self::lockCopies([$copyId]);

            $status = DataHandler::value('SELECT cs.status FROM ' . self::COPY_STATUS . ' cs WHERE cs.copy_id = ?', [$copyId])
                ?? throw new UserError('Copy not found.');
            $problem = self::discardProblem($status);
            if ($problem !== null) {
                throw new UserError($problem);
            }

            self::discardCopy($copyId, Date::today(), $reason);
        });
    }

    /**
     * This method records a discard with the date and reason supplied by the caller.
     * {@see PackageHandler::recordReturn()} also records discards for returned copies.
     *
     * @param int $copyId The locked copy to discard.
     * @param string $discardedOn The discard date.
     * @param string $reason The recorded reason.
     * @return void
     */
    public static function discardCopy(int $copyId, string $discardedOn, string $reason): void
    {
        DataHandler::run('INSERT INTO discards (copy_id, discarded_on, reason) VALUES (?, ?, ?)', [$copyId, $discardedOn, $reason]);
    }

    /**
     * This method moves the active discard to the copy's history and records who restored it.
     * {@see BookHandler::discardHistory()} returns the archived discard.
     *
     * @param int $copyId The discarded copy to restore.
     * @param int $volunteerId The volunteer who restores the copy.
     * @return void
     * @throws UserError If the copy has no active discard.
     */
    public static function restore(int $copyId, int $volunteerId): void
    {
        DataHandler::transaction(function () use ($copyId, $volunteerId) {
            self::lockCopies([$copyId]);

            $discard = DataHandler::row('SELECT discarded_on, reason FROM discards WHERE copy_id = ?', [$copyId]);
            if ($discard === null) {
                throw new UserError('Only discarded copies can be restored.');
            }

            $sql = 'SELECT COALESCE(MAX(restore_number), 0) + 1 FROM restored_discards WHERE copy_id = ?';
            $restoreNumber = (int) DataHandler::value($sql, [$copyId]);

            $sql = 'INSERT INTO restored_discards (copy_id, restore_number, discarded_on, reason, restored_on, restored_by)
                VALUES (?, ?, ?, ?, ?, ?)';
            DataHandler::run($sql, [$copyId, $restoreNumber, $discard['discarded_on'], $discard['reason'], Date::today(), $volunteerId]);
            DataHandler::run('DELETE FROM discards WHERE copy_id = ?', [$copyId]);
        });
    }

    /**
     * This method builds the filter for a partial title or exact ISBN, with an optional status.
     * {@see BookHandler::copies()} uses these conditions to search inventory.
     *
     * @param string $search The title fragment or ISBN.
     * @param string $status The copy status, or an empty string for all statuses.
     * @return array{string, list<string|null>} The SQL conditions and their bound values.
     */
    private static function copyFilter(string $search, string $status): array
    {
        $where = 'WHERE (w.title LIKE ? OR e.isbn = ?)';
        $params = [Text::like($search), Isbn::normalize($search)];

        if ($status !== '') {
            $where .= ' AND cs.status = ?';
            $params[] = $status;
        }

        return [$where, $params];
    }

    /**
     * This method looks up an edition by Open Library ID first and falls back to ISBN.
     * {@see BookHandler::editionWhere()} performs each lookup.
     *
     * @param string|null $isbn The normalized ISBN, if available.
     * @param string|null $olKey The Open Library edition ID, if available.
     * @return array|null The matching edition, or null if neither key matches.
     */
    private static function editionByKeys(?string $isbn, ?string $olKey): ?array
    {
        $edition = $olKey === null ? null : self::editionWhere('e.ol_key', $olKey);
        return $edition ?? ($isbn === null ? null : self::editionWhere('e.isbn', $isbn));
    }

    /**
     * This method looks up an edition and its work by the chosen edition key column.
     * {@see DataHandler::row()} returns the matching edition.
     *
     * @param string $column The qualified ISBN or Open Library ID column name.
     * @param string $value The normalized key to match.
     * @return array|null The matching edition and work details, or null if no row matches.
     */
    private static function editionWhere(string $column, string $value): ?array
    {
        return DataHandler::row(self::EDITION_DETAILS . " WHERE $column = ?", [$value]);
    }

    /**
     * This method saves the imported edition, its work, and its author links in one transaction.
     * {@see DataHandler::transaction()} keeps the catalog inserts together.
     *
     * @param array $book The normalized edition details from Open Library.
     * @return array The new or matching local edition.
     * @throws UserError If either edition key conflicts with an existing catalog entry.
     */
    private static function saveEdition(array $book): array
    {
        $editionId = DataHandler::transaction(function () use ($book) {
            // LAST_INSERT_ID() returns the work ID for both new and existing works.
            $sql = 'INSERT INTO works (ol_key, title, has_maps) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE work_id = LAST_INSERT_ID(work_id)';
            DataHandler::run($sql, [$book['work_key'], $book['title'], $book['has_maps']]);
            $workId = DataHandler::lastId();

            $sql = self::EDITION_DETAILS . ' WHERE e.ol_key = ?';
            if ($book['isbns'] !== []) {
                $sql .= ' OR e.isbn IN (' . DataHandler::placeholders($book['isbns']) . ')';
            }

            $matches = DataHandler::rows($sql, [$book['edition_key'], ...$book['isbns']]);
            $editionConflict = 'The catalog and Open Library link this ISBN or edition ID to different editions. Check both identifiers.';
            if (count($matches) > 1) {
                throw new UserError($editionConflict);
            }

            $found = $matches[0] ?? null;
            if ($found !== null) {
                if ($found['work_key'] !== $book['work_key']) {
                    throw new UserError('The catalog and Open Library link this edition to different books. Check the ISBN or edition ID.');
                }
                if (($found['isbn'] !== null && $book['isbns'] !== [] && !in_array($found['isbn'], $book['isbns'], true))
                    || ($book['edition_key'] !== null && ($found['ol_key'] ?? $book['edition_key']) !== $book['edition_key'])) {
                    throw new UserError($editionConflict);
                }

                $isbn = $found['isbn'] ?? $book['isbn'];
                $olKey = $found['ol_key'] ?? $book['edition_key'];
                if ($isbn !== $found['isbn'] || $olKey !== $found['ol_key']) {
                    DataHandler::run('UPDATE editions SET isbn = ?, ol_key = ? WHERE edition_id = ?', [$isbn, $olKey, $found['edition_id']]);
                }

                return $found['edition_id'];
            }

            if ($book['has_maps']) {
                DataHandler::run('UPDATE works SET has_maps = TRUE WHERE work_id = ?', [$workId]);
            }

            $sql = 'INSERT INTO editions (work_id, isbn, ol_key, format, weight_oz) VALUES (?, ?, ?, ?, ?)';
            DataHandler::run($sql, [$workId, $book['isbn'], $book['edition_key'], $book['format'], self::validWeightOunces((string) $book['weight_oz'])]);
            $editionId = DataHandler::lastId();

            foreach ($book['authors'] as $authorKey => $name) {
                $sql = 'INSERT INTO authors (ol_key, name) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE author_id = LAST_INSERT_ID(author_id)';
                DataHandler::run($sql, [$authorKey, $name]);
                DataHandler::run('INSERT IGNORE INTO work_authors (work_id, author_id) VALUES (?, ?)', [$workId, DataHandler::lastId()]);
            }

            return $editionId;
        });

        return DataHandler::row(self::EDITION_DETAILS . ' WHERE e.edition_id = ?', [$editionId]);
    }
}
