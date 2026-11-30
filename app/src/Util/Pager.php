<?php

namespace Util;

use Util\Http\Request;

/**
 * This class calculates pagination data for lists.
 * {@see \Util\View\Page::pagination()} uses the result to render links for the list.
 *
 * @see self::paginate()
 * @see \Util\View\Page::pagination()
 */
final class Pager
{
    /**
     * This method creates an associative array containing pagination information based on:
     * - the total number of items
     * - the current page number
     * - the number of items to show per page
     * It defaults to the first page and caps the requested page at the last page.
     * It is used by {@see \Util\View\Page::pagination()} to generate pagination links.
     *
     * @see Request::getPositiveInt()
     * @param int $total The total number of items.
     * @param string $key The query parameter for the page number.
     * @param int $perPage The number of items to show per page.
     * @return array The pagination information as an associative array with the following keys:
     * - 'key': The key used for the page number in the query (GET) parameters.
     * - 'number': The current page number.
     * - 'param': The current page number if greater than 1, otherwise null.
     * - 'last': The number of the final page.
     * - 'total': The total number of items. Taken from the first parameter.
     * - 'limit': The number of items to show per page.
     * - 'offset': The number of items to skip before starting to collect the items for the current page.
     */
    public static function paginate(int $total, string $key = 'page', int $perPage = 25): array
    {
        $last = max(1, (int) ceil($total / $perPage));
        $number = min(Request::getPositiveInt($key) ?? 1, $last);

        return [
            'key' => $key,
            'number' => $number,
            'param' => $number > 1 ? $number : null,
            'last' => $last,
            'total' => $total,
            'limit' => $perPage,
            'offset' => ($number - 1) * $perPage,
        ];
    }
}
