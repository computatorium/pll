<?php

namespace Handler;

use Util\{Date, Text};
use Util\Http\Request;

/**
 * This class handles picking copies, packing, shipping, and recording returns.
 * It checks the prison's restrictions and systemwide book bans before copies are sent.
 *
 * {@see PrisonHandler::restrictions()} supplies restrictions for package review.
 */
final class PackageHandler
{
    /** @var array<string, string> The restriction changes a volunteer can request when recording a return. */
    public const RESTRICTION_CHANGES = ['add' => 'Add restriction', 'update' => 'Change limit'];
    /** @var string The packages that have no recorded return. */
    public const UNRETURNED = '(SELECT pk.*
        FROM packages pk
        WHERE NOT EXISTS (SELECT 1 FROM returns r WHERE r.package_id = pk.package_id))';

    /** @var string The recorded reason for a copy discarded after a package return. */
    private const DISCARD_REASON = 'Returned by prison';
    /** @var string The message for a package that no longer exists. */
    private const PACKAGE_GONE = 'Package not found. Return to Packages.';
    /** @var string The message for a letter that no longer exists. */
    private const LETTER_GONE = 'Letter not found. Return to the letter list.';
    /** @var string The message for address or contents changes after shipment. */
    private const SHIPPED = 'This package has shipped. Its address and contents are locked.';
    /** @var string The joins that associate packages with their letters and prisoners. */
    private const PACKAGE_JOINS = 'FROM packages pk
        JOIN letters l ON l.letter_id = pk.letter_id
        JOIN prisoners pr ON pr.prisoner_id = l.prisoner_id';
    /** @var string The status derived from a package's shipment and return. */
    private const STATUS_CASE = "CASE
            WHEN r.package_id IS NOT NULL THEN 'returned'
            WHEN s.package_id IS NOT NULL THEN 'shipped'
            ELSE 'packed'
        END";
    /** @var string The join that identifies a copy's edition and work. */
    private const COPY_EDITION_JOINS = 'FROM copies c JOIN editions e ON e.edition_id = c.edition_id';
    /** @var string The fields used to display and review a copy. */
    private const COPY_DETAILS = 'c.copy_id, c.`condition`, e.work_id, e.format, e.weight_oz, w.title, w.has_maps, w.authors';
    /** @var string The joins for copy, edition, and work details. */
    private const COPY_JOINS = self::COPY_EDITION_JOINS . '
        JOIN ' . BookHandler::WORKS . ' w ON w.work_id = e.work_id';
    /** @var array The review fields for a package that has shipped. */
    private const NOT_PACKED = [
        'review_prison' => null,
        'restrictions' => [],
        'problems' => [],
        'has_banned' => false,
        'needs_review' => false,
        'unavailable' => null,
        'next_action' => null,
        'review_fingerprint' => null,
    ];

    /**
     * This method counts packages that match the prisoner name and packing month filters.
     * {@see self::packageFilter()} builds the query filter and parameters for a prisoner name and optional packing month.
     *
     * @param string $search The prisoner name filter.
     * @param string $month The packing month as YYYY-MM, or an empty string for any month.
     * @return int The number of matching packages.
     */
    public static function countPackages(string $search, string $month): int
    {
        [$where, $params] = self::packageFilter($search, $month);

        return (int) DataHandler::value('SELECT COUNT(*) ' . self::PACKAGE_JOINS . " WHERE $where", $params);
    }

    /**
     * This method returns a page of matching packages with their statuses and copy counts.
     * {@see self::packageFilter()} builds the query filter and parameters for a prisoner name and optional packing month.
     *
     * @param string $search The prisoner name filter.
     * @param string $month The packing month as YYYY-MM, or an empty string for any month.
     * @param int $limit The maximum number of packages to return.
     * @param int $offset The number of matching packages to skip.
     * @return list<array> The matching package summaries.
     */
    public static function packages(string $search, string $month, int $limit, int $offset): array
    {
        [$where, $params] = self::packageFilter($search, $month);

        $sql = 'SELECT pk.package_id, ' . PrisonerHandler::NAME_SQL . ' AS prisoner, ' . self::STATUS_CASE . " AS status,
                (SELECT COUNT(*) FROM package_items i WHERE i.package_id = pk.package_id) AS copy_count
            " . self::PACKAGE_JOINS . "
            LEFT JOIN shipments s ON s.package_id = pk.package_id
            LEFT JOIN returns r ON r.package_id = pk.package_id
            WHERE $where
            ORDER BY pk.package_id DESC
            LIMIT ? OFFSET ?";

        return DataHandler::rows($sql, array_merge($params, [$limit, $offset]));
    }

    /**
     * This method lists unshipped packages and their destinations for a prisoner.
     * {@see PrisonerHandler::transfer()} records a first placement or transfer for an unreleased prisoner.
     *
     * @param int $prisonerId The prisoner whose packages to list.
     * @return list<array> The unshipped packages and their destinations.
     */
    public static function unshippedFor(int $prisonerId): array
    {
        $sql = 'SELECT pk.package_id, pk.prison_id, p.name AS prison
            FROM packages pk
            JOIN letters l ON l.letter_id = pk.letter_id
            JOIN prisons p ON p.prison_id = pk.prison_id
            WHERE l.prisoner_id = ? AND NOT EXISTS (SELECT 1 FROM shipments s WHERE s.package_id = pk.package_id)
            ORDER BY pk.packed_on DESC, pk.package_id DESC';

        return DataHandler::rows($sql, [$prisonerId]);
    }

    /**
     * This method finds a package with its destination, copies, shipment, and return details.
     * For unshipped packages, it compares the destination with the current prison and adds review details.
     * {@see self::review()} reviews a packed package against the receiving prison's restrictions and bans.
     *
     * @param int $packageId The package to look up.
     * @return array|null The package details, or null if missing.
     */
    public static function find(int $packageId): ?array
    {
        $sql = 'SELECT pk.package_id, pk.prison_id, pk.packed_on, l.prisoner_id,
                ' . PrisonerHandler::NAME_SQL . " AS prisoner, v.name AS packer, lb.label AS destination,
                rl.released_on, s.shipped_on, r.returned_on,
                COALESCE(t.label, '') AS return_reason, COALESCE(r.notes, '') AS return_notes, " . self::STATUS_CASE . " AS status
            " . self::PACKAGE_JOINS . "
            JOIN volunteers v ON v.volunteer_id = pk.volunteer_id
            JOIN " . PrisonHandler::LABELS . " lb ON lb.prison_id = pk.prison_id
            LEFT JOIN releases rl ON rl.prisoner_id = pr.prisoner_id
            LEFT JOIN shipments s ON s.package_id = pk.package_id
            LEFT JOIN returns r ON r.package_id = pk.package_id
            LEFT JOIN restriction_types t ON t.restriction_id = r.restriction_id
            WHERE pk.package_id = ?";
        $package = DataHandler::row($sql, [$packageId]);
        if ($package === null) {
            return null;
        }

        $currentPrisonId = $package['released_on'] === null ? PrisonHandler::currentPrisonId($package['prisoner_id']) : null;
        $package['current_prison_id'] = $currentPrisonId;
        $package['address_changed'] = $package['status'] === 'packed' && $currentPrisonId !== null && $currentPrisonId !== $package['prison_id'];
        $package['copies'] = self::copies($packageId);

        return array_merge($package, $package['status'] === 'packed' ? self::review($package) : self::NOT_PACKED);
    }

    /**
     * This method records a shipment after checking the address and any required approval.
     * {@see self::shippablePackage()} loads a packed package and checks whether it can proceed to an address update or shipment.
     *
     * @param int $packageId The package to mark shipped.
     * @param int|null $prisonId The prison displayed for review, if available.
     * @param bool $reviewed Whether the volunteer approved the package issues.
     * @param string $reviewFingerprint The fingerprint of the package details shown for review.
     * @return string The shipment confirmation message.
     */
    public static function ship(int $packageId, ?int $prisonId, bool $reviewed, string $reviewFingerprint): string
    {
        return self::withLockedPackage($packageId, function () use ($packageId, $prisonId, $reviewed, $reviewFingerprint) {
            $package = self::shippablePackage($packageId, $prisonId, $reviewFingerprint);

            if ($package['address_changed']) {
                throw new UserError("{$package['prisoner']} moved to a different prison. Review the copies and update the address before marking the package shipped.");
            }
            if ($package['needs_review'] && !$reviewed) {
                throw new UserError('Review the issues and approve shipment.');
            }

            DataHandler::run('INSERT INTO shipments (package_id, shipped_on) VALUES (?, ?)', [$packageId, Date::today()]);

            return "Package #$packageId marked shipped for {$package['prisoner']}.";
        }, $prisonId);
    }

    /**
     * This method updates a packed package's destination after the volunteer reviews the new prison's restrictions and bans.
     * {@see self::shippablePackage()} loads a packed package and checks whether it can proceed to an address update or shipment.
     *
     * @param int $packageId The package to readdress.
     * @param int|null $prisonId The prison displayed for review, if available.
     * @param bool $reviewed Whether the volunteer reviewed the destination and restrictions.
     * @param string $reviewFingerprint The fingerprint of the package details shown for review.
     * @return string The address update confirmation message.
     */
    public static function readdress(int $packageId, ?int $prisonId, bool $reviewed, string $reviewFingerprint): string
    {
        return self::withLockedPackage($packageId, function () use ($packageId, $prisonId, $reviewed, $reviewFingerprint) {
            $package = self::shippablePackage($packageId, $prisonId, $reviewFingerprint);

            if (!$package['address_changed']) {
                throw new UserError('Package already addressed to the current prison.');
            }
            if (!$reviewed) {
                throw new UserError('Confirm you checked the copies against the current prison\'s restrictions and bans.');
            }

            DataHandler::run('UPDATE packages SET prison_id = ? WHERE package_id = ?', [$package['current_prison_id'], $packageId]);

            return "Updated the address for package #$packageId. Review the package before marking it shipped.";
        }, $prisonId);
    }

    /**
     * This method deletes an unshipped package after confirmation and frees its copies for the shelf.
     * {@see self::packedPackage()} retrieves a package and rejects changes to its address or contents after shipment.
     * {@link https://www.php.net/manual/en/function.array-filter.php array_filter()} keeps any inventory issues that need attention.
     *
     * @param int $packageId The package to unpack.
     * @param bool $confirmed Whether the volunteer confirmed unpacking.
     * @return string The unpacking confirmation message.
     */
    public static function unpack(int $packageId, bool $confirmed): string
    {
        return self::withLockedPackage($packageId, function () use ($packageId, $confirmed) {
            $package = self::packedPackage($packageId);

            if (!$confirmed) {
                throw new UserError('Confirm unpacking to remove the package record.');
            }

            DataHandler::run('DELETE FROM packages WHERE package_id = ?', [$packageId]);

            $inventoryIssues = array_filter(array_column($package['copies'], 'inventory_issue'));
            $nextStep = $inventoryIssues === [] ? 'Return the copies to the shelf.' : 'Check the copy inventory before returning copies to the shelf.';

            return "Unpacked package #$packageId for {$package['prisoner']}. $nextStep";
        });
    }

    /**
     * This method finds a letter and prepares its pick list or the reason it cannot be packed.
     * {@see self::shelfCandidates()} finds shelf copies that match a requested subject and none of the excluded subjects.
     *
     * @param int $letterId The letter to prepare the pick list for.
     * @return array|null The letter and its pick list, or null if the letter is missing.
     */
    public static function findPickList(int $letterId): ?array
    {
        $letter = LetterHandler::find($letterId);
        if ($letter === null) {
            return null;
        }

        $sql = 'SELECT su.name, ls.wanted
            FROM letter_subjects ls
            JOIN subjects su ON su.subject_id = ls.subject_id
            WHERE ls.letter_id = ?
            ORDER BY su.name';
        $subjects = DataHandler::rows($sql, [$letterId]);

        $released = DataHandler::value('SELECT 1 FROM releases WHERE prisoner_id = ?', [$letter['prisoner_id']]) !== null;
        $prisonId = $released ? null : PrisonHandler::currentPrisonId($letter['prisoner_id']);
        $letter = array_merge($letter, [
            'wants' => self::subjectNames($subjects, true),
            'do_not_send' => self::subjectNames($subjects, false),
            'prison' => $prisonId === null ? null : PrisonHandler::find($prisonId),
            'open_package_id' => DataHandler::value('SELECT up.package_id FROM ' . self::UNRETURNED . ' up WHERE up.letter_id = ? LIMIT 1', [$letterId]),
            'unavailable' => null,
            'needs_subjects' => false,
            'restrictions' => [],
            'copies' => [],
            'can_pack' => false,
        ]);

        if ($released) {
            $letter['unavailable'] = "{$letter['prisoner']} has been released.";
        } elseif ($letter['prison'] === null) {
            $letter['unavailable'] = "No current prison on file for {$letter['prisoner']}. Record a transfer before packing.";
        } elseif ($letter['wants'] === null) {
            $letter['unavailable'] = 'Add requested subjects before picking copies.';
            $letter['needs_subjects'] = true;
        } elseif ($letter['open_package_id'] !== null) {
            $letter['unavailable'] = 'This letter already has a package.';
        } else {
            $letter = array_merge($letter, self::shelfCandidates($letter));
        }

        return $letter;
    }

    /**
     * This method checks the current prison and selected copies, then records the package and its contents together.
     * The volunteer ID identifies who packed the package.
     * {@see self::checkSelection()} checks that selected copies are available, contain at most one copy per book, and fit the package limits.
     * {@link https://www.php.net/manual/en/function.array-diff.php array_diff()} finds IDs that have no copy in inventory.
     * {@link https://www.php.net/manual/en/function.reset.php reset()} retrieves the first missing copy ID for the error message.
     *
     * @param int $letterId The letter being filled.
     * @param int|null $prisonId The prison shown on the pick list, if available.
     * @param list<int> $copyIds The selected shelf copies.
     * @param int $volunteerId The volunteer packing the copies.
     * @return int The new package ID.
     */
    public static function pack(int $letterId, ?int $prisonId, array $copyIds, int $volunteerId): int
    {
        if ($copyIds === []) {
            throw new UserError('Select at least one copy.');
        }

        $prisonerId = LetterHandler::prisonerId($letterId) ?? throw new UserError(self::LETTER_GONE);

        // A copy's edition and work are fixed, so find their IDs before opening the transaction.
        $sql = 'SELECT c.copy_id, c.edition_id, e.work_id ' . self::COPY_EDITION_JOINS . '
            WHERE c.copy_id IN (' . DataHandler::placeholders($copyIds) . ')';
        $editions = DataHandler::rows($sql, $copyIds);
        $missingCopies = array_diff($copyIds, array_column($editions, 'copy_id'));
        if ($missingCopies !== []) {
            $missing = reset($missingCopies);
            throw new UserError("Copy #$missing is no longer available. Choose a listed copy.");
        }

        return DataHandler::transaction(function () use ($letterId, $prisonerId, $prisonId, $copyIds, $volunteerId, $editions) {
            if (!PrisonerHandler::lock($prisonerId)) {
                throw new UserError(self::LETTER_GONE);
            }
            BookHandler::lockCopies($copyIds);
            if ($prisonId !== null) {
                self::lockEligibility($editions, $prisonId);
            }

            $letter = self::findPickList($letterId) ?? throw new UserError(self::LETTER_GONE);
            if ($letter['unavailable'] !== null) {
                throw new UserError($letter['unavailable']);
            }
            if ($letter['prison']['prison_id'] !== $prisonId) {
                throw new UserError("{$letter['prisoner']} moved to a different prison. Review its restrictions and select copies again.");
            }
            self::checkSelection($copyIds, $letter['copies'], $letter['restrictions']);

            $sql = 'INSERT INTO packages (letter_id, prison_id, volunteer_id, packed_on) VALUES (?, ?, ?, ?)';
            DataHandler::run($sql, [$letterId, $prisonId, $volunteerId, Date::today()]);
            $packageId = DataHandler::lastId();

            foreach ($copyIds as $copyId) {
                DataHandler::run('INSERT INTO package_items (package_id, copy_id) VALUES (?, ?)', [$packageId, $copyId]);
            }

            return $packageId;
        });
    }

    /**
     * This method finds a package by ID with the intention of returning it.
     * It checks if the package exists and has been shipped but not yet returned.
     * {@see self::recordReturn()} records a package return and any selected discards or changes to prison restrictions in one transaction.
     *
     * @param int $packageId The package ID to find, retrieve, and validate.
     * @return array|null The package details and any reason a return is unavailable, or null if not found.
     */
    public static function findForReturn(int $packageId): ?array
    {
        $sql = 'SELECT pk.package_id, pk.prison_id, p.name AS prison, p.system_id, ps.name AS system_name,
                s.shipped_on, r.returned_on
            FROM packages pk
            JOIN prisons p ON p.prison_id = pk.prison_id
            JOIN prison_systems ps ON ps.system_id = p.system_id
            LEFT JOIN shipments s ON s.package_id = pk.package_id
            LEFT JOIN returns r ON r.package_id = pk.package_id
            WHERE pk.package_id = ?';
        $package = DataHandler::row($sql, [$packageId]);
        if ($package === null) {
            return null;
        }

        $package['copies'] = self::copies($packageId);
        $package['restrictions'] = PrisonHandler::restrictions($package['prison_id']);
        $package['unavailable'] = null;

        if ($package['shipped_on'] === null) {
            $package['unavailable'] = 'Mark the package shipped before recording a return.';
        } elseif ($package['returned_on'] !== null) {
            $package['unavailable'] = "A return dated {$package['returned_on']} is already recorded.";
        }

        return $package;
    }

    /**
     * This method records a package return and any selected discards or changes to prison restrictions in one transaction.
     * A selected book ban applies across the destination prison's system.
     * {@see self::validatedLimit()} requires a return reason for a restriction change and a positive whole number for a package limit.
     * {@link https://www.php.net/manual/en/function.array-diff.php array_diff()} finds selected discards outside the package.
     *
     * @param int $packageId The shipped package being returned.
     * @param string $returnedOn The date the package came back.
     * @param int|null $restrictionId The reason for the return, if provided.
     * @param string $notes The notes explaining the return.
     * @param string $change The change to make to the prison restriction, if any.
     * @param string $limitText The limit submitted for a restriction change.
     * @param int|null $banWorkId The work to ban in the destination system, if selected.
     * @param list<int> $discardCopyIds The returned copies to discard.
     * @return void
     */
    public static function recordReturn(
        int $packageId,
        string $returnedOn,
        ?int $restrictionId,
        string $notes,
        string $change,
        string $limitText,
        ?int $banWorkId,
        array $discardCopyIds,
    ): void {
        self::withLockedPackage($packageId, function () use ($packageId, $returnedOn, $restrictionId, $notes, $change, $limitText, $banWorkId, $discardCopyIds) {
            if ($change !== '' || $banWorkId !== null) {
                self::lockReturnPolicy($packageId, $banWorkId);
            }

            $package = self::findForReturn($packageId) ?? throw new UserError(self::PACKAGE_GONE);
            if ($package['unavailable'] !== null) {
                throw new UserError($package['unavailable']);
            }

            if (mb_strlen($notes) > Text::NOTES_MAX) {
                throw new UserError('Use ' . Text::NOTES_MAX . ' characters or fewer for return notes.');
            }

            $copies = array_column($package['copies'], null, 'copy_id');
            $strayCopies = array_diff($discardCopyIds, array_keys($copies));
            $strayWork = $banWorkId !== null && !in_array($banWorkId, array_column($package['copies'], 'work_id'), true);
            if ($strayCopies !== [] || $strayWork) {
                throw new UserError('Select books and copies from this package.');
            }
            foreach ($discardCopyIds as $copyId) {
                $inventoryIssue = $copies[$copyId]['inventory_issue'];
                if ($inventoryIssue !== null) {
                    throw new UserError("Copy #$copyId cannot be discarded. $inventoryIssue.");
                }
            }

            $restrictionType = $restrictionId === null ? null : PrisonHandler::findRestrictionType($restrictionId);
            if (($restrictionId !== null && $restrictionType === null) || ($change !== '' && !isset(self::RESTRICTION_CHANGES[$change]))) {
                throw new UserError('Check the return reason and restriction change.');
            }

            $limit = self::validatedLimit($package, $restrictionType, $change, $limitText);
            $dateProblem = Date::problem($returnedOn, $package['shipped_on']);
            if ($dateProblem !== null) {
                throw new UserError($dateProblem);
            }

            $source = "Package #{$package['package_id']} returned";
            if ($change === 'add') {
                PrisonHandler::addRestriction($package['prison_id'], $restrictionId, $limit, $source, $returnedOn);
            } elseif ($change === 'update') {
                PrisonHandler::changeLimit($package['prison_id'], $restrictionId, $limit);
            }

            if ($banWorkId !== null) {
                PrisonHandler::ban($package['system_id'], $banWorkId, $returnedOn, $notes === '' ? $source : $notes);
            }

            $sql = 'INSERT INTO returns (package_id, returned_on, restriction_id, notes) VALUES (?, ?, ?, ?)';
            DataHandler::run($sql, [$package['package_id'], $returnedOn, $restrictionId, $notes]);

            foreach ($discardCopyIds as $copyId) {
                BookHandler::discardCopy($copyId, $returnedOn, self::DISCARD_REASON);
            }
        });
    }

    /**
     * This method locks the records shared by returns that change prison restrictions or book bans.
     * {@see self::recordReturn()} locks policy records before reading the current restrictions and bans.
     *
     * @param int $packageId The package being returned.
     * @param int|null $banWorkId The work being banned, if selected.
     * @return void
     */
    private static function lockReturnPolicy(int $packageId, ?int $banWorkId): void
    {
        if ($banWorkId !== null) {
            DataHandler::value('SELECT work_id FROM works WHERE work_id = ? FOR UPDATE', [$banWorkId]);
        }

        $prisonId = DataHandler::value('SELECT prison_id FROM packages WHERE package_id = ? FOR UPDATE', [$packageId]);
        self::lockSystem($prisonId, true);
    }

    /**
     * This method locks the catalog and prison records used to decide whether copies can be packed or shipped.
     * {@link https://www.php.net/manual/en/function.array-unique.php array_unique()} keeps one ID per work or edition.
     * {@link https://www.php.net/manual/en/function.sort.php sort()} orders the locks within each group.
     *
     * @param list<array> $editions The work and edition IDs of the selected copies.
     * @param int $prisonId The destination shown to the volunteer.
     * @return void
     */
    private static function lockEligibility(array $editions, int $prisonId): void
    {
        $workIds = array_unique(array_column($editions, 'work_id'));
        $editionIds = array_unique(array_column($editions, 'edition_id'));
        sort($workIds, SORT_NUMERIC);
        sort($editionIds, SORT_NUMERIC);

        // Catalog imports lock the work before changing an edition.
        foreach ($workIds as $workId) {
            DataHandler::value('SELECT work_id FROM works WHERE work_id = ? LOCK IN SHARE MODE', [$workId]);
        }
        foreach ($editionIds as $editionId) {
            DataHandler::value('SELECT edition_id FROM editions WHERE edition_id = ? LOCK IN SHARE MODE', [$editionId]);
        }

        self::lockSystem($prisonId);
    }

    /**
     * This method locks the prison system shared by package reviews and changes to restrictions or book bans.
     * {@see self::lockEligibility()} shares the lock with other reviews while returns can update policy exclusively.
     *
     * @param int $prisonId The prison whose system to lock.
     * @param bool $editing Whether the transaction may change restrictions or bans.
     * @return void
     */
    private static function lockSystem(int $prisonId, bool $editing = false): void
    {
        $systemId = DataHandler::value('SELECT system_id FROM prisons WHERE prison_id = ? LOCK IN SHARE MODE', [$prisonId]);
        if ($systemId !== null) {
            $lock = $editing ? 'FOR UPDATE' : 'LOCK IN SHARE MODE';
            DataHandler::value("SELECT system_id FROM prison_systems WHERE system_id = ? $lock", [$systemId]);
        }
    }

    /**
     * This method runs a package change after locking the prisoner, package, and copies in that order.
     * {@see BookHandler::lockCopies()} locks the copies before the transaction reads their status.
     * {@link https://www.php.net/manual/en/function.array-column.php array_column()} retrieves the copy IDs from the catalog records.
     *
     * @param int $packageId The package being changed.
     * @param callable $work The change to run with the package locked.
     * @param int|null $reviewPrisonId The prison shown for review when shipping or readdressing.
     * @return mixed The result of the change.
     */
    private static function withLockedPackage(int $packageId, callable $work, ?int $reviewPrisonId = null): mixed
    {
        // The prisoner and contents are fixed when the package is packed, so get the IDs before opening the transaction.
        $sql = 'SELECT l.prisoner_id FROM packages pk JOIN letters l ON l.letter_id = pk.letter_id WHERE pk.package_id = ?';
        $prisonerId = DataHandler::value($sql, [$packageId]) ?? throw new UserError(self::PACKAGE_GONE);
        $sql = 'SELECT c.copy_id, c.edition_id, e.work_id ' . self::COPY_EDITION_JOINS . '
            JOIN package_items i ON i.copy_id = c.copy_id
            WHERE i.package_id = ?';
        $editions = DataHandler::rows($sql, [$packageId]);

        return DataHandler::transaction(function () use ($prisonerId, $packageId, $editions, $work, $reviewPrisonId) {
            if (!PrisonerHandler::lock($prisonerId)
                || DataHandler::value('SELECT package_id FROM packages WHERE package_id = ? FOR UPDATE', [$packageId]) === null) {
                throw new UserError(self::PACKAGE_GONE);
            }
            BookHandler::lockCopies(array_column($editions, 'copy_id'));
            if ($reviewPrisonId !== null) {
                self::lockEligibility($editions, $reviewPrisonId);
            }

            return $work();
        });
    }

    /**
     * This method builds the query filter and parameters for a prisoner name and optional packing month.
     * {@see self::packages()} returns a page of matching packages with their statuses and copy counts.
     * {@link https://www.php.net/manual/en/function.date.php date()} formats the last day of the packing month.
     *
     * @param string $search The prisoner name filter.
     * @param string $month The packing month when one is selected.
     * @return array{string, list<string>} The WHERE condition and its bound values.
     */
    private static function packageFilter(string $search, string $month): array
    {
        $where = PrisonerHandler::NAME_SQL . ' LIKE ?';
        $params = [Text::like($search)];

        if ($month !== '') {
            $where .= ' AND pk.packed_on BETWEEN ? AND ?';
            array_push($params, "$month-01", date('Y-m-t', strtotime("$month-01")));
        }

        return [$where, $params];
    }

    /**
     * This method lists the copies packed in a package with their book and edition details.
     * It flags copies already discarded or assigned to another package with no return.
     * {@see self::find()} finds a package with its destination, copies, shipment, and return details.
     *
     * @param int $packageId The package whose copies to list.
     * @return list<array> The copies and their book and edition details.
     */
    private static function copies(int $packageId): array
    {
        $sql = 'SELECT ' . self::COPY_DETAILS . ", CASE
                WHEN EXISTS (SELECT 1 FROM discards d WHERE d.copy_id = c.copy_id) THEN 'This copy has been discarded'
                WHEN EXISTS (SELECT 1 FROM package_items oi
                    JOIN " . self::UNRETURNED . " up ON up.package_id = oi.package_id
                    WHERE oi.copy_id = c.copy_id AND oi.package_id <> i.package_id) THEN 'This copy is assigned to another package'
                ELSE NULL
            END AS inventory_issue " . self::COPY_JOINS . '
            JOIN package_items i ON i.copy_id = c.copy_id
            WHERE i.package_id = ?
            ORDER BY w.title, c.copy_id';

        return DataHandler::rows($sql, [$packageId]);
    }

    /**
     * This method reviews a packed package against the receiving prison's restrictions and bans.
     * It uses the prisoner's new prison after a transfer and determines whether the package can be readdressed or marked shipped.
     * {@see self::withBlockReasons()} marks systemwide book bans and adds the first applicable issue to each copy.
     * {@link https://www.php.net/manual/en/function.serialize.php serialize()} encodes the review details for
     * {@link https://www.php.net/manual/en/function.hash.php hash()} to turn into a fingerprint.
     *
     * @param array $package The packed package, its copies, and current placement details.
     * @return array The review details and available action.
     */
    private static function review(array $package): array
    {
        $prison = PrisonHandler::find($package['address_changed'] ? $package['current_prison_id'] : $package['prison_id']);
        $restrictions = PrisonHandler::restrictions($prison['prison_id']);

        $copies = self::withBlockReasons($package['copies'], $prison, $restrictions);
        $problems = self::packageProblems($copies, $restrictions);
        $hasBanned = in_array(true, array_column($copies, 'banned'), true);
        $inventoryIssues = array_filter(array_column($copies, 'inventory_issue'));

        $unavailable = match (true) {
            $package['released_on'] !== null => "{$package['prisoner']} has been released. Unpack and return the copies to the shelf.",
            $package['current_prison_id'] === null => "No current prison on file for {$package['prisoner']}. Record a transfer and review the package, or unpack it.",
            $hasBanned => "Contains a book banned in {$prison['system_name']}. Unpack to choose different copies.",
            $inventoryIssues !== [] => 'Contains a discarded copy or a copy assigned to another package. Unpack to choose different copies.',
            default => null,
        };

        // Hash the reviewed address, copies, and restrictions so a confirmation only applies to the details shown.
        $reviewFingerprint = hash('sha256', serialize([$package['package_id'], $package['prison_id'], $prison, $copies, $restrictions]));

        return [
            'copies' => $copies,
            'review_prison' => $prison,
            'restrictions' => $restrictions,
            'problems' => $problems,
            'has_banned' => $hasBanned,
            'needs_review' => $problems !== [] || array_filter(array_column($copies, 'block_reason')) !== [],
            'unavailable' => $unavailable,
            'next_action' => $unavailable !== null ? null : ($package['address_changed'] ? 'readdress' : 'ship'),
            'review_fingerprint' => $reviewFingerprint,
        ];
    }

    /**
     * This method retrieves a package and rejects changes to its address or contents after shipment.
     * {@see self::find()} finds a package with its destination, copies, shipment, and return details.
     *
     * @param int $packageId The package to retrieve.
     * @return array The packed package details.
     */
    private static function packedPackage(int $packageId): array
    {
        $package = self::find($packageId) ?? throw new UserError(self::PACKAGE_GONE);
        if ($package['status'] !== 'packed') {
            throw new UserError(self::SHIPPED);
        }

        return $package;
    }

    /**
     * This method loads a packed package and checks whether it can proceed to an address update or shipment.
     * {@see self::packedPackage()} retrieves a package and rejects changes to its address or contents after shipment.
     *
     * @param int $packageId The package to check.
     * @param int|null $prisonId The prison displayed for review, if available.
     * @param string $reviewFingerprint The fingerprint of the package details shown for review.
     * @return array The packed package with its current review details.
     */
    private static function shippablePackage(int $packageId, ?int $prisonId, string $reviewFingerprint): array
    {
        $package = self::packedPackage($packageId);
        self::checkCurrentPrison($package, $prisonId);
        if ($package['unavailable'] !== null) {
            throw new UserError($package['unavailable']);
        }
        if ($package['review_fingerprint'] !== $reviewFingerprint) {
            throw new UserError('Package review details have changed. Review the address, copies, and restrictions and try again.');
        }

        return $package;
    }

    /**
     * This method checks that the prison reviewed by the volunteer is still the prison on file.
     * {@see self::shippablePackage()} loads a packed package and checks whether it can proceed to an address update or shipment.
     *
     * @param array $package The package and the current prison on file.
     * @param int|null $prisonId The prison displayed for review, if available.
     * @return void
     */
    private static function checkCurrentPrison(array $package, ?int $prisonId): void
    {
        if ($package['current_prison_id'] === null || $package['current_prison_id'] !== $prisonId) {
            throw new UserError("Could not verify the current prison for {$package['prisoner']}. Reload and review the package.");
        }
    }

    /**
     * This method joins the names of requested or excluded subjects, or returns null if there are none.
     * {@see self::findPickList()} finds a letter and prepares its pick list or the reason it cannot be packed.
     * {@link https://www.php.net/manual/en/function.array-filter.php array_filter()} keeps subjects with the selected flag.
     * {@link https://www.php.net/manual/en/function.implode.php implode()} joins their names with commas.
     *
     * @param list<array> $subjects The letter subjects and their wanted flags.
     * @param bool $wanted Whether to include requested or excluded subjects.
     * @return string|null The joined subject names, or null if none match.
     */
    private static function subjectNames(array $subjects, bool $wanted): ?string
    {
        $matching = array_filter($subjects, fn($subject) => (bool) $subject['wanted'] === $wanted);
        return $matching === [] ? null : implode(', ', array_column($matching, 'name'));
    }

    /**
     * This method finds shelf copies that match a requested subject and none of the excluded subjects.
     * It flags bans, restrictions, and books already in an unreturned package for the same prisoner.
     * {@see self::withBlockReasons()} marks systemwide book bans and adds the first applicable issue to each copy.
     * {@link https://www.php.net/manual/en/function.array-column.php array_column()} indexes the candidates by copy ID.
     *
     * @param array $letter The letter, its prisoner, and the current prison.
     * @return array The candidate copies, restrictions, and whether packing is available.
     */
    private static function shelfCandidates(array $letter): array
    {
        $prison = $letter['prison'];
        $restrictions = PrisonHandler::restrictions($prison['prison_id']);

        $sql = 'SELECT ' . self::COPY_DETAILS . ' ' . self::COPY_JOINS . "
            JOIN " . BookHandler::COPY_STATUS . " cs ON cs.copy_id = c.copy_id
            WHERE cs.status = 'shelf'
                AND e.work_id IN (SELECT ws.work_id FROM work_subjects ws JOIN letter_subjects ls ON ls.subject_id = ws.subject_id
                    WHERE ls.letter_id = ? AND ls.wanted)
                AND e.work_id NOT IN (SELECT ws.work_id FROM work_subjects ws JOIN letter_subjects ls ON ls.subject_id = ws.subject_id
                    WHERE ls.letter_id = ? AND NOT ls.wanted)
            ORDER BY w.title, c.copy_id";
        $shelf = DataHandler::rows($sql, [$letter['letter_id'], $letter['letter_id']]);

        $sql = 'SELECT e.work_id
            FROM letters l
            JOIN ' . self::UNRETURNED . ' up ON up.letter_id = l.letter_id
            JOIN package_items i ON i.package_id = up.package_id
            JOIN copies c ON c.copy_id = i.copy_id
            JOIN editions e ON e.edition_id = c.edition_id
            WHERE l.prisoner_id = ?';
        $heldWorkIds = DataHandler::column($sql, [$letter['prisoner_id']]);

        $copies = self::withBlockReasons($shelf, $prison, $restrictions, $heldWorkIds);

        return [
            'restrictions' => $restrictions,
            'copies' => array_column($copies, null, 'copy_id'),
            'can_pack' => in_array(null, array_column($copies, 'block_reason'), true),
        ];
    }

    /**
     * This method marks systemwide book bans and adds the first applicable issue to each copy.
     * {@see self::limitReason()} returns the first prison restriction that a copy fails, including any weight check.
     * {@link https://www.php.net/manual/en/function.array-map.php array_map()} adds the review details to each copy.
     *
     * @param list<array> $copies The copies to review.
     * @param array $prison The destination prison and its system.
     * @param list<array> $restrictions The restrictions in effect at the prison.
     * @param list<int> $heldWorkIds The works in the prisoner's unreturned packages.
     * @return list<array> The copies with their ban flags and any block reasons.
     */
    private static function withBlockReasons(array $copies, array $prison, array $restrictions, array $heldWorkIds = []): array
    {
        $limits = array_column($restrictions, 'max_value', 'code');
        $bannedWorkIds = PrisonHandler::bannedWorks($prison['system_id'], array_column($copies, 'work_id'));

        return array_map(function ($copy) use ($prison, $limits, $bannedWorkIds, $heldWorkIds) {
            $banned = in_array($copy['work_id'], $bannedWorkIds, true);
            if ($banned) {
                $reason = "Banned in {$prison['system_name']}";
            } elseif (isset($copy['inventory_issue'])) {
                $reason = $copy['inventory_issue'];
            } elseif (in_array($copy['work_id'], $heldWorkIds, true)) {
                $reason = 'Already in a package for this prisoner';
            } else {
                $reason = self::limitReason($copy, $limits);
            }

            return $copy + ['banned' => $banned, 'block_reason' => $reason];
        }, $copies);
    }

    /**
     * This method returns the first prison restriction that a copy fails, including any weight check.
     * {@see self::withBlockReasons()} marks systemwide book bans and adds the first applicable issue to each copy.
     * {@link https://www.php.net/manual/en/function.array-key-exists.php array_key_exists()} checks for restrictions with no numeric limit.
     *
     * @param array $copy The copy and its edition details.
     * @param array $limits The prison restrictions keyed by code.
     * @return string|null The first applicable issue, or null if the copy meets the requirements.
     */
    private static function limitReason(array $copy, array $limits): ?string
    {
        if (array_key_exists('vendor_only', $limits)) {
            return 'Approved vendors only';
        }
        if (array_key_exists('paperback_only', $limits) && !in_array($copy['format'], ['paperback', 'mass_market'], true)) {
            return 'Paperbacks only';
        }
        if (array_key_exists('no_spiral', $limits) && $copy['format'] === 'spiral') {
            return 'No spiral-bound books';
        }
        if (array_key_exists('new_only', $limits) && $copy['condition'] !== 'new') {
            return 'New books only';
        }
        if (array_key_exists('no_highlighting', $limits) && $copy['condition'] === 'highlighted') {
            return 'No highlighted books';
        }
        if (array_key_exists('no_maps', $limits) && $copy['has_maps']) {
            return 'No books with maps';
        }

        $maxWeight = $limits['max_weight_oz'] ?? null;
        if ($maxWeight !== null && $copy['weight_oz'] === null) {
            return 'Edition weight missing. Ask an intake volunteer or coordinator to enter it';
        }
        if ($maxWeight !== null && $copy['weight_oz'] > $maxWeight) {
            return "Copy weighs {$copy['weight_oz']} oz and exceeds the $maxWeight oz package limit";
        }

        return null;
    }

    /**
     * This method reports missing package limits and checks the copy count and total known weight against them.
     * It uses {@link https://www.php.net/manual/en/function.array-sum.php array_sum()} and
     * {@link https://www.php.net/manual/en/function.round.php round()} to total weights to one decimal place.
     * {@see self::checkSelection()} checks that selected copies are available, contain at most one copy per book, and fit the package limits.
     *
     * @param array $copies The selected or packed copies.
     * @param list<array> $restrictions The restrictions in effect at the prison.
     * @return list<string> The package-level issues.
     */
    private static function packageProblems(array $copies, array $restrictions): array
    {
        $limits = array_column($restrictions, 'max_value', 'code');
        $problems = [];

        foreach ($restrictions as $restriction) {
            if ($restriction['scope'] === 'package' && $restriction['max_value'] === null) {
                $problems[] = "Ask a coordinator for the limit on \"{$restriction['label']}\".";
            }
        }

        if (isset($limits['max_books']) && count($copies) > $limits['max_books']) {
            $problems[] = "The prison allows up to {$limits['max_books']} copies per package.";
        }

        $totalWeight = round(array_sum(array_column($copies, 'weight_oz')), 1);
        if (isset($limits['max_weight_oz']) && $totalWeight > $limits['max_weight_oz']) {
            $problems[] = "Known copy weights total $totalWeight oz, above the {$limits['max_weight_oz']} oz package limit.";
        }

        return $problems;
    }

    /**
     * This method checks that selected copies are available, contain at most one copy per book, and fit the package limits.
     * {@see self::pack()} checks the current prison and selected copies, then records the package and its contents together.
     *
     * @param list<int> $copyIds The copy IDs submitted for packing.
     * @param array $shelfCopies The matching shelf copies, keyed by copy ID.
     * @param list<array> $restrictions The restrictions in effect at the prison.
     * @return void
     */
    private static function checkSelection(array $copyIds, array $shelfCopies, array $restrictions): void
    {
        $chosen = [];

        foreach ($copyIds as $copyId) {
            $copy = $shelfCopies[$copyId] ?? throw new UserError("Copy #$copyId is no longer available. Choose a listed copy.");
            if ($copy['block_reason'] !== null) {
                throw new UserError("Copy #$copyId ({$copy['title']}) is unavailable. {$copy['block_reason']}. Select a copy with a checkbox.");
            }
            if (isset($chosen[$copy['work_id']])) {
                throw new UserError("Select only one copy of {$copy['title']}.");
            }
            $chosen[$copy['work_id']] = $copy;
        }

        $problems = self::packageProblems($chosen, $restrictions);
        if ($problems !== []) {
            throw new UserError($problems[0]);
        }
    }

    /**
     * This method requires a return reason for a restriction change and a positive whole number for a package limit.
     * It returns null when the change needs no limit.
     * {@see self::recordReturn()} records a package return and any selected discards or changes to prison restrictions in one transaction.
     *
     * @param array $package The returned package and its destination.
     * @param array|null $restrictionType The selected return reason, if any.
     * @param string $change The requested restriction change.
     * @param string $limitText The limit submitted for the restriction.
     * @return int|null The validated limit, or null if none applies.
     */
    private static function validatedLimit(array $package, ?array $restrictionType, string $change, string $limitText): ?int
    {
        if ($change !== '' && $restrictionType === null) {
            throw new UserError("Select a return reason to change restrictions at {$package['prison']}.");
        }

        $limit = Request::positiveInt($limitText);
        $changesLimit = $change !== '' && $restrictionType['scope'] === 'package';
        if ($limit === null && ($limitText !== '' || $changesLimit)) {
            throw new UserError('Enter a whole-number limit of 1 or more.');
        }
        if ($change === 'update' && !$changesLimit) {
            throw new UserError('Select "No change" or a return reason with a numeric limit.');
        }
        if ($limit !== null && !$changesLimit) {
            throw new UserError('Clear the limit unless adding or changing a restriction in copies or ounces.');
        }

        return $limit;
    }
}
