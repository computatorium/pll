<?php

namespace Util;

/**
 * This class provides static methods for validating and normalizing ISBNs.
 * {@see self::normalize()} converts a valid ISBN-10 or ISBN-13 to an ISBN-13.
 *
 * @see self::normalize()
 */
final class Isbn
{
    /**
     * This method normalizes an ISBN string by removing whitespace and hyphens.
     * It also converts ISBN10 to ISBN13 and validates the check digit.
     * If the input is invalid, it returns null. {@see self::isbn13CheckDigit()} calculates the ISBN13 check digit.
     *
     * @param string $isbn The ISBN10 or ISBN13 string to normalize.
     * @return string|null The normalized ISBN13 string, or null if the input is invalid.
     */
    public static function normalize(string $isbn): ?string
    {
        // Remove whitespace and hyphens using RegEx and convert to uppercase (so X => 10).
        $isbn = strtoupper(preg_replace('/[\s-]+/', '', $isbn));

        // If the ISBN is already in ISBN13 format, validate the check digit and return it.
        if (preg_match('/^97[89][0-9]{10}$/', $isbn) === 1) {
            return $isbn[12] === (string) self::isbn13CheckDigit(substr($isbn, 0, 12)) ? $isbn : null;
        }

        // Since we didn't match ISBN13, check if it's a valid ISBN10. If not, return null, since its invalid
        if (preg_match('/^[0-9]{9}[0-9X]$/', $isbn) !== 1) {
            return null;
        }

        // Check the ISBN digit for ISBN10.
        $sum = 0;
        foreach (str_split($isbn) as $position => $character) {
            $sum += ($character === 'X' ? 10 : (int) $character) * (10 - $position);
        }
        if ($sum % 11 !== 0) {
            return null;
        }

        // Convert ISBN10 to ISBN13
        $isbn13Body = '978' . substr($isbn, 0, 9);
        // Calculate the check digit for the ISBN13
        return $isbn13Body . self::isbn13CheckDigit($isbn13Body);
    }

    /**
     * This method calculates the ISBN-13 check digit from the first 12 digits for {@see self::normalize()}.
     *
     * @param string $digits The first 12 digits of the ISBN-13.
     * @return int The check digit from 0 through 9.
     */
    private static function isbn13CheckDigit(string $digits): int
    {
        $sum = 0;

        foreach (str_split($digits) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }
}
