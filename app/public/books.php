<?php

use Handler\{BookHandler, LoginHandler};
use Util\{Pager, Text};
use Util\Http\{Request, Session, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in.
Session::requireSignIn();

// Get the filters and inventory permissions.
$search = Request::get('search');
$status = Request::get('status');
if (!isset(BookHandler::COPY_STATUSES[$status])) {
    $status = '';
}
$filters = ['search' => $search, 'status' => $status];
$canManage = LoginHandler::can('manage_inventory');

// Retrieve the copies and paginate the results.
$pager = Pager::paginate(BookHandler::countCopies($search, $status));
$copies = BookHandler::copies($search, $status, $pager['limit'], $pager['offset']);
$listUrl = Url::page('books.php', $filters + ['page' => $pager['param']]);

Page::header('Books', 'books.php');
?>
<form method="get" class="filters">
    <label>
        Title or ISBN
        <input type="search" name="search" value="<?= Text::escape($search) ?>">
    </label>
    <label>
        Status
        <select name="status">
            <option value="">All statuses</option>
            <?php foreach (BookHandler::COPY_STATUSES as $option => $text): ?>
                <option value="<?= Text::escape($option) ?>"<?= $option === $status ? ' selected' : '' ?>><?= Text::escape($text) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <button>Search</button>
</form>
<?php if ($canManage): ?>
    <p class="actions"><a class="button primary" href="<?= Text::escape(Url::page('donate.php', ['return_to' => $listUrl])) ?>">Add book</a></p>
<?php endif ?>

<?php if ($copies === []): ?>
    <?php if ($search === '' && $status === ''): ?>
        <p>No copies.</p>
    <?php else: ?>
        <p>No matching copies.</p>
    <?php endif ?>
<?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Copy</th>
                    <th>Title</th>
                    <th>Condition</th>
                    <th>Status</th>
                    <?php if ($canManage): ?>
                        <th>Action</th>
                    <?php endif ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($copies as $copy): ?>
                    <tr>
                        <td>#<?= Text::escape($copy['copy_id']) ?></td>
                        <th><a href="<?= Text::escape(Url::page('book.php', ['copy' => $copy['copy_id'], 'return_to' => $listUrl])) ?>"><?= Text::escape($copy['title']) ?></a></th>
                        <td><?= Text::escape(Text::humanize($copy['condition'])) ?></td>
                        <td>
                            <?= Text::escape(BookHandler::COPY_STATUSES[$copy['status']]) ?>
                            <?php if ($copy['status'] === 'discarded'): ?>
                                (<?= Text::escape($copy['reason']) ?>)<br><small><time><?= Text::escape($copy['discarded_on']) ?></time></small>
                            <?php endif ?>
                        </td>
                        <?php if ($canManage): ?>
                            <td>
                                <?php if ($copy['status'] === 'shelf'): ?>
                                    <a class="button danger" href="<?= Text::escape(Url::page('discard.php', ['copy' => $copy['copy_id'], 'return_to' => $listUrl])) ?>">Discard copy</a>
                                <?php elseif ($copy['status'] === 'discarded'): ?>
                                    <form method="post" action="<?= Text::escape(Url::page('discard.php', ['copy' => $copy['copy_id'], 'return_to' => $listUrl])) ?>">
                                        <?php Form::csrfField() ?>
                                        <button name="action" value="restore">Restore copy</button>
                                    </form>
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
