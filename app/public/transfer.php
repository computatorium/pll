<?php

use Handler\{PackageHandler, PrisonHandler, PrisonerHandler, UserError};
use Util\{Date, Pager, Text};
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Block, Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user has permission to transfer prisoners.
Session::requirePermission('transfer_prisoners');

// Get the prisoner and return target from the request parameters.
$id = Request::getPositiveInt('prisoner') ?? Response::notFound('prisoner');
$prisoner = PrisonerHandler::find($id) ?? Response::notFound('prisoner');
$released = $prisoner['released_on'] !== null;
$back = Url::returnTarget(Request::get('return_to'), Url::page('prisoner.php', ['id' => $id]));

// Get the available destinations and determine whether a transfer is allowed.
$destinations = PrisonerHandler::destinations($prisoner);
$canTransfer = PrisonerHandler::canTransfer($prisoner);

// Get the selected destination and transfer details from the form.
$action = Request::action(['show_restrictions', 'save']);
$prisonId = Request::postPositiveInt('prison_id');
$destination = $prisonId === null ? null : $destinations[$prisonId] ?? null;
$placedOn = $action === '' ? Date::today() : Request::post('placed_on');
$notes = Request::post('notes');
$error = '';

// Save the placement and return to the previous page.
if ($action === 'save') {
    try {
        PrisonerHandler::transfer($id, $prisonId, $placedOn, $notes);
        Response::redirect($back, "Placement saved for {$prisoner['name']} at {$destination['name']}.");
    } catch (UserError $problem) {
        $error = $problem->getMessage();
    }
}

// Retrieve the placement history and packages waiting to be shipped.
$historyPager = Pager::paginate(PrisonerHandler::countPlacements($id), 'moves_page');
$placements = PrisonerHandler::placements($id, $historyPager['limit'], $historyPager['offset']);
$packages = PackageHandler::unshippedFor($id);

// Determine whether this is a first placement and which restrictions to show.
$firstPrison = $prisoner['prison_id'] === null;
$targetPrisonId = $destination['prison_id'] ?? $prisoner['prison_id'];

Page::header(($firstPrison ? 'Set prison for ' : 'Transfer ') . $prisoner['name'], 'prisoners.php', $error);
?>
<div class="columns">
    <div>
        <dl>
            <dt>Prisoner number</dt>
            <dd><?= Text::escape($prisoner['prisoner_number']) ?></dd>
            <dt><?= $released ? 'Last recorded prison' : 'Current prison' ?></dt>
            <dd><?= Text::escape($prisoner['prison_label'] ?? 'None recorded') ?></dd>
        </dl>

        <?php if ($released): ?>
            <p><?= Text::escape($prisoner['name']) ?> was released on <time><?= Text::escape($prisoner['released_on']) ?></time>.</p>
        <?php elseif ($destinations === []): ?>
            <p><?= $firstPrison ? 'No prisons recorded in this system.' : 'No other prisons in this system.' ?></p>
        <?php else: ?>
            <?php if (!$canTransfer): ?>
                <p>The earliest transfer date is <time><?= Text::escape($prisoner['first_free_day']) ?></time>.</p>
            <?php endif ?>
            <form method="post">
                <?php Form::csrfField() ?>
                <label>
                    New prison
                    <select name="prison_id" required>
                        <option value="">Select prison</option>
                        <?php foreach ($destinations as $prison): ?>
                            <option value="<?= Text::escape($prison['prison_id']) ?>"<?= $prison['prison_id'] === $prisonId ? ' selected' : '' ?>><?= Text::escape($prison['name']) ?></option>
                        <?php endforeach ?>
                    </select>
                </label>
                <?php if ($canTransfer): ?>
                    <label>
                        <?= $firstPrison ? 'Placement date' : 'Transfer date' ?>
                        <input type="date" name="placed_on" min="<?= Text::escape($prisoner['first_free_day']) ?>" max="<?= Text::escape(Date::today()) ?>" value="<?= Text::escape($placedOn) ?>" required>
                    </label>
                    <label>
                        Notes (optional)
                        <input name="notes" maxlength="<?= Text::NOTES_MAX ?>" value="<?= Text::escape($notes) ?>">
                    </label>
                <?php endif ?>
                <p class="actions">
                    <?php if ($canTransfer): ?>
                        <button class="primary" name="action" value="save"><?= $firstPrison ? 'Set prison' : 'Record transfer' ?></button>
                    <?php endif ?>
                    <button name="action" value="show_restrictions">Show restrictions</button>
                    <a href="<?= Text::escape($back) ?>">Cancel</a>
                </p>
            </form>
        <?php endif ?>
    </div>

    <div>
        <?php if ($destination !== null): ?>
            <h2>Restrictions at <?= Text::escape($destination['name']) ?></h2>
            <?php Block::restrictions(PrisonHandler::restrictions($destination['prison_id'])) ?>
        <?php endif ?>

        <?php Block::placementHistory($placements, 'history-heading') ?>
        <?php Page::pagination($historyPager, ['prisoner' => $id, 'return_to' => Request::get('return_to')], '#history-heading', 'Pages of prison history') ?>

        <h2>Unshipped packages</h2>
        <?php if ($packages === []): ?>
            <p>No unshipped packages.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($packages as $package): ?>
                    <li>
                        <a href="<?= Text::escape(Url::page('packages.php', ['id' => $package['package_id']])) ?>#package-heading">Package #<?= Text::escape($package['package_id']) ?></a>
                        to <?= Text::escape($package['prison']) ?>
                        <?php if ($package['prison_id'] !== $targetPrisonId): ?>
                            <small>Packed for another prison.</small>
                        <?php endif ?>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </div>
</div>
<?php Page::footer();
