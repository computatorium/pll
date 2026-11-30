<?php

namespace Util\Http;

use Util\Text;
use Util\View\Page;

/**
 * This class sends redirects, renders error pages, and serves CSV downloads.
 * It also stores and retrieves flash messages for redirects.
 * Error pages use {@see Page::header()} and {@see Page::footer()}.
 *
 * @see Page
 */
final class Response
{
    /**
     * This method sends a 303 redirect response to the client, directing them to the specified URL.
     *  If a message is provided, it is stored in the session to be flashed on the next page load.
     * The page header reads this message through {@see self::takeFlash()}.
     * The method then exits the script to ensure no more output is sent.
     * {@see \header()} sends the Location header with a 303 status code.
     *
     * @param string $url The URL to redirect the client to. This could be a URL or relative path.
     * @param string $message An optional message to be stored in the session and flashed after the redirect.
     * @return never because it exits the script after sending the redirect header.
     *
     * @see \header()
     */
    public static function redirect(string $url, string $message = ''): never
    {
        // Store the message in the session if it's not empty, so it can be shown after the redirect.
        if ($message !== '') {
            $_SESSION['flash'] = $message;
        }

        header('Location: ' . $url, true, 303);
        exit;
    }

    /**
     * This method retrieves and removes a flash message from the session.
     * The flash message is set by the {@see self::redirect()} method and is meant to inform the user of a state change or error.
     *
     * @return string The message that was stored in the session, or an empty string if there wasn't one.
     *
     * @see \Util\View\Page::header()
     */
    public static function takeFlash(): string
    {
        // Retrieve the flash message from the session, if it exists, and unset it.
        $flash = $_SESSION['flash'] ?? '';
        unset($_SESSION['flash']);

        // Return the retrieved message, or '' if there was no message.
        return $flash;
    }

    /**
     * This method sends an HTTP failure response to the client.
     * The response uses {@see \Util\View\Page::header()} to render its title.
     * You can specify the status code, title and message to be displayed.
     * The script exits after sending the response to ensure no further output is sent.
     *
     * @param int $status
     *   The HTTP status code for the response.
     * @param string $title
     *   The title and main heading of the error page.
     * @param string $message
     *   The message shown below the error heading.
     * @return never
     */
    public static function fail(int $status, string $title, string $message): never
    {
        http_response_code($status);
        Page::header($title);

        echo '<p>' . Text::escape($message) . "</p>\n";
        echo "<p><a href=\"index.php\">Home</a></p>\n";

        Page::footer();
        exit;
    }

    /**
     * This method sends a 400 Bad Request response to the client with a specified message.
     * It uses the {@see self::fail()} method to send the response and exit the script.
     *
     * @param string $message The message to display to the user.
     * @return never because it exits the script after sending the error.
     *
     * @see Request::action()
     */
    public static function badRequest(string $message): never
    {
        self::fail(400, 'Invalid request', $message);
    }

    /**
     * This method sends a 404 Not Found response to the client with a specified subject.
     * It uses the {@see self::fail()} method to send the response and exit the script.
     *
     * @param string $what The subject that was not found, e.g., "book", "copy", volunteer, etc.
     * @return never because it exits the script after sending the error.
     *
     * @see self::badRequest()
     */
    public static function notFound(string $what): never
    {
        self::fail(404, 'Not found', "We could not find that $what.");
    }

    /**
     * This method generates and sends a CSV to the client.
     * Shipping report rows can be supplied by {@see \Handler\ReportHandler::csvRows()}.
     * It sets the Content-Type to text/csv and the Content-Disposition to attachment with the first argument's filename.
     * The second argument is an array of column names, and the third argument
     * is an array of rows.
     * {@see \fputcsv()} writes the header and data rows, quoting fields as needed.
     *
     * @param string $filename
     *   The filename to suggest for the CSV download.
     * @param array $columns
     *   The column names in the order they appear in the CSV.
     * @param array $rows
     *   The values for each data row, in column order.
     * @return never because it exits the script after sending the CSV.
     *
     * @see \fputcsv()
     * @see https://www.php.net/manual/en/function.fputcsv.php
     */
    public static function csv(string $filename, array $columns, array $rows): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $file = fopen('php://output', 'w');
        fputcsv($file, $columns, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($file, $row, ',', '"', '');
        }

        exit;
    }
}
