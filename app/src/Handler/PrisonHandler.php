<?php

namespace Handler;

use PDOException;
use Util\{Date, Text};

/**
 * This class looks up prisons and manages prison restrictions and system-wide book bans.
 *
 * {@see PackageHandler::recordReturn()} can update restrictions and book bans.
 */
final class PrisonHandler
{
    // Bans without a recorded date are already in effect.
    public const BAN_IN_EFFECT = '(b.banned_on IS NULL OR b.banned_on <= ?)';
    public const LABELS = "(SELECT p.prison_id, CONCAT_WS(', ', p.name, p.city, z.state) AS label
        FROM prisons p
        JOIN zip_codes z ON z.zip = p.zip)";

    /**
     * This method finds a prison by ID with its display label and prison system.
     * {@see self::currentPrisonId()} returns the prison ID from the prisoner's latest recorded placement.
     *
     * @param int $prisonId The prison to look up.
     * @return array|null The prison details, or null if the prison is missing.
     */
    public static function find(int $prisonId): ?array
    {
        $sql = 'SELECT p.prison_id, p.system_id, p.name, lb.label, ps.name AS system_name
            FROM prisons p
            JOIN ' . self::LABELS . ' lb ON lb.prison_id = p.prison_id
            JOIN prison_systems ps ON ps.system_id = p.system_id
            WHERE p.prison_id = ?';

        return DataHandler::row($sql, [$prisonId]);
    }

    /**
     * This method returns the prison ID from the prisoner's latest recorded placement.
     * {@see PrisonerHandler::CURRENT_PLACEMENTS} selects the latest recorded placement.
     *
     * @param int $prisonerId The prisoner whose placement to look up.
     * @return int|null The prison ID, or null if no placement is recorded.
     */
    public static function currentPrisonId(int $prisonerId): ?int
    {
        return DataHandler::value('SELECT cp.prison_id FROM ' . PrisonerHandler::CURRENT_PLACEMENTS . ' cp WHERE cp.prisoner_id = ?', [$prisonerId]);
    }

    /**
     * This method lists a prison's restrictions as of today with their types and limits.
     * {@see self::findRestrictionType()} finds a restriction type by ID with its label and scope.
     *
     * @param int $prisonId The prison whose restrictions to list.
     * @return array The restrictions in effect at the prison.
     */
    public static function restrictions(int $prisonId): array
    {
        $sql = 'SELECT t.restriction_id, t.code, t.label, t.scope, rs.max_value
            FROM prison_restrictions rs
            JOIN restriction_types t ON t.restriction_id = rs.restriction_id
            WHERE rs.prison_id = ? AND rs.added_on <= ?
            ORDER BY t.restriction_id';

        return DataHandler::rows($sql, [$prisonId, Date::today()]);
    }

    /**
     * This method lists available restriction types by label.
     * {@see self::findRestrictionType()} finds a restriction type by ID with its label and scope.
     *
     * @return array The restriction types in label order.
     */
    public static function restrictionTypes(): array
    {
        return DataHandler::rows('SELECT restriction_id, label, scope FROM restriction_types ORDER BY label');
    }

    /**
     * This method finds a restriction type by ID with its label and scope.
     * {@see self::restrictionTypes()} lists available restriction types by label.
     *
     * @param int $restrictionId The restriction type to look up.
     * @return array|null The restriction type, or null if it is missing.
     */
    public static function findRestrictionType(int $restrictionId): ?array
    {
        return DataHandler::row('SELECT restriction_id, label, scope FROM restriction_types WHERE restriction_id = ?', [$restrictionId]);
    }

    /**
     * This method returns the supplied work IDs that have a ban in effect in a prison system.
     * {@see self::BAN_IN_EFFECT} defines when a ban is in effect.
     * {@see array_merge()} combines the system, date, and work IDs in query order.
     *
     * @param int $systemId The prison system to check.
     * @param int[] $workIds The works to check for bans.
     * @return int[] The matching work IDs.
     */
    public static function bannedWorks(int $systemId, array $workIds): array
    {
        if ($workIds === []) {
            return [];
        }

        $sql = 'SELECT DISTINCT m.work_id
            FROM publication_matches m
            JOIN banned_titles b ON b.publication_id = m.publication_id
            WHERE b.system_id = ? AND ' . self::BAN_IN_EFFECT . '
                AND m.work_id IN (' . DataHandler::placeholders($workIds) . ')';

        return DataHandler::column($sql, array_merge([$systemId, Date::today()], $workIds));
    }

    /**
     * This method lists the bans in effect for a work by prison system, with their source titles and reasons.
     * {@see self::BAN_IN_EFFECT} defines when a ban is in effect.
     *
     * @param int $workId The catalog work whose bans to list.
     * @return array The bans in effect for the work.
     */
    public static function bans(int $workId): array
    {
        $sql = 'SELECT ps.name AS system_name, pu.raw_title, pu.raw_author, b.banned_on, b.reason
            FROM publication_matches m
            JOIN publications pu ON pu.publication_id = m.publication_id
            JOIN banned_titles b ON b.publication_id = pu.publication_id
            JOIN prison_systems ps ON ps.system_id = b.system_id
            WHERE m.work_id = ? AND ' . self::BAN_IN_EFFECT . '
            ORDER BY ps.name, pu.raw_title, pu.publication_id';

        return DataHandler::rows($sql, [$workId, Date::today()]);
    }

    /**
     * This method finds publication records with a matching title and a ban in effect.
     * {@see self::titleKey()} lowercases a title, collapses whitespace, and removes trailing periods and an initial "the".
     * {@see array_filter()} keeps full-title matches, and {@see array_values()} rebuilds the list indexes.
     *
     * @param string $title The catalog title to match against publication records.
     * @return array The matching publication records and their prison systems.
     */
    public static function banCandidates(string $title): array
    {
        $key = self::titleKey($title);
        if ($key === null) {
            return [];
        }

        $sql = "SELECT pu.publication_id, pu.raw_title, pu.raw_author, m.work_id,
                GROUP_CONCAT(ps.name ORDER BY ps.name SEPARATOR ', ') AS systems
            FROM publications pu
            JOIN banned_titles b ON b.publication_id = pu.publication_id
            JOIN prison_systems ps ON ps.system_id = b.system_id
            LEFT JOIN publication_matches m ON m.publication_id = pu.publication_id
            WHERE pu.raw_title LIKE ? AND " . self::BAN_IN_EFFECT . '
            GROUP BY pu.publication_id, pu.raw_title, pu.raw_author, m.work_id
            ORDER BY pu.publication_id';
        $candidates = DataHandler::rows($sql, [Text::like($key), Date::today()]);

        // The SQL search can find partial matches, so compare the normalized full titles.
        return array_values(array_filter($candidates, fn($record) => self::titleKey($record['raw_title']) === $key));
    }

    /**
     * This method links a publication record to the work behind an edition.
     * {@see self::banCandidates()} finds publication records with a matching title and a ban in effect.
     * {@see DataHandler::transaction()} keeps both records locked while saving the link.
     *
     * @param array $edition The catalog edition with its work ID and title.
     * @param int|null $publicationId The publication to link, or null when no record is selected.
     * @return void
     * @throws UserError If the record is missing, the title check fails, or the record belongs to another work.
     */
    public static function linkBanRecord(array $edition, ?int $publicationId): void
    {
        $wrongTitle = "Choose a ban record that matches this book's title.";
        $key = self::titleKey($edition['title']);
        if ($publicationId === null || $key === null) {
            throw new UserError($wrongTitle);
        }

        $workId = $edition['work_id'];
        DataHandler::transaction(function () use ($workId, $publicationId, $key, $wrongTitle): void {
            // Lock the work first so packing and shipping can review its bans before the link changes.
            DataHandler::value('SELECT work_id FROM works WHERE work_id = ? FOR UPDATE', [$workId]);

            $rawTitle = DataHandler::value('SELECT raw_title FROM publications WHERE publication_id = ? FOR UPDATE', [$publicationId]);
            if ($rawTitle === null || self::titleKey($rawTitle) !== $key) {
                throw new UserError($wrongTitle);
            }

            $linkedWorkId = DataHandler::value('SELECT work_id FROM publication_matches WHERE publication_id = ?', [$publicationId]);
            if ($linkedWorkId !== null && $linkedWorkId !== $workId) {
                throw new UserError('This ban record is already linked to another book.');
            }

            if ($linkedWorkId === null) {
                DataHandler::run('INSERT INTO publication_matches (publication_id, work_id) VALUES (?, ?)', [$publicationId, $workId]);
            }
        });
    }

    /**
     * This method records a new restriction with its source, date, and optional limit.
     * {@see self::findRestriction()} finds the prison's restriction row with its recorded limit.
     *
     * @param int $prisonId The prison where the restriction applies.
     * @param int $restrictionId The restriction type to record.
     * @param int|null $limit The maximum book count or weight, or null for a restriction without a limit.
     * @param string $source Where the library learned about the restriction.
     * @param string $addedOn The date of the restriction in YYYY-MM-DD format.
     * @return void
     * @throws UserError If the prison already has the restriction with a different limit.
     */
    public static function addRestriction(int $prisonId, int $restrictionId, ?int $limit, string $source, string $addedOn): void
    {
        $existing = self::findRestriction($prisonId, $restrictionId);

        if ($existing === null) {
            $sql = 'INSERT INTO prison_restrictions (prison_id, restriction_id, source, added_on, max_value) VALUES (?, ?, ?, ?, ?)';
            DataHandler::run($sql, [$prisonId, $restrictionId, $source, $addedOn, $limit]);
        } elseif ($existing['max_value'] !== $limit) {
            throw new UserError('This restriction already has a different limit. Choose "Change limit".');
        }
    }

    /**
     * This method updates the limit of a restriction already recorded for the prison.
     * {@see self::findRestriction()} finds the prison's restriction row with its recorded limit.
     *
     * @param int $prisonId The prison where the restriction applies.
     * @param int $restrictionId The restriction type to update.
     * @param int $limit The new maximum book count or weight.
     * @return void
     * @throws UserError If the prison has no record of the restriction.
     */
    public static function changeLimit(int $prisonId, int $restrictionId, int $limit): void
    {
        if (self::findRestriction($prisonId, $restrictionId) === null) {
            throw new UserError('This prison does not have that restriction. Choose "Add restriction".');
        }

        DataHandler::run('UPDATE prison_restrictions SET max_value = ? WHERE prison_id = ? AND restriction_id = ?', [$limit, $prisonId, $restrictionId]);
    }

    /**
     * This method records a system-wide book ban and reuses a linked publication when possible.
     * It skips the insert if the work already has a ban in effect in that system.
     * It updates a scheduled ban when the new date is earlier.
     * {@see self::addPublication()} creates a publication from a work's title and author, links it, and returns its ID.
     * {@see max()} finds the later of today and the new date when checking scheduled bans.
     *
     * @param int $systemId The prison system that bans the work.
     * @param int $workId The catalog work to ban.
     * @param string $bannedOn The date of the ban in YYYY-MM-DD format.
     * @param string $reason The reason for the ban or the source that reported it.
     * @return void
     * @throws UserError If an existing publication needs review before it can be linked to the work.
     */
    public static function ban(int $systemId, int $workId, string $bannedOn, string $reason): void
    {
        if (self::bannedWorks($systemId, [$workId]) !== []) {
            return;
        }

        $sql = 'SELECT m.publication_id FROM publication_matches m
            LEFT JOIN banned_titles b ON b.publication_id = m.publication_id AND b.system_id = ?
            WHERE m.work_id = ?
            ORDER BY b.banned_on IS NULL, b.banned_on, m.publication_id LIMIT 1';
        $publicationId = DataHandler::value($sql, [$systemId, $workId]) ?? self::addPublication($workId);

        $replaceAfter = max(Date::today(), $bannedOn);
        // Update the reason before the date so both comparisons use the recorded date.
        $sql = 'INSERT INTO banned_titles (system_id, publication_id, banned_on, reason) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE reason = IF(banned_on > ?, ?, reason), banned_on = IF(banned_on > ?, ?, banned_on)';
        DataHandler::run($sql, [$systemId, $publicationId, $bannedOn, $reason, $replaceAfter, $reason, $replaceAfter, $bannedOn]);
    }

    /**
     * This method finds the prison's restriction row with its recorded limit.
     * {@see self::addRestriction()} records a new restriction with its source, date, and optional limit.
     *
     * @param int $prisonId The prison where the restriction applies.
     * @param int $restrictionId The restriction type to look up.
     * @return array|null The restriction row with its limit, or null if no restriction is recorded.
     */
    private static function findRestriction(int $prisonId, int $restrictionId): ?array
    {
        return DataHandler::row('SELECT max_value FROM prison_restrictions WHERE prison_id = ? AND restriction_id = ?', [$prisonId, $restrictionId]);
    }

    /**
     * This method creates a publication from a work's title and author, links it, and returns its ID.
     * {@see self::ban()} records a system-wide book ban and reuses a linked publication when possible.
     *
     * @param int $workId The catalog work to link to the new publication.
     * @return int The ID of the new publication.
     * @throws UserError If the same title and author already have a publication record.
     */
    private static function addPublication(int $workId): int
    {
        $work = DataHandler::row('SELECT w.title, w.authors FROM ' . BookHandler::WORKS . ' w WHERE w.work_id = ?', [$workId]);

        try {
            DataHandler::run('INSERT INTO publications (raw_title, raw_author) VALUES (?, ?)', [$work['title'], $work['authors'] ?? '']);
        } catch (PDOException $e) {
            if (!DataHandler::isDuplicateKey($e)) {
                throw $e;
            }
            throw new UserError("Ask a coordinator to review the existing publication record for \"{$work['title']}\" before recording this ban.");
        }

        $publicationId = DataHandler::lastId();
        DataHandler::run('INSERT INTO publication_matches (publication_id, work_id) VALUES (?, ?)', [$publicationId, $workId]);

        return $publicationId;
    }

    /**
     * This method lowercases a title, collapses whitespace, and removes trailing periods and an initial "the".
     * It returns null when the resulting title has no letters or digits.
     * {@see self::banCandidates()} finds publication records with a matching title and a ban in effect.
     * {@see preg_replace()} collapses whitespace, and {@see mb_strtolower()} lowercases Unicode letters.
     * {@see trim()} and {@see rtrim()} remove outer whitespace and trailing periods.
     * {@see str_starts_with()} and {@see substr()} remove the initial article when present.
     * {@see preg_match()} checks for a letter or number.
     *
     * @param string $title The title to normalize for comparison.
     * @return string|null The normalized title, or null when it has no letters or digits.
     */
    private static function titleKey(string $title): ?string
    {
        $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $title)));
        $key = rtrim($key, ' .');

        if (str_starts_with($key, 'the ')) {
            $key = substr($key, 4);
        }
        return preg_match('/[\p{L}\p{N}]/u', $key) === 1 ? $key : null;
    }
}
