<?php

use Handler\{LoginHandler, PackageHandler, UserError};
use Util\Text;
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Block, Form, Page};

require __DIR__ . '/../bootstrap.php';

// Make sure the user has permission to package books.
Session::requirePermission('pack_packages');

// Find the letter and get the selected copies from the request.
$letterId = Request::getPositiveInt('letter') ?? Response::notFound('letter');
$letter = PackageHandler::findPickList($letterId) ?? Response::notFound('letter');
$back = Url::returnTarget(Request::get('return_to'), 'index.php');
$action = Request::action(['pack']);
$selected = Request::postInts('copies');
$error = '';

// Pack the selected copies, or reload the pick list if packing fails.
if ($action === 'pack') {
    try {
        $packageId = PackageHandler::pack($letterId, Request::postPositiveInt('prison_id'), $selected, LoginHandler::actor()['volunteer_id']);
        Response::redirect(Url::page('packages.php', ['id' => $packageId]), "Package #$packageId packed for {$letter['prisoner']}.");
    } catch (UserError $problem) {
        $error = $problem->getMessage();
        $letter = PackageHandler::findPickList($letterId) ?? Response::notFound('letter');
    }
}

// Get the current prison and matching copies for the pick list.
$prison = $letter['prison'];
$copies = $letter['copies'];

Page::header('Pick copies', 'index.php', $error);
?>
<section>
    <h2><?= Text::escape($letter['prisoner']) ?></h2>
    <dl>
        <dt>Current prison</dt>
        <dd><?= Text::escape($prison['label'] ?? 'None') ?></dd>
        <dt>Requested subjects</dt>
        <dd><?= Text::escape($letter['wants'] ?? 'None') ?></dd>
        <dt>Do not send</dt>
        <dd><?= Text::escape($letter['do_not_send'] ?? 'None') ?></dd>
        <dt>Notes</dt>
        <dd><?= nl2br(Text::escape($letter['notes'] === '' ? 'None' : $letter['notes']), false) ?></dd>
    </dl>
    <?php if ($letter['unavailable'] === null): ?>
        <h3>Restrictions</h3>
        <?php Block::restrictions($letter['restrictions'], "Book bans apply throughout the prison system ({$prison['system_name']}).") ?>
    <?php endif ?>
</section>

<section>
    <?php if ($letter['unavailable'] !== null): ?>
        <p><?= Text::escape($letter['unavailable']) ?></p>
        <?php if ($letter['open_package_id'] !== null): ?>
            <p><a href="<?= Text::escape(Url::page('packages.php', ['id' => $letter['open_package_id']])) ?>">Package #<?= Text::escape($letter['open_package_id']) ?></a></p>
        <?php endif ?>
        <?php if ($letter['needs_subjects'] && LoginHandler::can('correct_letters')): ?>
            <p><a class="button primary" href="<?= Text::escape(Url::page('letter.php', ['letter' => $letterId, 'return_to' => $back])) ?>">Add subjects</a></p>
        <?php endif ?>
        <p><a href="<?= Text::escape($back) ?>">Back</a></p>
    <?php elseif ($copies === []): ?>
        <h2>Matching copies</h2>
        <p>No shelf copies match this letter's subject choices.</p>
        <p><a href="<?= Text::escape($back) ?>">Back</a></p>
    <?php else: ?>
        <h2>Matching copies</h2>
        <form method="post">
            <?php Form::csrfField() ?>
            <input type="hidden" name="prison_id" value="<?= Text::escape($prison['prison_id']) ?>">
            <p><?= $letter['can_pack'] ? 'Select one copy per book.' : 'No matching copies can be packed.' ?></p>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Format</th>
                            <th>Condition</th>
                            <th class="number">Weight (oz)</th>
                            <th>Issue</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($copies as $copy): ?>
                            <tr>
                                <th>
                                    <label class="choice">
                                        <?php if ($copy['block_reason'] === null): ?>
                                            <input type="checkbox" name="copies[]" value="<?= Text::escape($copy['copy_id']) ?>"<?= in_array($copy['copy_id'], $selected, true) ? ' checked' : '' ?>>
                                        <?php endif ?>
                                        #<?= Text::escape($copy['copy_id']) ?> - <?= Text::escape($copy['title']) ?>
                                    </label>
                                    <small><?= Text::escape($copy['authors']) ?></small>
                                </th>
                                <td><?= Text::escape(Text::humanize($copy['format'])) ?></td>
                                <td><?= Text::escape(Text::humanize($copy['condition'])) ?></td>
                                <td class="number"><?= Text::escape($copy['weight_oz'] ?? 'Unknown') ?></td>
                                <td><?= Text::escape($copy['block_reason'] ?? 'None') ?></td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <p class="actions">
                <?php if ($letter['can_pack']): ?>
                    <button class="primary" name="action" value="pack">Pack copies</button>
                <?php endif ?>
                <?php if ($selected !== []): ?>
                    <a class="button" href="<?= Text::escape(Url::page('pick.php', ['letter' => $letterId, 'return_to' => $back])) ?>">Clear selection</a>
                <?php endif ?>
                <a href="<?= Text::escape($back) ?>">Cancel</a>
            </p>
        </form>
    <?php endif ?>
</section>
<?php Page::footer();
