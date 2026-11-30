<?php

namespace Util\Http;

/**
 * This class builds page URLs and checks return targets within the application.
 * {@see Session::requireSignIn()} uses these URLs to return the user after sign-in.
 *
 * @see Session::requireSignIn()
 */
final class Url
{
    /**
     * This method constructs a string URL for a page with optional query (GET) parameters.
     * The current page URL is built by {@see self::current()}.
     * If the $params array is empty, it returns just the page name.
     * If it has parameters, it appends them as a query string to the page name.
     * Null and empty-string values are omitted.
     * {@see \http_build_query()} encodes the remaining parameter names and values.
     *
     * @see \http_build_query() for how the query/GET params is constructed.
     * @param string $page The name of the page, like "index.php", "book.php", etc.
     * @param array $params Optional associative array of query paramater names and values to append to the URL.
     * @return string
     *   The page name with its query string appended when any parameters remain.
     * @see https://www.php.net/manual/en/function.http-build-query.php
     */
    public static function page(string $page, array $params = []): string
    {
        $query = array_filter($params, fn($value) => $value !== null && $value !== '');

        return $query === [] ? $page : $page . '?' . http_build_query($query);
    }

    /**
     * This method returns the {@see \basename()} of the currently running script.
     * The script name is used by {@see self::current()}.
     * This is *usually* the PHP requested by the client.
     *
     * @see https://www.php.net/manual/en/reserved.variables.server.php for info on $_SERVER['SCRIPT_FILENAME'].
     * @return string The name of the currently running script.
     */
    public static function script(): string
    {
        return basename($_SERVER['SCRIPT_FILENAME']);
    }

    /**
     * This method rebuilds the current page's URL from the entry script and query parameters.
     * The URL is built by {@see self::page()}.
     *
     * @return string The current page's URL.
     *
     * @see self::script()
     */
    public static function current(): string
    {
        return self::page(self::script(), $_GET);
    }

    /**
     * This method checks if the given URL is a valid return target for the application.
     * This is used with the return URL supplied by {@see Session::requireSignIn()}.
     * If the URL is valid, it returns the URL; otherwise, it returns the default URL (index.php).
     *
     * @param string $url The relative URL to check for validity.
     * @param string $default The default URL to return if the given URL is not valid. Defaults to 'index.php'.
     * @return string
     *   The accepted return URL, including its query string, or the fallback.
     *
     * @see self::current()
     */
    public static function returnTarget(string $url, string $default = 'index.php'): string
    {
        $page = explode('?', $url, 2)[0];
        $isPage = preg_match('/^[a-z_]+\.php$/D', $page) === 1 && is_file(__DIR__ . '/../../../public/' . $page);

        return $isPage && !in_array($page, ['login.php', 'logout.php'], true) ? $url : $default;
    }
}
