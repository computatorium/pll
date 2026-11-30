<?php

namespace Util\View;

use Handler\{LoginHandler, SettingsHandler};
use Util\{Pager, Text};
use Util\Http\{Response, Url};

/**
 * This class provides static methods for generating the HTML for:
 * - page header & footers
 * - pagination
 * - icons from the public/icons dir
 *
 * Call {@see self::header()} and {@see self::footer()} around the page content.
 *
 * @see self::header()
 * @see self::footer()
 * @see self::pagination()
 */
final class Page
{
    /* @var array<string, array{string, string, ?string}> The items on the navigation menu or sidebar. */
    private const MENU = [
        'index.php' => ['inbox', 'Letters', null],
        'packages.php' => ['package', 'Packages', null],
        'prisoners.php' => ['users', 'Prisoners', null],
        'books.php' => ['book-open', 'Books', null],
        'donate.php' => ['book-plus', 'Add book', 'manage_inventory'],
        'report.php' => ['chart-column', 'Shipping report', 'view_reports'],
    ];

    /**
     * This method echoes the HTML for the page header, including the <head> section, navigation menu, and any flashed messages or errors.
     * It opens the main content area; call {@see self::footer()} after rendering the content.
     *
     * @see Response::takeFlash()
     *
     * @param string $title The title of the page, which will be displayed in the <title> tag and as an <h1> heading.
     * @param string $active The href of the currently active menu item. This is used to highlight the active menu item in the navigation.
     * @param string $error An optional error message to display at the top of the page. If empty, no error message is shown.
     * @return void
     */
    public static function header(string $title, string $active = '', string $error = ''): void
    {
        $user = LoginHandler::user();
        $organization = SettingsHandler::settings()['organization_name'] ?? SettingsHandler::DEFAULT_NAME;
        $kiosk = SettingsHandler::kioskMode();

        $script = Url::script();
        $current = fn($href) => $active === $href ? ' aria-current="page"' : '';
        $bodyClasses = implode(' ', array_filter([$user !== null ? 'signed-in' : '', $kiosk ? 'kiosk' : '']));

        $flash = Response::takeFlash();
        ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Text::escape($title) ?> - <?= Text::escape($organization) ?></title>
    <link rel="icon" href="icons/book-open.svg">
    <link rel="stylesheet" href="css/style.css">
    <script type="module" src="js/app.js"></script>
</head>
<body class="<?= Text::escape($bodyClasses) ?>">
<a class="skip" href="#main">Skip to content</a>
<header>
    <div>
        <strong><a href="index.php"><?= Text::escape($organization) ?></a></strong>
        <?php if ($user !== null): ?>
            <details id="account">
                <summary>
                    <?= Text::escape(LoginHandler::actor()['name']) ?>
                    <?php if (!$kiosk): ?><small><?= Text::escape($user['username']) ?></small><?php endif ?>
                </summary>
                <nav aria-label="Account">
                    <a href="settings.php"<?= $current('settings.php') ?>>Settings</a>
                    <?php if ($kiosk && $script !== 'switch.php'): ?>
                        <a href="<?= Text::escape(Url::page('switch.php', ['return_to' => Url::current()])) ?>">Switch volunteer</a>
                    <?php endif ?>
                    <form method="post" action="logout.php">
                        <?php Form::csrfField() ?>
                        <button>Sign out</button>
                    </form>
                </nav>
            </details>
        <?php elseif ($script !== 'login.php'): ?>
            <a href="login.php">Sign in</a>
        <?php endif ?>
    </div>
    <?php if ($user !== null): ?>
        <button type="button" id="menu-button" aria-controls="menu" aria-expanded="false" hidden><?= self::icon('menu') ?> Menu</button>
        <nav id="menu" aria-label="Main">
            <?php foreach (self::MENU as $href => [$icon, $text, $permission]): ?>
                <?php if ($permission === null || LoginHandler::can($permission)): ?>
                    <a href="<?= Text::escape($href) ?>"<?= $current($href) ?>><?= self::icon($icon) ?> <?= Text::escape($text) ?></a>
                <?php endif ?>
            <?php endforeach ?>
        </nav>
    <?php endif ?>
</header>
<main id="main" tabindex="-1">
    <h1><?= Text::escape($title) ?></h1>
    <?php if ($flash !== ''): ?>
        <p class="notice" role="status"><?= Text::escape($flash) ?></p>
    <?php endif ?>
    <?php if ($error !== ''): ?>
        <p class="error" role="alert"><?= Text::escape($error) ?></p>
    <?php endif ?>
        <?php
    }

    /**
     * This method echoes the closing tags for the main content area and the HTML document opened by {@see self::header()}.
     *
     * @see self::header()
     * @return void
     */
    public static function footer(): void
    {
        echo "</main>\n</body>\n</html>\n";
    }

    /**
     * This method generates the HTML for a pagination control, which allows users to navigate through multiple pages of results.
     * It echoes the result range and previous and next links when there is more than one page.
     * Links use {@see Url::page()} to keep the current filters.
     *
     * @see Pager::paginate() to create the $pager array.
     * @param array $pager An associative array containing pagination information.
     * @param array $params An associative array of query parameters for each pagination link.
     * @param string $fragment A URL fragment (e.g., "#volunteers") to append to each pagination link.
     * @param string $label The label for the pagination control used for ARIA.
     * @return void
     */
    public static function pagination(array $pager, array $params, string $fragment = '', string $label = 'Pages'): void
    {
        if ($pager['last'] < 2) {
            return;
        }

        $neighbors = ['prev' => ['Previous', $pager['number'] - 1], 'next' => ['Next', $pager['number'] + 1]];
        ?>
        <nav class="pages" aria-label="<?= Text::escape($label) ?>">
            Results <?= $pager['offset'] + 1 ?>-<?= min($pager['offset'] + $pager['limit'], $pager['total']) ?> of <?= $pager['total'] ?>
            <?php foreach ($neighbors as $rel => [$text, $number]): ?>
                <?php if ($number >= 1 && $number <= $pager['last']): ?>
                    <?php $href = Url::page(Url::script(), [...$params, $pager['key'] => $number > 1 ? $number : null]) . $fragment ?>
                    <a class="button" rel="<?= Text::escape($rel) ?>" href="<?= Text::escape($href) ?>"><?= Text::escape($text) ?></a>
                <?php endif ?>
            <?php endforeach ?>
        </nav>
        <?php
    }

    /**
     * This method reads an SVG from the public icons directory and marks it as decorative for {@see self::header()}.
     * {@see \file_get_contents()} reads the local icon file before the SVG markup is updated.
     *
     * @see https://www.php.net/manual/en/function.file-get-contents.php
     *
     * @see self::MENU
     * @param string $name The icon filename without the .svg extension.
     * @return string The SVG markup with aria-hidden set to true.
     */
    private static function icon(string $name): string
    {
        $svg = file_get_contents(__DIR__ . '/../../../public/icons/' . $name . '.svg');

        return str_replace('<svg', '<svg aria-hidden="true"', $svg);
    }
}
