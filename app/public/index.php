<?php

use Handler\{LetterHandler, LoginHandler};
use Util\{Pager, Text};
use Util\Http\{Request, Session, Url};
use Util\View\{Block, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in.
Session::requireSignIn();

// Get the filters from the request parameters.
$statuses = LetterHandler::LETTER_STATUSES;
$status = Request::get('status');
$status = isset($statuses[$status]) ? $status : 'waiting';
$sort = Request::get('sort') === 'newest' ? 'newest' : 'oldest';
$filters = ['status' => $status === 'waiting' ? null : $status, 'sort' => $sort === 'oldest' ? null : $sort];

// Determine the user's permissions to pack or correct letters.
$canCorrect = LoginHandler::can('correct_letters');
$canPack = LoginHandler::can('pack_packages');
$showActions = $status !== 'packed' && ($canCorrect || $canPack);

// Retrieve the letters from the database and paginate the results.
$pager = Pager::paginate(LetterHandler::countLetters($status));
$letters = LetterHandler::letters($status, $sort, $pager['limit'], $pager['offset']);
$listUrl = Url::page('index.php', [...$filters, 'page' => $pager['param']]);

Page::header('Letters', 'index.php');
?>
<form method="get" class="filters">
    <label>
        Status
        <select name="status">
            <?php foreach ($statuses as $option => $details): ?>
                <option value="<?= Text::escape($option) ?>"<?= $option === $status ? ' selected' : '' ?>><?= Text::escape($details['label']) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>
        Sort
        <select name="sort">
            <option value="oldest">Oldest first</option>
            <option value="newest"<?= $sort === 'newest' ? ' selected' : '' ?>>Newest first</option>
        </select>
    </label>
    <button>Apply</button>
</form>
<?php if (LoginHandler::can('log_letters')): ?>
    <p class="actions"><a class="button primary" href="<?= Text::escape(Url::page('letter.php', ['return_to' => $listUrl])) ?>">Log letter</a></p>
<?php endif ?>

<?php if ($letters === []): ?>
    <p><?= Text::escape($statuses[$status]['empty']) ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Received</th>
                    <th>Prisoner</th>
                    <th>Prison</th>
                    <th>Requested subjects</th>
                    <?php if ($status === 'waiting'): ?>
                        <th class="number">Days waiting</th>
                    <?php endif ?>
                    <?php if ($showActions): ?>
                        <th>Action</th>
                    <?php endif ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($letters as $letter): ?>
                    <tr>
                        <td><time><?= Text::escape($letter['received_on']) ?></time></td>
                        <th><a href="<?= Text::escape(Url::page('prisoner.php', ['id' => $letter['prisoner_id']])) ?>"><?= Text::escape($letter['prisoner']) ?></a></th>
                        <td><?php Block::prisonCell($letter['released_on'], $letter['prison']) ?></td>
                        <td><?= Text::escape($letter['requested_subjects'] ?? 'No subjects recorded') ?></td>
                        <?php if ($status === 'waiting'): ?>
                            <td class="number"><?= Text::escape($letter['days']) ?></td>
                        <?php endif ?>
                        <?php if ($showActions): ?>
                            <td>
                                <?php if ($letter['requested_subjects'] === null): ?>
                                    <?php if ($canCorrect): ?>
                                        <a href="<?= Text::escape(Url::page('letter.php', ['letter' => $letter['letter_id'], 'return_to' => $listUrl])) ?>">Add subjects</a>
                                    <?php endif ?>
                                <?php elseif ($canPack && $letter['released_on'] === null): ?>
                                    <?php if ($letter['prison'] === null): ?>
                                        <a href="<?= Text::escape(Url::page('prisoner.php', ['id' => $letter['prisoner_id']])) ?>"><?= LoginHandler::can('transfer_prisoners') ? 'Set prison' : 'View prisoner' ?></a>
                                    <?php else: ?>
                                        <a href="<?= Text::escape(Url::page('pick.php', ['letter' => $letter['letter_id'], 'return_to' => $listUrl])) ?>">Pick copies</a>
                                    <?php endif ?>
                                <?php endif ?>
                            </td>
                        <?php endif ?>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <?php Page::pagination($pager, $filters) ?>
<?php endif ?>
<?php Page::footer();
