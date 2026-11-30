<?php

namespace Util;

/**
 * This class formats text for display and builds patterns for searches.
 * Use {@see self::escape()} for HTML and {@see self::like()} for SQL LIKE patterns.
 *
 * @see self::escape()
 * @see self::like()
 */
final class Text
{
    /** @var int The maximum length of a short note. */
    public const NOTES_MAX = 255;

    /**
     * This method escapes text for HTML output, including quoted attribute values. This helps prevent XSS attacks where HTML is passed as input.
     * The flag ENT_QUOTES converts double and single quotes to HTML (&quot; or &#039;).
     * ENT_SUBSTITUTE replaces invalid characters with a Unicode replacement character (U+FFFD).
     * {@see \Util\View\Page::header()} uses this method for page text and attributes.
     * {@see \htmlspecialchars()} applies these flags when escaping HTML special characters.
     *
     * @see https://www.php.net/manual/en/function.htmlspecialchars.php
     * @param mixed $text The text to escape for HTML output.
     * @return string The escaped text with special characters in HTML-safe format.
     */
    public static function escape(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * This method replaces underscores with spaces and capitalizes the first letter for display.
     * Pass the result to {@see self::escape()} when displaying it in HTML.
     * {@see \ucfirst()} uppercases an initial lowercase ASCII letter.
     *
     * @param string $value The value to turn into a display label.
     * @return string The formatted display label.
     *
     * @see https://www.php.net/manual/en/function.ucfirst.php
     */
    public static function humanize(string $value): string
    {
        return ucfirst(str_replace('_', ' ', $value));
    }

    /**
     * This method builds a LIKE pattern for a literal substring, escaping wildcards and backslashes.
     * {@see \Handler\PrisonerHandler::searchConditions()} uses it to search prisoner records.
     * {@see \addcslashes()} adds a backslash before percent signs, underscores, and backslashes.
     *
     * @param string $search The literal substring to find.
     * @return string The escaped substring between SQL LIKE wildcards.
     *
     * @see https://www.php.net/manual/en/function.addcslashes.php
     */
    public static function like(string $search): string
    {
        return '%' . addcslashes($search, '%_\\') . '%';
    }
}
