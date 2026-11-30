<?php

use Handler\{BookHandler, LoginHandler, PrisonHandler};
use Util\Text;
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in.
Session::requireSignIn();

// Find the requested copy.
$copyId = Request::getPositiveInt('copy') ?? Response::notFound('book copy');
$copy = BookHandler::findCopy($copyId) ?? Response::notFound('book copy');

// Prepare navigation and inventory permissions.
$back = Url::returnTarget(Request::get('return_to'), 'books.php');
$copyUrl = Url::page('book.php', ['copy' => $copyId, 'return_to' => $back]);
$discardUrl = Url::page('discard.php', ['copy' => $copyId, 'return_to' => $copyUrl]);
$canManage = LoginHandler::can('manage_inventory');

// Get the catalog details and copy history.
$subjects = BookHandler::subjects($copy['work_id']);
$bans = PrisonHandler::bans($copy['work_id']);
$discards = BookHandler::discardHistory($copyId);
$packages = BookHandler::packageHistory($copyId);

Page::header($copy['title'], 'books.php');
?>
<p><a href="<?= Text::escape($back) ?>">Back</a></p>
<div class="columns">
    <section>
        <h2>Copy #<?= Text::escape($copyId) ?></h2>
        <dl>
            <dt>Status</dt><dd><?= Text::escape(BookHandler::COPY_STATUSES[$copy['status']]) ?></dd>
            <dt>Condition</dt><dd><?= Text::escape(Text::humanize($copy['condition'])) ?></dd>
            <dt>Received</dt><dd><time><?= Text::escape($copy['received_on']) ?></time></dd>
            <dt>Notes</dt><dd><?= Text::escape($copy['notes'] === '' ? 'None' : $copy['notes']) ?></dd>
            <?php if ($copy['status'] === 'discarded'): ?>
                <dt>Discarded</dt><dd><time><?= Text::escape($copy['discarded_on']) ?></time> (<?= Text::escape($copy['reason']) ?>)</dd>
            <?php endif ?>
        </dl>
        <?php if ($canManage && $copy['status'] === 'shelf'): ?>
            <a class="button danger" href="<?= Text::escape($discardUrl) ?>">Discard copy</a>
        <?php elseif ($canManage && $copy['status'] === 'discarded'): ?>
            <form method="post" action="<?= Text::escape($discardUrl) ?>">
                <?php Form::csrfField() ?>
                <button name="action" value="restore">Restore copy</button>
            </form>
        <?php endif ?>
    </section>
    <section>
        <h2>Catalog</h2>
        <dl>
            <dt>Authors</dt><dd><?= Text::escape($copy['authors'] ?? 'Unknown') ?></dd>
            <dt>ISBN</dt><dd><?= Text::escape($copy['isbn'] ?? 'None') ?></dd>
            <dt>Format</dt><dd><?= Text::escape(Text::humanize($copy['format'])) ?></dd>
            <dt>Edition weight</dt><dd><?= Text::escape($copy['weight_oz'] === null ? 'Unknown. Required for packages with weight limits.' : "{$copy['weight_oz']} oz") ?></dd>
            <dt>First published</dt><dd><?= Text::escape($copy['first_published'] ?? 'Unknown') ?></dd>
            <dt>Subjects</dt><dd><?= Text::escape($subjects === [] ? 'None' : implode(', ', $subjects)) ?></dd>
            <dt>Maps</dt><dd><?= $copy['has_maps'] ? 'Yes' : 'No' ?></dd>
            <dt>Open Library</dt><dd><a href="https://openlibrary.org/works/<?= Text::escape($copy['ol_key']) ?>"><?= Text::escape($copy['ol_key']) ?></a></dd>
        </dl>
    </section>
</div>

<?php if ($bans !== []): ?>
    <h2>Book bans</h2>
    <ul>
        <?php foreach ($bans as $ban): ?>
            <li><?= Text::escape($ban['system_name']) ?> - <?= Text::escape($ban['raw_title']) ?>
                <?php if ($ban['raw_author'] !== ''): ?>by <?= Text::escape($ban['raw_author']) ?><?php endif ?>
                <?php if ($ban['banned_on'] !== null): ?> - <time><?= Text::escape($ban['banned_on']) ?></time><?php endif ?>
                <?php if ($ban['reason'] !== null): ?> (<?= Text::escape($ban['reason']) ?>)<?php endif ?></li>
        <?php endforeach ?>
    </ul>
<?php endif ?>

<?php if ($discards !== []): ?>
    <h2>Discard history</h2>
    <ul>
        <?php foreach ($discards as $discard): ?>
            <li>Discarded <time><?= Text::escape($discard['discarded_on']) ?></time> (<?= Text::escape($discard['reason']) ?>).
                Restored <time><?= Text::escape($discard['restored_on']) ?></time> by <?= Text::escape($discard['name']) ?>.</li>
        <?php endforeach ?>
    </ul>
<?php endif ?>

<h2>Package history</h2>
<?php if ($packages === []): ?>
    <p>No packages.</p>
<?php else: ?>
    <ul>
        <?php foreach ($packages as $package): ?>
            <li><a href="<?= Text::escape(Url::page('packages.php', ['id' => $package['package_id']])) ?>#package-heading">Package #<?= Text::escape($package['package_id']) ?></a>
                - Packed <time><?= Text::escape($package['packed_on']) ?></time>
                <?php if ($package['shipped_on'] !== null): ?> - Shipped <time><?= Text::escape($package['shipped_on']) ?></time><?php endif ?>
                <?php if ($package['returned_on'] !== null): ?> - Returned <time><?= Text::escape($package['returned_on']) ?></time><?php endif ?></li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<?php Page::footer();
