<?php

use Handler\{BookHandler, OpenLibraryHandler, PrisonHandler, UserError};
use Util\{Pager, Text};
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Form, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user can manage inventory.
Session::requirePermission('manage_inventory');

/* @var int The number of editions to show per page. */
const EDITIONS_PER_PAGE = 12;

// Identify the requested catalog work or edition.
$action = Request::action(['import', 'add_copy', 'save_weight', 'confirm_match']);
$entered = Request::isPost() ? Request::post('isbn') : Request::get('isbn');
$key = BookHandler::catalogKey($entered);
$workKey = $key !== null && OpenLibraryHandler::isWorkKey($key) ? $key : null;
$edition = $key !== null && $workKey === null ? BookHandler::findEdition($key) : null;
$offerImport = $key !== null && $workKey === null && $edition === null;
$needsEdition = $action !== 'import' || !$offerImport;

// The picker keeps the searched work in the URL and posts the chosen edition.
$searchedKey = OpenLibraryHandler::id(Request::get('isbn'));
$pickerWorkKey = $action === 'import' && $searchedKey !== null && OpenLibraryHandler::isWorkKey($searchedKey) ? $searchedKey : null;

// Get the copy details and return destination.
$back = Url::returnTarget(Request::get('return_to'), 'donate.php');
$condition = $action === 'add_copy' ? Request::post('condition') : BookHandler::DEFAULT_CONDITION;
$subjectIds = Request::postInts('subjects');
$notes = Request::post('notes');
$weight = Request::post('weight_oz');
$choices = null;
$error = '';

// Gets the ISBN/OLID for the selected edition, if there is one.
$editionKey = fn(array $book) => $book['isbn'] ?? $book['ol_key'];
// Gets the URL to donate the selected edition, if there is one.
$editionUrl = fn(array $book) => Url::page('donate.php', ['isbn' => $editionKey($book), 'return_to' => $back]);

// Search editions or handle the requested inventory action.
try {
    if (($entered !== '' || $action !== '') && $key === null) {
        throw new UserError('Enter a valid ISBN or Open Library ID, such as OL4617640W.');
    }
    if ($action !== '' && $needsEdition && $edition === null) {
        throw new UserError('Search for or import an edition first.');
    }

    if ($action === '' && $workKey !== null) {
        $requestedPage = Request::getPositiveInt('page') ?? 1;
        $choices = OpenLibraryHandler::fetchWorkEditions($workKey, EDITIONS_PER_PAGE, ($requestedPage - 1) * EDITIONS_PER_PAGE);
        $pager = Pager::paginate($choices['total'], 'page', EDITIONS_PER_PAGE);
        if ($pager['number'] !== $requestedPage) {
            Response::redirect(Url::page('donate.php', ['isbn' => $workKey, 'return_to' => $back, 'page' => $pager['number']]));
        }
    }

    switch ($action) {
        case 'import':
            if ($pickerWorkKey !== null && $edition !== null && $edition['work_key'] !== $pickerWorkKey) {
                throw new UserError('The catalog links this edition to a different book. Choose another edition.');
            }

            $edition ??= BookHandler::importEdition($key, $pickerWorkKey);
            Response::redirect($editionUrl($edition));
        case 'save_weight':
            BookHandler::saveWeight($edition['edition_id'], $weight);
            Response::redirect($editionUrl($edition), 'Weight saved.');
        case 'confirm_match':
            $publicationId = Request::postPositiveInt('publication_id');
            PrisonHandler::linkBanRecord($edition, $publicationId);
            Response::redirect($editionUrl($edition) . "#ban-record-$publicationId", 'Ban record linked.');
        case 'add_copy':
            $copyId = BookHandler::addCopy($edition, $condition, $notes, $subjectIds);
            Response::redirect($back, "Added \"{$edition['title']}\" (copy #$copyId).");
    }
} catch (UserError $problem) {
    $error = $problem->getMessage();

    if ($pickerWorkKey !== null) {
        $entered = $pickerWorkKey;
        $edition = null;
        $offerImport = false;
    }
}

// Get details for the selected edition and recent copies.
if ($edition !== null) {
    $subjects = BookHandler::subjects($edition['work_id']);
    $subjectOptions = BookHandler::subjectOptions();
    $banCandidates = PrisonHandler::banCandidates($edition['title']);
}
$recentCopies = BookHandler::recentCopies();

Page::header('Add book', 'donate.php', $error);
?>
<form method="get" class="filters">
    <input type="hidden" name="return_to" value="<?= Text::escape($back) ?>">
    <label>
        ISBN or Open Library ID
        <input type="search" name="isbn" value="<?= Text::escape($entered) ?>" required>
    </label>
    <button>Search</button>
</form>

<div class="columns">
    <?php if ($choices !== null): ?>
        <section>
            <h2>Editions</h2>
            <?php if ($pager['last'] > 1): ?>
                <p>Open Library counts skipped editions, including ebooks and audiobooks.</p>
            <?php endif ?>
            <?php if ($choices['editions'] === []): ?>
                <p><?= $pager['last'] > 1
                    ? 'No editions available on this page. Try another page or search by ISBN.'
                    : 'No editions available. Try an ISBN or Open Library edition ID.' ?></p>
            <?php else: ?>
                <form method="post">
                    <?php Form::csrfField() ?>
                    <fieldset>
                        <legend>Choose edition</legend>
                        <?php foreach ($choices['editions'] as $choice): ?>
                            <label class="choice">
                                <input type="radio" name="isbn" value="<?= Text::escape($choice['edition_key']) ?>" required>
                                <span><?= Text::escape($choice['title']) ?>
                                    <small><?= Text::escape(implode(' - ', array_filter([$choice['publisher'], $choice['date'], $choice['format'], $choice['isbn'], $choice['edition_key']]))) ?></small>
                                </span>
                            </label>
                        <?php endforeach ?>
                    </fieldset>
                    <p class="actions"><button class="primary" name="action" value="import">Import edition</button></p>
                </form>
            <?php endif ?>
            <?php Page::pagination($pager, ['isbn' => $workKey, 'return_to' => $back]) ?>
        </section>
    <?php elseif ($offerImport): ?>
        <section>
            <h2>Open Library</h2>
            <form method="post">
                <?php Form::csrfField() ?>
                <input type="hidden" name="isbn" value="<?= Text::escape($key) ?>">
                <p class="actions"><button class="primary" name="action" value="import">Import edition</button></p>
            </form>
        </section>
    <?php elseif ($edition !== null): ?>
        <section>
            <h2><?= Text::escape($edition['title']) ?></h2>
            <dl>
                <dt>Authors</dt><dd><?= Text::escape($edition['authors'] ?? 'Unknown') ?></dd>
                <dt>ISBN</dt><dd><?= Text::escape($edition['isbn'] ?? 'None') ?></dd>
                <dt>Format</dt><dd><?= Text::escape(Text::humanize($edition['format'])) ?></dd>
                <dt>Subjects</dt><dd><?= Text::escape($subjects === [] ? 'None' : implode(', ', $subjects)) ?></dd>
            </dl>

            <?php if ($banCandidates !== []): ?>
                <h3>Ban records with this title</h3>
                <ul>
                    <?php foreach ($banCandidates as $record): ?>
                        <li id="ban-record-<?= Text::escape($record['publication_id']) ?>">
                            <?= Text::escape($record['raw_title']) ?> - <?= Text::escape($record['raw_author'] === '' ? 'Unknown author' : $record['raw_author']) ?>
                            <br>Banned by <?= Text::escape($record['systems']) ?>
                            <?php if ($record['work_id'] !== null): ?>
                                <br><?= $record['work_id'] === $edition['work_id'] ? 'Linked to this book' : 'Linked to another book' ?>
                            <?php else: ?>
                                <form method="post" action="#ban-record-<?= Text::escape($record['publication_id']) ?>">
                                    <?php Form::csrfField() ?>
                                    <input type="hidden" name="isbn" value="<?= Text::escape($editionKey($edition)) ?>">
                                    <input type="hidden" name="publication_id" value="<?= Text::escape($record['publication_id']) ?>">
                                    <p>Check that this is the same book. You cannot undo this link here.</p>
                                    <p class="actions"><button name="action" value="confirm_match">Link record</button></p>
                                </form>
                            <?php endif ?>
                        </li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>

            <form method="post">
                <?php Form::csrfField() ?>
                <input type="hidden" name="isbn" value="<?= Text::escape($editionKey($edition)) ?>">
                <label>
                    Edition weight (oz)
                    <input type="number" name="weight_oz" step="0.1" min="<?= BookHandler::MIN_WEIGHT_OZ ?>" max="<?= BookHandler::MAX_WEIGHT_OZ ?>" value="<?= Text::escape($action === 'save_weight' ? $weight : $edition['weight_oz']) ?>" required>
                </label>
                <p class="actions"><button name="action" value="save_weight">Save weight</button></p>
            </form>

            <h3>Copy details</h3>
            <form method="post">
                <?php Form::csrfField() ?>
                <input type="hidden" name="isbn" value="<?= Text::escape($editionKey($edition)) ?>">
                <?php if ($subjects === []): ?>
                    <?php Form::subjectChoices('Subjects (at least one)', 'subjects', $subjectOptions, $subjectIds) ?>
                <?php endif ?>
                <fieldset>
                    <legend>Condition</legend>
                    <?php foreach (BookHandler::CONDITIONS as $option): ?>
                        <label class="choice">
                            <input type="radio" name="condition" value="<?= Text::escape($option) ?>"<?= $option === $condition ? ' checked' : '' ?> required>
                            <?= Text::escape(Text::humanize($option)) ?>
                        </label>
                    <?php endforeach ?>
                </fieldset>
                <label>
                    Notes
                    <input name="notes" maxlength="<?= Text::NOTES_MAX ?>" value="<?= Text::escape($notes) ?>">
                </label>
                <p class="actions"><button class="primary" name="action" value="add_copy">Add copy</button></p>
            </form>
        </section>
    <?php endif ?>

    <section>
        <h2>Recent copies</h2>
        <?php if ($recentCopies === []): ?>
            <p>No copies.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($recentCopies as $copy): ?>
                    <li>#<?= Text::escape($copy['copy_id']) ?> - <?= Text::escape($copy['title']) ?> <small><?= Text::escape(Text::humanize($copy['condition'])) ?></small></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
</div>
<?php Page::footer();
