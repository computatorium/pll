<?php

use Handler\{LoginHandler, PackageHandler, UserError};
use Util\{Date, Pager, Text};
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Block, Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in and has permission for the requested action.
Session::requireSignIn();

$permissions = ['ship' => 'ship_packages', 'readdress' => 'readdress_packages', 'unpack' => 'pack_packages'];
$action = Request::action(array_keys($permissions));
if ($action !== '') {
    Session::requirePermission($permissions[$action]);
}

// Get the selected package and filters from the request parameters.
$id = Request::getPositiveInt('id');
$search = Request::get('search');
$month = Request::get('month');
$error = '';
if ($month !== '' && !Date::isMonth($month)) {
    $error = 'Use YYYY-MM (e.g., 2025-03). Showing all months.';
    $month = '';
}

$filters = ['search' => $search, 'month' => $month, 'page' => Request::getPositiveInt('page')];
$state = ['id' => $id] + $filters;

// Ship, readdress, or unpack the selected package.
if ($action !== '') {
    if ($id === null) {
        Response::notFound('package');
    }

    $prisonId = Request::postPositiveInt('prison_id');
    $confirmed = Request::post('confirmed') === '1';
    $reviewFingerprint = Request::post('review_fingerprint');

    try {
        $message = match ($action) {
            'ship' => PackageHandler::ship($id, $prisonId, $confirmed, $reviewFingerprint),
            'readdress' => PackageHandler::readdress($id, $prisonId, $confirmed, $reviewFingerprint),
            'unpack' => PackageHandler::unpack($id, $confirmed),
        };
        Response::redirect(Url::page('packages.php', $action === 'unpack' ? $filters : $state), $message);
    } catch (UserError $problem) {
        $error = $problem->getMessage();
    }
}

// Load the selected package and determine which actions are available.
if ($id !== null) {
    $package = PackageHandler::find($id) ?? Response::notFound('package');

    $packed = $package['status'] === 'packed';
    $reviewPrison = $package['review_prison'];
    $nextAction = $package['next_action'];
    $canShip = $nextAction !== null && LoginHandler::can($permissions[$nextAction]);
}

// Retrieve the packages matching the filters and paginate the results.
$pager = Pager::paginate(PackageHandler::countPackages($search, $month));
$packages = PackageHandler::packages($search, $month, $pager['limit'], $pager['offset']);

Page::header('Packages', 'packages.php', $error);
?>
<form method="get" class="filters">
    <label>
        Prisoner name
        <input type="search" name="search" value="<?= Text::escape($search) ?>">
    </label>
    <label>
        Packing month
        <input type="month" name="month" min="<?= Date::EARLIEST_MONTH ?>" max="9999-12" placeholder="YYYY-MM" value="<?= Text::escape($month) ?>">
    </label>
    <button>Search</button>
</form>

<div class="columns">
    <?php if ($id !== null): ?>
        <section>
            <h2 id="package-heading">Package #<?= Text::escape($id) ?></h2>
            <dl>
                <dt>Prisoner</dt>
                <dd><a href="<?= Text::escape(Url::page('prisoner.php', ['id' => $package['prisoner_id']])) ?>"><?= Text::escape($package['prisoner']) ?></a></dd>
                <dt>Addressed to</dt>
                <dd><?= Text::escape($package['destination']) ?></dd>
                <?php if ($package['address_changed']): ?>
                    <dt>Current prison</dt>
                    <dd><?= Text::escape($reviewPrison['label']) ?></dd>
                <?php endif ?>
                <dt>Packed</dt>
                <dd><time><?= Text::escape($package['packed_on']) ?></time> by <?= Text::escape($package['packer']) ?></dd>
                <dt>Shipped</dt>
                <?php if ($package['shipped_on'] === null): ?>
                    <dd>Not shipped</dd>
                <?php else: ?>
                    <dd><time><?= Text::escape($package['shipped_on']) ?></time></dd>
                <?php endif ?>
                <dt>Returned</dt>
                <?php if ($package['returned_on'] === null): ?>
                    <dd>Not returned</dd>
                <?php else: ?>
                    <dd><time><?= Text::escape($package['returned_on']) ?></time></dd>
                <?php endif ?>
                <?php if ($package['return_reason'] !== ''): ?>
                    <dt>Return reason</dt>
                    <dd><?= Text::escape($package['return_reason']) ?></dd>
                <?php endif ?>
                <?php if ($package['return_notes'] !== ''): ?>
                    <dt>Return notes</dt>
                    <dd><?= Text::escape($package['return_notes']) ?></dd>
                <?php endif ?>
            </dl>

            <?php if ($packed): ?>
                <h3>Restrictions at <?= Text::escape($reviewPrison['name']) ?></h3>
                <?php Block::restrictions($package['restrictions']) ?>
                <?php if ($package['problems'] !== []): ?>
                    <h4>Package issues</h4>
                    <ul>
                        <?php foreach ($package['problems'] as $issue): ?>
                            <li><?= Text::escape($issue) ?></li>
                        <?php endforeach ?>
                    </ul>
                <?php endif ?>
            <?php endif ?>

            <h3>Copies</h3>
            <ul>
                <?php foreach ($package['copies'] as $copy): ?>
                    <li>
                        #<?= Text::escape($copy['copy_id']) ?> - <?= Text::escape($copy['title']) ?>
                        <small><?= Text::escape($copy['authors']) ?></small>
                        <?php if ($packed): ?>
                            <div>
                                <?= Text::escape(Text::humanize($copy['format'])) ?> - <?= Text::escape(Text::humanize($copy['condition'])) ?> -
                                <?= Text::escape($copy['weight_oz'] === null ? 'Weight unknown' : "{$copy['weight_oz']} oz") ?> -
                                <?= $copy['has_maps'] ? 'Contains maps' : 'No maps recorded' ?>
                            </div>
                            <?php if ($copy['block_reason'] !== null): ?>
                                <strong><?= Text::escape($copy['block_reason']) ?></strong>
                            <?php endif ?>
                        <?php endif ?>
                    </li>
                <?php endforeach ?>
            </ul>

            <?php if ($package['unavailable'] !== null): ?>
                <p><?= Text::escape($package['unavailable']) ?></p>
            <?php endif ?>
            <?php if ($canShip): ?>
                <form method="post">
                    <?php Form::csrfField() ?>
                    <input type="hidden" name="prison_id" value="<?= Text::escape($package['current_prison_id']) ?>">
                    <input type="hidden" name="review_fingerprint" value="<?= Text::escape($package['review_fingerprint']) ?>">
                    <?php if ($nextAction === 'readdress'): ?>
                        <p>Check the copies against the current prison's restrictions and bans. Unpack to choose different copies.</p>
                        <label class="choice"><input type="checkbox" name="confirmed" value="1" required> Restrictions reviewed</label>
                    <?php elseif ($package['needs_review']): ?>
                        <label class="choice"><input type="checkbox" name="confirmed" value="1" required> Approve shipment</label>
                    <?php endif ?>
                    <p class="actions"><button class="primary" name="action" value="<?= Text::escape($nextAction) ?>"><?= $nextAction === 'readdress' ? 'Update address' : 'Mark shipped' ?></button></p>
                </form>
            <?php endif ?>
            <?php if ($packed && LoginHandler::can($permissions['unpack'])): ?>
                <form method="post">
                    <?php Form::csrfField() ?>
                    <p>Unpacking deletes the package record. Return its copies to the shelf.</p>
                    <label class="choice"><input type="checkbox" name="confirmed" value="1" required> Confirm unpacking</label>
                    <p class="actions"><button class="danger" name="action" value="unpack">Unpack package</button></p>
                </form>
            <?php endif ?>
            <?php if ($package['status'] === 'shipped' && LoginHandler::can('record_returns')): ?>
                <p><a class="button primary" href="<?= Text::escape(Url::page('return.php', ['package' => $id, 'return_to' => Url::page('packages.php', $state)])) ?>">Record return</a></p>
            <?php endif ?>
        </section>
    <?php endif ?>

    <div>
        <?php if ($packages === []): ?>
            <p><?= $search === '' && $month === '' ? 'No packages.' : 'No matching packages.' ?></p>
        <?php else: ?>
            <div id="packages" class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Package</th>
                            <th>Prisoner</th>
                            <th>Status</th>
                            <th class="number">Copies</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($packages as $row): ?>
                            <tr>
                                <th><a href="<?= Text::escape(Url::page('packages.php', ['id' => $row['package_id']] + $filters)) ?>#package-heading">#<?= Text::escape($row['package_id']) ?></a></th>
                                <td><?= Text::escape($row['prisoner']) ?></td>
                                <td><?= Text::escape(Text::humanize($row['status'])) ?></td>
                                <td class="number"><?= Text::escape($row['copy_count']) ?></td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <?php Page::pagination($pager, $state, '#packages') ?>
        <?php endif ?>
    </div>
</div>
<?php Page::footer();
