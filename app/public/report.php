<?php

use Handler\ReportHandler;
use Util\{Pager, Text};
use Util\Http\{Request, Response, Session};
use Util\View\Page;

require __DIR__ . '/../bootstrap.php';

// Ensure the user can view reports.
Session::requirePermission('view_reports');

// Get the available filters and validate the request parameters.
$years = ReportHandler::years();
$states = ReportHandler::states();

$year = Request::getPositiveInt('year');
$year = in_array($year, $years, true) ? $year : null;
$state = Request::get('state');
$state = in_array($state, $states, true) ? $state : '';

// If a CSV export has been requested, generate and send the CSV file to the user.
// The filename is formatted like `books-by-prison-2026-CA.csv`, or `books-by-prison-all-years-all.csv`.
if (Request::get('export') === 'csv') {
    $fileYear = $year ?? 'all-years';
    $fileState = $state === '' ? 'all' : $state;
    Response::csv("books-by-prison-$fileYear-$fileState.csv", ReportHandler::CSV_HEADINGS, ReportHandler::csvRows($year, $state));
}

// Retrieve the totals and paginate the results by prison.
$totals = ReportHandler::totals($year, $state);
$pager = Pager::paginate($totals['prisons']);
$rows = ReportHandler::booksShippedPerPrison($year, $state, $pager['limit'], $pager['offset']);

// Prepare the figures and filter options for display.
$figures = [
    'Prisons with shipments' => number_format($totals['prisons']),
    'States with shipments' => number_format($totals['states']),
    'Prisoners with shipments' => number_format($totals['prisoners']),
    'Packages shipped' => number_format($totals['packages']),
    'Copies shipped' => number_format($totals['books']),
    'Copies per package' => $totals['books_per_package'],
    'Packages returned' => number_format($totals['returned']),
    'Return rate' => $totals['return_rate'],
];

$selects = [
    'year' => ['Year shipped', 'All years', $years, $year],
    'state' => ['State', 'All states', $states, $state],
];

Page::header('Shipping report', 'report.php');
?>
<form method="get" class="filters">
    <?php foreach ($selects as $name => [$heading, $allLabel, $options, $selected]): ?>
        <label>
            <?= Text::escape($heading) ?>
            <select name="<?= Text::escape($name) ?>">
                <option value=""><?= Text::escape($allLabel) ?></option>
                <?php foreach ($options as $option): ?>
                    <option value="<?= Text::escape($option) ?>"<?= $option === $selected ? ' selected' : '' ?>><?= Text::escape($option) ?></option>
                <?php endforeach ?>
            </select>
        </label>
    <?php endforeach ?>
    <button>Apply</button>
    <button name="export" value="csv">Export CSV</button>
</form>

<section>
    <h2><?= Text::escape($year ?? 'All years') ?> - <?= Text::escape($state === '' ? 'All states' : $state) ?></h2>
    <dl class="totals">
        <?php foreach ($figures as $name => $figure): ?>
            <div><dt><?= Text::escape($name) ?></dt><dd><?= Text::escape($figure) ?></dd></div>
        <?php endforeach ?>
    </dl>
</section>

<?php if ($rows === []): ?>
    <p>No shipments match these filters.</p>
<?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <?php foreach (ReportHandler::CSV_HEADINGS as $column => $heading): ?>
                        <th<?= $column >= 2 ? ' class="number"' : '' ?>><?= Text::escape($heading) ?></th>
                    <?php endforeach ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <th><?= Text::escape($row['name']) ?></th>
                        <td><?= Text::escape($row['state']) ?></td>
                        <td class="number"><?= Text::escape($row['prisoners']) ?></td>
                        <td class="number"><?= Text::escape($row['packages']) ?></td>
                        <td class="number"><?= Text::escape($row['books']) ?></td>
                        <td class="number"><?= Text::escape($row['returned']) ?></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <?php Page::pagination($pager, ['year' => $year, 'state' => $state]) ?>
<?php endif ?>
<?php Page::footer();
