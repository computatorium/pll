<?php

namespace Util\Http;

/**
 * This class provides methods for reading and validating query and form parameters.
 * The text methods send a 400 response if a value contains invalid UTF-8.
 * Use {@see self::get()} for query parameters and {@see self::post()} for submitted fields.
 *
 * @see Response::badRequest()
 */
final class Request
{
    /**
     * This constant represents the maximum positive integer value for a 32-bit signed integer.
     * It is used to validate positive integer inputs.
     */
    public const INT_MAX = 2147483647;

    /**
     * Constant message used for invalid form submissions.
     */
    private const INVALID_FORM = 'Go back, reload the form, and submit it again.';

    /**
     * This method checks if the current HTTP request method is POST.
     * This check is used by {@see self::action()}.
     *
     * @return bool True if the request method is POST, false otherwise.
     *
     * @see self::post()
     */
    public static function isPost(): bool
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    /**
     * This method returns the value of a GET parameter from the request, trimmed of whitespace.
     * Text is read through {@see self::text()}.
     * If the parameter is not set, it returns an empty string.
     * A non-string parameter also returns an empty string.
     *
     * @param string $name The name of the GET parameter to retrieve.
     * @return string The trimmed value of the GET parameter, or an empty string if not set.
     *
     * @see self::getRaw()
     */
    public static function get(string $name): string
    {
        return trim(self::text($_GET[$name] ?? ''));
    }

    /**
     * This method returns the value of a POST parameter from the request, trimmed of whitespace.
     * Text is read through {@see self::text()}.
     * If the parameter is not set, it returns an empty string.
     * A non-string parameter also returns an empty string.
     *
     * @param string $name The name of the POST parameter to retrieve.
     * @return string The trimmed value of the POST parameter, or an empty string if not set.
     *
     * @see self::postRaw()
     */
    public static function post(string $name): string
    {
        return trim(self::text($_POST[$name] ?? ''));
    }

    /**
     * This method retrieves the **raw** value of a GET parameter from the request *without* trimming whitespace.
     * See {@see self::get()} for the trimmed value.
     * If the parameter is not set, it returns an empty string.
     * A non-string parameter also returns an empty string.
     *
     * @param string $name The name of the GET parameter to retrieve.
     * @return string The raw value of the GET parameter, or an empty string if not set.
     *
     * @see self::text()
     */
    public static function getRaw(string $name): string
    {
        return self::text($_GET[$name] ?? '');
    }

    /**
     * This method retrieves the **raw** value of a POST parameter from the request *without* trimming whitespace.
     * See {@see self::post()} for the trimmed value.
     * If the parameter is not set, it returns an empty string.
     * A non-string parameter also returns an empty string.
     *
     * @param string $name The name of the POST parameter to retrieve.
     * @return string The raw value of the POST parameter, or an empty string if not set.
     *
     * @see self::text()
     */
    public static function postRaw(string $name): string
    {
        return self::text($_POST[$name] ?? '');
    }

    /**
     * This method validates if a given value is a positive integer within the range of 1 to {@see self::INT_MAX}.
     * This validator is used by {@see self::postInts()}.
     * If the value is valid, it returns the integer, otherwise, it returns null.
     * {@see \filter_var()} checks the integer format and the allowed range.
     *
     * @param mixed $value The value to validate as a positive integer.
     * @return int|null The positive integer if valid, or null if invalid.
     *
     * @see \filter_var()
     * @see https://www.php.net/manual/en/function.filter-var.php
     * @see https://www.php.net/manual/en/filter.constants.validation.php#constant.filter-validate-int
     */
    public static function positiveInt(mixed $value): ?int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::INT_MAX]]);

        return $number === false ? null : $number;
    }

    /**
     * This method retrieves a GET parameter as a positive integer.
     * The value is validated by {@see self::positiveInt()}.
     * It sends a 400 response for a nonempty value that fails integer validation.
     *
     * @param string $name The name of the GET parameter to retrieve.
     * @return int|null The positive integer, or null if {@see self::get()} gives an empty string.
     */
    public static function getPositiveInt(string $name): ?int
    {
        $value = self::get($name);
        $number = self::positiveInt($value);

        if ($value !== '' && $number === null) {
            Response::badRequest('This link is invalid. Go back and try again.');
        }

        return $number;
    }

    /**
     * This method retrieves a POST parameter as a positive integer.
     * The value is validated by {@see self::positiveInt()}.
     *
     * @param string $name The name of the POST parameter to retrieve.
     * @return int|null The positive integer, or null if the value is empty or fails integer validation.
     *
     * @see self::post()
     */
    public static function postPositiveInt(string $name): ?int
    {
        return self::positiveInt(self::post($name));
    }

    /**
     * This method retrieves an array of positive integers from a POST parameter.
     * It validates each value in the array with {@see self::positiveInt()}.
     * If any value is invalid, it sends a bad request response.
     * Values are deduplicated with {@see \array_unique()}.
     *
     * @param string $name The name of the POST parameter to retrieve.
     * @return int[] An array of unique positive integers from the POST parameter.
     */
    public static function postInts(string $name): array
    {
        $numbers = [];

        foreach ((array) ($_POST[$name] ?? []) as $value) {
            $number = self::positiveInt($value);
            if ($number === null) {
                Response::badRequest(self::INVALID_FORM);
            }
            $numbers[] = $number;
        }

        return array_values(array_unique($numbers));
    }

    /**
     * This method, on POST, requires an allowed action. Other request methods have no action.
     * Invalid actions are rejected with {@see Response::badRequest()}.
     *
     * @param string[] $allowed The action names accepted by the page.
     * @return string The submitted action on POST, or an empty string for other requests.
     *
     * @see self::isPost()
     */
    public static function action(array $allowed): string
    {
        if (!self::isPost()) {
            return '';
        }

        $action = self::post('action');
        if (!in_array($action, $allowed, true)) {
            Response::badRequest(self::INVALID_FORM);
        }

        return $action;
    }

    /**
     * This method checks the UTF-8 encoding of a request string and sends a 400 response for invalid text.
     * Invalid text is rejected with {@see Response::badRequest()}.
     * It passes UTF-8 to {@see \mb_check_encoding()} to match the encoding used by the app's pages.
     *
     * @param mixed $value The request value to read as text.
     * @return string The original string, or an empty string for a non-string value.
     *
     * @see \mb_check_encoding()
     */
    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            Response::badRequest('Some text could not be read. Go back and try again.');
        }

        return $value;
    }
}
