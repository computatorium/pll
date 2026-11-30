<?php

namespace Handler;

use Util\Date;

/**
 * This class records incoming letters and their subject requests.
 *
 * {@see PackageHandler::findPickList()} uses a letter to prepare a pick list.
 */
final class LetterHandler
{
    /** @var int The maximum number of characters in letter notes. */
    public const NOTES_MAX = 2000;
    /** @var string The message when the letter already has requested subjects. */
    public const ALREADY_HAS_SUBJECTS = 'This letter already has requested subjects.';
    /** @var array<string, array{label: string, empty: string}> The package status filters for letters. */
    public const LETTER_STATUSES = [
        'waiting' => ['label' => 'Waiting', 'empty' => 'No letters are waiting.'],
        'packed' => ['label' => 'Packed or shipped', 'empty' => 'No letters with packed or shipped packages.'],
        'returned' => ['label' => 'All packages returned', 'empty' => 'No letters with all packages returned.'],
    ];

    /** @var string The condition for a letter with any package. */
    private const HAS_PACKAGE = 'EXISTS (SELECT 1 FROM packages pk WHERE pk.letter_id = l.letter_id)';
    /** @var string The condition for a letter with a package that has no return. */
    private const HAS_UNRETURNED_PACKAGE = 'EXISTS (SELECT 1 FROM ' . PackageHandler::UNRETURNED . ' up WHERE up.letter_id = l.letter_id)';
    /** @var string The requested subjects listed alphabetically for a letter. */
    private const REQUESTED_SUBJECTS = "(SELECT GROUP_CONCAT(su.name ORDER BY su.name SEPARATOR ', ')
        FROM letter_subjects ls
        JOIN subjects su ON su.subject_id = ls.subject_id
        WHERE ls.letter_id = l.letter_id AND ls.wanted)";

    /**
     * This method counts letters with the selected package status.
     * {@see self::statusFilter()} returns the SQL condition for a letter's package status.
     *
     * @param string $status The selected package status.
     * @return int The number of matching letters.
     */
    public static function countLetters(string $status): int
    {
        return (int) DataHandler::value('SELECT COUNT(*) FROM letters l WHERE ' . self::statusFilter($status));
    }

    /**
     * This method lists a page of letters by package status and date received.
     * {@see self::statusFilter()} returns the SQL condition for a letter's package status.
     *
     * @param string $status The selected package status.
     * @param string $sort The selected order by date received.
     * @param int $limit The maximum number of letters to return.
     * @param int $offset The number of matching letters to skip.
     * @return list<array> The matching letter summaries.
     */
    public static function letters(string $status, string $sort, int $limit, int $offset): array
    {
        $order = $sort === 'newest' ? 'l.received_on DESC, l.letter_id' : 'l.received_on, l.letter_id';

        $sql = 'SELECT l.letter_id, l.received_on, DATEDIFF(?, l.received_on) AS days,
                pr.prisoner_id, ' . PrisonerHandler::NAME_SQL . ' AS prisoner, rl.released_on, p.name AS prison,
                ' . self::REQUESTED_SUBJECTS . ' AS requested_subjects
            FROM letters l
            JOIN prisoners pr ON pr.prisoner_id = l.prisoner_id
            LEFT JOIN releases rl ON rl.prisoner_id = pr.prisoner_id
            LEFT JOIN ' . PrisonerHandler::CURRENT_PLACEMENTS . ' cp ON cp.prisoner_id = pr.prisoner_id
            LEFT JOIN prisons p ON p.prison_id = cp.prison_id
            WHERE ' . self::statusFilter($status) . "
            ORDER BY $order
            LIMIT ? OFFSET ?";

        return DataHandler::rows($sql, [Date::today(), $limit, $offset]);
    }

    /**
     * This method counts all letters from a prisoner.
     * {@see self::forPrisoner()} lists a prisoner's latest letters with requested subjects and an unreturned package flag.
     *
     * @param int $prisonerId The prisoner whose letters to count.
     * @return int The number of letters from the prisoner.
     */
    public static function countForPrisoner(int $prisonerId): int
    {
        return (int) DataHandler::value('SELECT COUNT(*) FROM letters WHERE prisoner_id = ?', [$prisonerId]);
    }

    /**
     * This method lists a prisoner's latest letters with requested subjects and an unreturned package flag.
     * {@see self::countForPrisoner()} counts all letters from a prisoner.
     *
     * @param int $prisonerId The prisoner whose letters to list.
     * @param int $limit The maximum number of letters to return.
     * @param int $offset The number of matching letters to skip.
     * @return list<array> The matching letters with their requested subjects and package status.
     */
    public static function forPrisoner(int $prisonerId, int $limit, int $offset): array
    {
        $sql = 'SELECT l.letter_id, l.received_on, ' . self::HAS_UNRETURNED_PACKAGE . ' AS has_unreturned_package,
                ' . self::REQUESTED_SUBJECTS . ' AS requested_subjects
            FROM letters l
            WHERE l.prisoner_id = ?
            ORDER BY l.received_on DESC, l.letter_id DESC
            LIMIT ? OFFSET ?';

        return DataHandler::rows($sql, [$prisonerId, $limit, $offset]);
    }

    /**
     * This method finds a letter by ID with its notes and the prisoner's name.
     * {@see self::addRequestedSubjects()} adds the first requested subjects to an existing letter.
     *
     * @param int $letterId The letter to look up.
     * @return array|null The letter and prisoner details, or null if the letter is missing.
     */
    public static function find(int $letterId): ?array
    {
        $sql = 'SELECT l.letter_id, l.prisoner_id, l.received_on, l.notes, ' . PrisonerHandler::NAME_SQL . ' AS prisoner
            FROM letters l
            JOIN prisoners pr ON pr.prisoner_id = l.prisoner_id
            WHERE l.letter_id = ?';

        return DataHandler::row($sql, [$letterId]);
    }

    /**
     * This method finds the prisoner ID assigned to a letter when it was logged.
     * {@see PackageHandler::pack()} uses the ID to lock the prisoner before checking the pick list.
     *
     * @param int $letterId The letter to look up.
     * @return int|null The prisoner ID, or null if the letter is missing.
     */
    public static function prisonerId(int $letterId): ?int
    {
        return DataHandler::value('SELECT prisoner_id FROM letters WHERE letter_id = ?', [$letterId]);
    }

    /**
     * This method lists unreleased prisoners with a current prison for the letter form.
     * {@see self::log()} saves an incoming letter and both subject lists in one transaction.
     *
     * @return list<array> The eligible prisoner IDs and their form labels.
     */
    public static function loggablePrisoners(): array
    {
        $sql = "SELECT pr.prisoner_id, CONCAT(pr.last_name, ', ', pr.first_name, ' #', pr.prisoner_number, ' - ', ps.name, ' - ', p.name) AS label
            FROM prisoners pr
            JOIN prison_systems ps ON ps.system_id = pr.system_id
            JOIN " . PrisonerHandler::CURRENT_PLACEMENTS . " cp ON cp.prisoner_id = pr.prisoner_id
            JOIN prisons p ON p.prison_id = cp.prison_id
            WHERE NOT EXISTS (SELECT 1 FROM releases rl WHERE rl.prisoner_id = pr.prisoner_id)
            ORDER BY pr.last_name, pr.first_name, pr.prisoner_id";

        return DataHandler::rows($sql);
    }

    /**
     * This method checks whether the letter has any requested subjects.
     * {@see self::addRequestedSubjects()} adds the first requested subjects to an existing letter.
     *
     * @param int $letterId The letter to check.
     * @return bool Whether the letter has a requested subject.
     */
    public static function hasRequestedSubjects(int $letterId): bool
    {
        return DataHandler::value('SELECT 1 FROM letter_subjects WHERE letter_id = ? AND wanted LIMIT 1', [$letterId]) !== null;
    }

    /**
     * This method returns the subjects marked "Do not send" and those available to request.
     * {@see self::addRequestedSubjects()} adds the first requested subjects to an existing letter.
     * {@link https://www.php.net/manual/en/function.array-intersect-key.php array_intersect_key()} finds the options already blocked.
     * {@link https://www.php.net/manual/en/function.array-diff-key.php array_diff_key()} removes those options from the available choices.
     *
     * @param int $letterId The letter whose subjects to check.
     * @return array The blocked subjects, whether every subject is blocked, and the available choices.
     */
    public static function requestableSubjects(int $letterId): array
    {
        $subjects = BookHandler::subjectOptions();

        $sql = 'SELECT subject_id FROM letter_subjects WHERE letter_id = ? AND NOT wanted';
        $doNotSend = array_intersect_key($subjects, array_flip(DataHandler::column($sql, [$letterId])));
        $everySubjectBlocked = count($doNotSend) === count($subjects);

        // Show all subjects if the blocked list would leave no choices.
        return [
            'do_not_send' => $doNotSend,
            'every_subject_blocked' => $everySubjectBlocked,
            'choices' => $everySubjectBlocked ? $subjects : array_diff_key($subjects, $doNotSend),
        ];
    }

    /**
     * This method saves an incoming letter and both subject lists in one transaction.
     * {@see self::checkSubjects()} validates subject selections before a letter or correction is saved.
     * {@link https://www.php.net/manual/en/function.str-replace.php str_replace()} normalizes Windows line endings in the notes.
     *
     * @param int|null $prisonerId The selected prisoner, if provided.
     * @param string $receivedOn The date the letter arrived.
     * @param string $notes The notes from the volunteer.
     * @param list<int> $requested The subjects requested in the letter.
     * @param list<int> $doNotSend The subjects the prisoner does not want.
     * @return void
     * @throws UserError If the prisoner, date, notes, or subject selections are invalid.
     */
    public static function log(?int $prisonerId, string $receivedOn, string $notes, array $requested, array $doNotSend): void
    {
        $notes = str_replace("\r\n", "\n", $notes);

        if ($prisonerId === null) {
            throw new UserError('Choose a prisoner from the list.');
        }

        DataHandler::transaction(function () use ($prisonerId, $receivedOn, $notes, $requested, $doNotSend) {
            if (!PrisonerHandler::lock($prisonerId) || !(PrisonerHandler::find($prisonerId)['can_receive_letters'] ?? false)) {
                throw new UserError('Choose a prisoner from the list.');
            }

            self::checkSubjects($requested, $doNotSend, array_keys(BookHandler::subjectOptions()));

            if (mb_strlen($notes) > self::NOTES_MAX) {
                throw new UserError('Notes must be ' . self::NOTES_MAX . ' characters or fewer.');
            }
            $dateProblem = Date::problem($receivedOn);
            if ($dateProblem !== null) {
                throw new UserError($dateProblem);
            }

            DataHandler::run('INSERT INTO letters (prisoner_id, received_on, notes) VALUES (?, ?, ?)', [$prisonerId, $receivedOn, $notes]);
            $letterId = DataHandler::lastId();

            self::saveSubjects($letterId, $requested, true);
            self::saveSubjects($letterId, $doNotSend, false);
        });
    }

    /**
     * This method adds the first requested subjects to an existing letter.
     * If every subject is blocked, confirmation allows the selected subjects to move to the requested list.
     * {@see self::requestableSubjects()} returns the subjects marked "Do not send" and those available to request.
     *
     * @param int $letterId The letter being corrected.
     * @param list<int> $requested The selected requested subjects.
     * @param bool $confirmUnblock Whether the volunteer confirmed moving blocked subjects.
     * @return void
     * @throws UserError If the letter is missing, subjects are already requested, or the selection or confirmation is invalid.
     */
    public static function addRequestedSubjects(int $letterId, array $requested, bool $confirmUnblock): void
    {
        $prisonerId = self::prisonerId($letterId) ?? throw new UserError('Letter not found.');

        DataHandler::transaction(function () use ($letterId, $prisonerId, $requested, $confirmUnblock) {
            if (!PrisonerHandler::lock($prisonerId)) {
                throw new UserError('Letter not found.');
            }
            if (self::hasRequestedSubjects($letterId)) {
                throw new UserError(self::ALREADY_HAS_SUBJECTS);
            }

            $subjects = self::requestableSubjects($letterId);
            self::checkSubjects($requested, [], array_keys($subjects['choices']));
            if ($subjects['every_subject_blocked'] && !$confirmUnblock) {
                throw new UserError('Check "Move subjects" to move the selected subjects to "Requested subjects".');
            }

            self::saveSubjects($letterId, $requested, true);
        });
    }

    /**
     * This method returns the SQL condition for a letter's package status.
     * Waiting means no package exists. Packed includes packages that have shipped and are still out.
     * {@see self::LETTER_STATUSES} lists the available package statuses.
     *
     * @param string $status The selected package status.
     * @return string The SQL condition for the requested status.
     */
    private static function statusFilter(string $status): string
    {
        return match ($status) {
            'waiting' => 'NOT ' . self::HAS_PACKAGE,
            'packed' => self::HAS_UNRETURNED_PACKAGE,
            'returned' => self::HAS_PACKAGE . ' AND NOT ' . self::HAS_UNRETURNED_PACKAGE,
        };
    }

    /**
     * This method validates subject selections before a letter or correction is saved.
     * {@see self::log()} saves an incoming letter and both subject lists in one transaction.
     * {@link https://www.php.net/manual/en/function.array-diff.php array_diff()} finds selections outside the valid IDs.
     * {@link https://www.php.net/manual/en/function.array-intersect.php array_intersect()} finds selections in both lists.
     *
     * @param list<int> $requested The requested subject IDs.
     * @param list<int> $doNotSend The blocked subject IDs.
     * @param list<int> $validIds The subject IDs allowed for this letter.
     * @return void
     * @throws UserError If a subject is unavailable, nothing is requested, or the two lists overlap.
     */
    private static function checkSubjects(array $requested, array $doNotSend, array $validIds): void
    {
        if (array_diff([...$requested, ...$doNotSend], $validIds) !== []) {
            throw new UserError('Choose subjects from the options shown.');
        }
        if ($requested === []) {
            throw new UserError('Choose at least one requested subject.');
        }
        if (array_intersect($requested, $doNotSend) !== []) {
            throw new UserError('Put each subject in only one list, either "Requested subjects" or "Do not send".');
        }
    }

    /**
     * This method records each subject as requested or blocked and updates any existing entry.
     * {@see self::log()} saves an incoming letter and both subject lists in one transaction.
     *
     * @param int $letterId The letter whose subjects to save.
     * @param list<int> $subjectIds The IDs to record.
     * @param bool $wanted Whether to record the IDs as requested subjects.
     * @return void
     */
    private static function saveSubjects(int $letterId, array $subjectIds, bool $wanted): void
    {
        $sql = 'INSERT INTO letter_subjects (letter_id, subject_id, wanted) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE wanted = VALUES(wanted)';

        foreach ($subjectIds as $subjectId) {
            DataHandler::run($sql, [$letterId, $subjectId, $wanted]);
        }
    }
}
