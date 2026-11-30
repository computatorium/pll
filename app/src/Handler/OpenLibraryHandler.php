<?php

namespace Handler;

use Util\Isbn;

/**
 * This class fetches Open Library editions and prepares their details for the catalog.
 * {@see OpenLibraryHandler::fetchWorkEditions()} supplies the choices for the edition picker.
 *
 * @see BookHandler::importEdition()
 */
final class OpenLibraryHandler
{
    /** @var string The base URL for Open Library requests. */
    private const HOST = 'https://openlibrary.org';
    /** @var string The common pattern for the portion of an Open Library ID before its suffix. */
    private const ID_PATTERN = 'OL[0-9]{1,17}';
    /** @var array<string, string> The ID suffix for each Open Library collection. */
    private const KEY_SUFFIXES = ['books' => 'M', 'works' => 'W', 'authors' => 'A'];
    /** @var list<string> The placeholders treated as missing names or titles. */
    private const BLANK_NAMES = ['', 'na', 'n/a', 'nan', 'none', 'null'];
    /** @var string The pattern for physical format labels that describe digital or audio editions. */
    private const DIGITAL_FORMAT = '/\b(?:e[ -]?books?|cd|kindle|digital|epub|html|mp3|computer (?:file|resource)|electronic (?:resource|book))\b|\baudio/i';
    /** @var array<string, string> The catalog format for each recognized binding term. */
    private const FORMAT_WORDS = [
        'mass' => 'mass_market',
        'spiral' => 'spiral',
        'hard' => 'hardcover',
        'cloth' => 'hardcover',
        'library' => 'hardcover',
        'paper' => 'paperback',
        'soft' => 'paperback',
    ];

    /** @var float The number of grams in one ounce. */
    private const GRAMS_PER_OUNCE = 28.349523125;

    /** @var array<string, int|float> A mapping of weight units to their equivalent in ounces. */
    private const OUNCES_PER_UNIT = [
        'oz' => 1,
        'ounce' => 1,
        'ounces' => 1,
        'lb' => 16,
        'lbs' => 16,
        'pound' => 16,
        'pounds' => 16,
        'g' => 1 / self::GRAMS_PER_OUNCE,
        'gram' => 1 / self::GRAMS_PER_OUNCE,
        'grams' => 1 / self::GRAMS_PER_OUNCE,
        'kg' => 1000 / self::GRAMS_PER_OUNCE,
    ];

    /**
     * This method returns the uppercase work or edition ID from an Open Library ID, path, or URL.
     * {@see BookHandler::catalogKey()} uses this to accept Open Library IDs.
     * {@link https://www.php.net/manual/en/function.preg-match.php preg_match()} extracts the ID and any collection from the input.
     *
     * @param string $typed The Open Library ID, path, or URL.
     * @return string|null The normalized ID, or null if the input is invalid.
     */
    public static function id(string $typed): ?string
    {
        $pattern = '~^(?:(?:https?://openlibrary\.org)?/(?:(works)|(books))/)?(' . self::ID_PATTERN . '[WM])(?:[/?#].*)?$~i';
        if (preg_match($pattern, $typed, $match) !== 1) {
            return null;
        }

        $key = strtoupper($match[3]);
        $expectsWork = $match[1] !== '';
        if (($expectsWork || $match[2] !== '') && self::isWorkKey($key) !== $expectsWork) {
            return null;
        }

        return $key;
    }

    /**
     * This method checks whether a normalized Open Library ID has the work suffix W.
     * {@see OpenLibraryHandler::id()} normalizes IDs before this check.
     * {@link https://www.php.net/manual/en/function.str-ends-with.php str_ends_with()} compares the suffix.
     *
     * @param string $key The normalized Open Library ID.
     * @return bool Whether the ID identifies a work.
     */
    public static function isWorkKey(string $key): bool
    {
        return str_ends_with($key, 'W');
    }

    /**
     * This method fetches one page of editions for an Open Library work and filters the choices for import.
     * {@see OpenLibraryHandler::editionChoice()} filters each result.
     * {@link https://www.php.net/manual/en/function.array-filter.php array_filter()} drops the skipped editions.
     *
     * @param string $workKey The normalized Open Library work ID.
     * @param int $limit The maximum number of entries to request.
     * @param int $offset The number of unfiltered entries to skip.
     * @return array{total: int, editions: list<array>} The unfiltered total and the choices on this page.
     * @throws UserError If the work is missing or the request fails.
     */
    public static function fetchWorkEditions(string $workKey, int $limit, int $offset): array
    {
        $response = self::fetch("/works/$workKey/editions.json?limit=$limit&offset=$offset")
            ?? throw new UserError('Work not found in Open Library. Check the work ID.');

        if (!is_int($response['size'] ?? null) || !is_array($response['entries'] ?? null)) {
            throw self::invalidResponse();
        }

        // The total includes skipped editions because offsets refer to the full list.
        $choices = array_map(self::editionChoice(...), $response['entries']);
        return ['total' => $response['size'], 'editions' => array_values(array_filter($choices))];
    }

    /**
     * This method fetches the details of a specific edition by ISBN or OLID from OpenLibrary.
     * {@see BookHandler::importEdition()} uses these details to populate the catalog.
     * {@link https://www.php.net/manual/en/function.array-unique.php array_unique()} collapses repeated work IDs.
     *
     * @param string $key The ISBN or OLID of the edition to fetch.
     * @return array|null An associative array containing the edition details, or null if the edition is not found.
     * @throws UserError If the response from OpenLibrary is invalid or if the edition is digital/audio or has no title.
     * @throws UserError If OpenLibrary is busy or unavailable, or if the edition does not correspond to a single work.
     */
    public static function fetchEdition(string $key): ?array
    {
        $isIsbn = ctype_digit($key);
        $bibkey = ($isIsbn ? 'ISBN:' : 'OLID:') . $key;

        $response = self::fetch("/api/books?format=json&jscmd=details&bibkeys=$bibkey");
        if ($response === null || $response === []) {
            return null;
        }

        $details = $response[$bibkey]['details'] ?? null;
        if (count($response) !== 1 || !is_array($details)) {
            throw self::invalidResponse();
        }

        $editionKey = isset($details['key']) ? self::key($details, 'books') : null;
        if (!$isIsbn && $editionKey !== $key) {
            throw self::invalidResponse();
        }

        $isbns = self::isbns($details);
        if ($isIsbn && $isbns === []) {
            $isbns = [$key];
        } elseif ($isIsbn && !in_array($key, $isbns, true)) {
            throw self::invalidResponse();
        }

        $format = self::format(self::text($details['physical_format'] ?? null));
        if ($format === null) {
            throw new UserError('Open Library lists this edition as digital or audio. Choose a print edition.');
        }

        $title = self::text($details['title'] ?? null);
        if (in_array(strtolower($title), self::BLANK_NAMES, true)) {
            throw new UserError('This edition has no title in Open Library. Try another edition.');
        }

        $workKeys = array_unique(array_map(fn($work) => self::key($work, 'works'), self::items($details, 'works')));
        if (count($workKeys) !== 1) {
            throw new UserError('This edition must link to one work in Open Library. Try another edition.');
        }

        $authors = [];
        foreach (self::items($details, 'authors') as $author) {
            $name = self::text($author['name'] ?? null);
            if (!in_array(strtolower($name), self::BLANK_NAMES, true)) {
                $authors[self::key($author, 'authors')] = $name;
            }
        }
        ksort($authors);

        $subjects = array_map(self::text(...), self::items($details, 'subjects'));

        return [
            'work_key' => $workKeys[0],
            'edition_key' => $editionKey,
            'isbn' => $isIsbn ? $key : ($isbns[0] ?? null),
            'isbns' => $isbns,
            'title' => $title,
            'format' => $format,
            'weight_oz' => self::parseWeight(self::text($details['weight'] ?? null)),
            'has_maps' => array_filter($subjects, self::isMapSubject(...)) !== [],
            'authors' => $authors,
        ];
    }

    /**
     * This method builds a picker entry, returning null for digital or audio formats and invalid data.
     * {@see OpenLibraryHandler::format()} filters digital and audio editions.
     *
     * @param mixed $entry The Open Library edition entry.
     * @return array|null The picker entry, or null if it is skipped.
     */
    private static function editionChoice(mixed $entry): ?array
    {
        try {
            $format = self::text($entry['physical_format'] ?? null);
            $title = self::text($entry['title'] ?? null);
            if (self::format($format) === null || in_array(strtolower($title), self::BLANK_NAMES, true)) {
                return null;
            }

            return [
                'edition_key' => self::key($entry, 'books'),
                'title' => $title,
                'date' => self::text($entry['publish_date'] ?? null),
                'publisher' => implode(', ', array_map(self::text(...), self::items($entry, 'publishers'))),
                'format' => $format,
                'isbn' => self::firstIsbn($entry),
            ];
        } catch (UserError) {
            return null;
        }
    }

    /**
     * This method requests and decodes an Open Library response, returning null for a 404.
     * {@see OpenLibraryHandler::fetchEdition()} uses this to retrieve edition details.
     * {@link https://www.php.net/manual/en/function.json-decode.php json_decode()} reads the response as an associative array.
     *
     * @param string $path The path and query for the Open Library request.
     * @return array|null The decoded response, or null if the resource is not found.
     * @throws UserError If the request fails or the response cannot be decoded as an array.
     * @see https://www.php.net/manual/en/context.http.php
     * @see https://www.php.net/manual/en/reserved.variables.httpresponseheader.php
     */
    private static function fetch(string $path): ?array
    {
        $context = stream_context_create(['http' => [
            'timeout' => 10,
            'user_agent' => 'PrisonerLendingLibrary/1.0 (student project)',
            'ignore_errors' => true,
        ]]);
        $json = @file_get_contents(self::HOST . $path, false, $context);

        // A redirect can produce multiple status lines. Use the final status.
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }

        if ($status === 404) {
            return null;
        }
        if ($status === 429) {
            throw new UserError('Open Library is busy. Try again shortly.');
        }
        if ($status < 200 || $status >= 300 || $json === false) {
            error_log("Open Library request failed (HTTP status $status)");
            throw new UserError('Open Library is unavailable. Try again later.');
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw self::invalidResponse();
        }
        return $data;
    }

    /**
     * This method creates the error shown for a malformed Open Library response.
     * {@see UserError} is shown to the user when Open Library sends invalid data.
     *
     * @return UserError The error for a malformed response.
     */
    private static function invalidResponse(): UserError
    {
        return new UserError('Open Library sent an invalid response. Try again later.');
    }

    /**
     * This method collapses whitespace in a text field and treats null as empty text.
     * {@see OpenLibraryHandler::fetchEdition()} uses this to normalize text fields.
     *
     * @param mixed $value The text field from Open Library.
     * @return string The normalized text.
     * @throws UserError If the field is neither a string nor null.
     * @see https://www.php.net/manual/en/function.preg-replace.php
     */
    private static function text(mixed $value): string
    {
        if ($value !== null && !is_string($value)) {
            throw self::invalidResponse();
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $value));
    }

    /**
     * This method returns an array field as a list and uses an empty list for a missing field.
     * {@see OpenLibraryHandler::fetchEdition()} uses these lists for works, authors, and subjects.
     * {@link https://www.php.net/manual/en/function.array-values.php array_values()} resets the list indexes.
     *
     * @param mixed $data The Open Library data containing the field.
     * @param string $field The list field to read.
     * @return list<mixed> The values from the field.
     * @throws UserError If a present, non-null field is not an array.
     */
    private static function items(mixed $data, string $field): array
    {
        $list = $data[$field] ?? [];
        if (!is_array($list)) {
            throw self::invalidResponse();
        }
        return array_values($list);
    }

    /**
     * This method extracts the ID from a response path for the requested collection.
     * {@see OpenLibraryHandler::fetchEdition()} extracts work and author IDs with this method.
     *
     * @param mixed $entry The Open Library data containing a key path.
     * @param string $collection The collection expected in the path.
     * @return string The Open Library ID from the path.
     * @throws UserError If the path is missing or the collection and ID suffix do not match.
     */
    private static function key(mixed $entry, string $collection): string
    {
        $key = is_array($entry) ? ($entry['key'] ?? null) : null;
        $pattern = '~^/' . $collection . '/(' . self::ID_PATTERN . self::KEY_SUFFIXES[$collection] . ')$~D';

        if (!is_string($key) || preg_match($pattern, $key, $match) !== 1) {
            throw self::invalidResponse();
        }
        return $match[1];
    }

    /**
     * This method returns the first valid ISBN as ISBN-13, checking the ISBN-13 field first.
     * {@see Isbn::normalize()} validates and normalizes each ISBN.
     *
     * @param mixed $entry The Open Library data containing ISBN fields.
     * @return string|null The first normalized ISBN, or null if no valid ISBN is listed.
     */
    private static function firstIsbn(mixed $entry): ?string
    {
        return self::isbns($entry)[0] ?? null;
    }

    /**
     * This method lists normalized ISBNs with ISBN-13 entries first.
     * {@see Isbn::normalize()} validates each listed ISBN.
     *
     * @param mixed $entry The Open Library edition data.
     * @return list<string> The valid ISBNs in preference order.
     */
    private static function isbns(mixed $entry): array
    {
        $isbns = [];
        foreach (array_merge(self::items($entry, 'isbn_13'), self::items($entry, 'isbn_10')) as $value) {
            $isbn = is_string($value) ? Isbn::normalize($value) : null;
            if ($isbn !== null) {
                $isbns[] = $isbn;
            }
        }

        return array_values(array_unique($isbns));
    }

    /**
     * This method maps binding text to a catalog format and returns null for digital or audio formats.
     * {@see OpenLibraryHandler::editionChoice()} uses this to filter picker entries.
     * {@link https://www.php.net/manual/en/function.str-contains.php str_contains()} checks whether a binding contains a recognized term.
     *
     * @param string $text The physical format described by Open Library.
     * @return string|null The catalog format, or null for digital or audio editions.
     */
    private static function format(string $text): ?string
    {
        if (preg_match(self::DIGITAL_FORMAT, $text) === 1) {
            return null;
        }

        $lower = strtolower($text);
        foreach (self::FORMAT_WORDS as $word => $format) {
            if (str_contains($lower, $word)) {
                return $format;
            }
        }
        // Keep editions with a missing or unrecognized binding.
        return 'other';
    }

    /**
     * This method checks for the words map, maps, or atlases, or for atlas at the end of a subject.
     * {@see OpenLibraryHandler::fetchEdition()} uses this to set the map flag.
     *
     * @param string $subject The Open Library subject text.
     * @return bool Whether the subject indicates a map or atlas.
     */
    private static function isMapSubject(string $subject): bool
    {
        return preg_match('/\b(?:maps?|atlases)\b|\batlas$/i', $subject) === 1;
    }

    /**
     * This method converts a number with a supported unit into ounces rounded to one decimal place.
     * {@see OpenLibraryHandler::fetchEdition()} uses this for imported edition weights.
     * {@link https://www.php.net/manual/en/function.round.php round()} fits the value to the catalog's weight precision.
     *
     * @param string $text The weight and unit provided by Open Library.
     * @return float|null The weight in ounces, or null if the value or unit is unsupported.
     */
    private static function parseWeight(string $text): ?float
    {
        $parsed = preg_match('/^(\d*\.?\d+)\s*([a-z]+)$/i', $text, $match) === 1;
        $perUnit = $parsed ? (self::OUNCES_PER_UNIT[strtolower($match[2])] ?? null) : null;

        return $perUnit === null ? null : round((float) $match[1] * $perUnit, 1);
    }
}
