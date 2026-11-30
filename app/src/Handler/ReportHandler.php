<?php

namespace Handler;

/**
 * This class gathers shipment statistics for the shipping report and CSV export.
 * {@see self::booksShippedPerPrison()} supplies the report rows.
 *
 * @see ReportHandler::totals()
 */
final class ReportHandler
{
    public const CSV_HEADINGS = ['Prison', 'State', 'Prisoners', 'Packages shipped', 'Copies shipped', 'Packages returned'];

    private const SHIPPED_PACKAGES = 'FROM shipments s
        JOIN packages pk ON pk.package_id = s.package_id
        JOIN letters l ON l.letter_id = pk.letter_id
        JOIN prisons p ON p.prison_id = pk.prison_id
        JOIN zip_codes z ON z.zip = p.zip
        LEFT JOIN returns r ON r.package_id = pk.package_id';

    private const BOOKS_IN_PACKAGE = '(SELECT COUNT(*) FROM package_items i WHERE i.package_id = pk.package_id)';

    private const COUNTS = 'COUNT(DISTINCT l.prisoner_id) AS prisoners, COUNT(*) AS packages,
        CAST(COALESCE(SUM(' . self::BOOKS_IN_PACKAGE . '), 0) AS UNSIGNED) AS books, COUNT(r.package_id) AS returned';

    /**
     * This method returns the years with shipments, newest first.
     * {@see ReportHandler::totals()} accepts a year as a filter.
     *
     * @return int[] The years with recorded shipments.
     */
    public static function years(): array
    {
        return DataHandler::column('SELECT DISTINCT YEAR(shipped_on) FROM shipments ORDER BY YEAR(shipped_on) DESC');
    }

    /**
     * This method returns the states where a prison is on file.
     * {@see ReportHandler::totals()} accepts a state as a filter.
     *
     * @return string[] The two-letter state codes in alphabetical order.
     */
    public static function states(): array
    {
        return DataHandler::column('SELECT DISTINCT z.state FROM prisons p JOIN zip_codes z ON z.zip = p.zip ORDER BY z.state');
    }

    /**
     * This method returns totals and rates for shipments matching the filters.
     * Returns are counted against the year the package shipped.
     * {@see ReportHandler::filter()} builds the shipment filters.
     * {@see number_format()} rounds the displayed rates to one decimal place.
     *
     * @param int|null $year The shipment year, or null for all years.
     * @param string $state The destination state code, or an empty string for all states.
     * @return array The shipment totals, books per package, and return rate.
     */
    public static function totals(?int $year, string $state): array
    {
        [$where, $params] = self::filter($year, $state);

        $sql = 'SELECT COUNT(DISTINCT p.prison_id) AS prisons, COUNT(DISTINCT z.state) AS states, ' . self::COUNTS . ' ' . self::SHIPPED_PACKAGES . " $where";
        $totals = DataHandler::row($sql, $params);
        $shipped = $totals['packages'] > 0;

        return [
            ...$totals,
            'books_per_package' => $shipped ? number_format($totals['books'] / $totals['packages'], 1) : '-',
            'return_rate' => $shipped ? number_format(100 * $totals['returned'] / $totals['packages'], 1) . '%' : '-',
        ];
    }

    /**
     * This method returns one page of shipping statistics grouped by prison.
     * {@see ReportHandler::perPrison()} builds the grouped query.
     *
     * @param int|null $year The shipment year, or null for all years.
     * @param string $state The destination state code, or an empty string for all states.
     * @param int $limit The maximum number of prisons to return.
     * @param int $offset The number of prisons to skip before this page.
     * @return array The prison names, states, and shipment counts for the page.
     */
    public static function booksShippedPerPrison(?int $year, string $state, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($year, $state);

        return DataHandler::rows(self::perPrison($where) . ' LIMIT ? OFFSET ?', [...$params, $limit, $offset]);
    }

    /**
     * This method returns all matching prison rows in CSV column order.
     * {@see ReportHandler::spreadsheetSafe()} protects text fields in the export.
     * {@see array_map()} puts each prison's text and count fields in {@see self::CSV_HEADINGS} order.
     *
     * @param int|null $year The shipment year, or null for all years.
     * @param string $state The destination state code, or an empty string for all states.
     * @return array The CSV data rows in the report's prison order.
     */
    public static function csvRows(?int $year, string $state): array
    {
        [$where, $params] = self::filter($year, $state);

        return array_map(fn(array $row) => [
            self::spreadsheetSafe($row['name']),
            self::spreadsheetSafe($row['state']),
            $row['prisoners'],
            $row['packages'],
            $row['books'],
            $row['returned'],
        ], DataHandler::rows(self::perPrison($where), $params));
    }

    /**
     * This method builds the shared query for the prison table and CSV export.
     * {@see ReportHandler::booksShippedPerPrison()} uses this query for the report.
     *
     * @param string $where The WHERE clause from {@see self::filter()}, or an empty string.
     * @return string The grouped shipment query.
     */
    private static function perPrison(string $where): string
    {
        return 'SELECT p.name, z.state, ' . self::COUNTS . ' ' . self::SHIPPED_PACKAGES . " $where"
            . ' GROUP BY p.prison_id, p.name, z.state ORDER BY books DESC, p.name, p.prison_id';
    }

    /**
     * This method builds the WHERE clause and bind values for the optional year and state filters.
     * {@see ReportHandler::totals()} uses these conditions and values.
     * {@see implode()} joins the active conditions with AND.
     *
     * @param int|null $year The shipment year, or null for all years.
     * @param string $state The destination state code, or an empty string for all states.
     * @return array The WHERE clause and its ordered bind values.
     */
    private static function filter(?int $year, string $state): array
    {
        $conditions = [];
        $params = [];

        if ($year !== null) {
            $conditions[] = 'YEAR(s.shipped_on) = ?';
            $params[] = $year;
        }

        if ($state !== '') {
            $conditions[] = 'z.state = ?';
            $params[] = $state;
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }

    /**
     * This method adds an apostrophe before text that begins like a spreadsheet formula.
     * {@see ReportHandler::csvRows()} applies this to exported text.
     * {@see str_contains()} checks the first character against the possible formula prefixes.
     *
     * @param string $text The text to export in a CSV cell.
     * @return string The cell text with an apostrophe when needed.
     */
    private static function spreadsheetSafe(string $text): string
    {
        $startsLikeFormula = $text !== '' && str_contains("=+-@\t\r", $text[0]);

        return $startsLikeFormula ? "'" . $text : $text;
    }
}
