<?php

namespace Util;

use DateTime;

/**
 * This class formats today's date and validates dates and months used by the app.
 * Use {@see self::problem()} for a complete date and {@see self::isMonth()} for a month.
 *
 * @see self::problem()
 * @see self::isMonth()
 */
final class Date
{
    public const EARLIEST = '1000-01-01';
    public const EARLIEST_MONTH = '1000-01';

    /**
     * This method returns today's date in YYYY-MM-DD format in the configured time zone.
     * {@see self::problem()} uses it as the latest valid date.
     * {@see \date()} uses the default time zone set by the application bootstrap.
     *
     * @return string Today's date in YYYY-MM-DD format.
     *
     * @see https://www.php.net/manual/en/function.date.php
     */
    public static function today(): string
    {
        return date('Y-m-d');
    }

    /**
     * This method returns an error message for a date outside the allowed range or in the wrong format.
     * It returns null for a valid YYYY-MM-DD date from $earliest through today.
     * The year must be at least 1000; {@see self::today()} supplies the upper bound.
     * It compares the input with the formatted result of {@see DateTime::createFromFormat()} to catch invalid days that roll over.
     *
     * @param string $date The date entered in the form.
     * @param string $earliest The earliest allowed date in YYYY-MM-DD format.
     * @return string|null The validation message, or null if the date is valid.
     *
     * @see self::EARLIEST
     * @see DateTime::createFromFormat()
     * @see https://www.php.net/manual/en/datetime.createfromformat.php
     */
    public static function problem(string $date, string $earliest = self::EARLIEST): ?string
    {
        // Compare the formatted date with the input because PHP can roll invalid days forward.
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date < self::EARLIEST) {
            return 'Enter a valid date.';
        }

        if ($date < $earliest) {
            return 'Enter a date on or after ' . DateTime::createFromFormat('!Y-m-d', $earliest)->format('F j, Y') . '.';
        }

        if ($date > self::today()) {
            return "Enter today's date or an earlier date.";
        }

        return null;
    }

    /**
     * This method checks for a valid YYYY-MM month on or after January 1000.
     * For complete dates, use {@see self::problem()}.
     * It compares the input with the formatted result from {@see DateTime::createFromFormat()} to catch months that roll into the next year.
     *
     * @param string $month The month to validate.
     * @return bool True if the month is valid and within the allowed range.
     *
     * @see self::EARLIEST_MONTH
     * @see DateTime::createFromFormat()
     * @see https://www.php.net/manual/en/datetime.createfromformat.php
     */
    public static function isMonth(string $month): bool
    {
        $parsed = DateTime::createFromFormat('!Y-m', $month);

        return $parsed !== false && $parsed->format('Y-m') === $month && $month >= self::EARLIEST_MONTH;
    }
}
