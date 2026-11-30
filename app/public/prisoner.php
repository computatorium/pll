<?php

use Handler\{LetterHandler, LoginHandler, PrisonerHandler};
use Util\{Pager, Text};
use Util\Http\{Request, Response, Session, Url};
use Util\View\{Block, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in.
Session::requireSignIn();

// Get the prisoner from the request parameters.
$id = Request::getPositiveInt('id') ?? Response::notFound('prisoner');
$prisoner = PrisonerHandler::find($id) ?? Response::notFound('prisoner');

// Retrieve and paginate the prisoner's books, placements, and letters.
$heldPager = Pager::paginate(PrisonerHandler::countBooksHeld($id), 'books_page');
$held = PrisonerHandler::booksHeld($id, $heldPager['limit'], $heldPager['offset']);
$returnedPager = Pager::paginate(PrisonerHandler::countBooksReturned($id), 'returned_page');
$returned = PrisonerHandler::booksReturned($id, $returnedPager['limit'], $returnedPager['offset']);
$historyPager = Pager::paginate(PrisonerHandler::countPlacements($id), 'moves_page');
$placements = PrisonerHandler::placements($id, $historyPager['limit'], $historyPager['offset']);
$letterPager = Pager::paginate(LetterHandler::countForPrisoner($id), 'letters_page');
$letters = LetterHandler::forPrisoner($id, $letterPager['limit'], $letterPager['offset']);

// Preserve each list's page when navigating from the prisoner.
$pageParams = [
    'id' => $id,
    'books_page' => $heldPager['param'],
    'returned_page' => $returnedPager['param'],
    'moves_page' => $historyPager['param'],
    'letters_page' => $letterPager['param'],
];

// Build the return target for actions on this prisoner.
$prisonerUrl = Url::page('prisoner.php', $pageParams);
$fromPrisoner = ['prisoner' => $id, 'return_to' => $prisonerUrl];

// Determine which actions are available for this prisoner.
$released = $prisoner['released_on'] !== null;
$canLog = $prisoner['can_receive_letters'] && LoginHandler::can('log_letters');
$canTransfer = PrisonerHandler::canTransfer($prisoner) && LoginHandler::can('transfer_prisoners');
$canCorrect = LoginHandler::can('correct_letters');
$canPick = $prisoner['can_receive_letters'] && LoginHandler::can('pack_packages');

Page::header($prisoner['name'], 'prisoners.php');
?>
<dl>
    <dt>Prisoner number</dt>
    <dd><?= Text::escape($prisoner['prisoner_number']) ?></dd>
    <dt>Prison system</dt>
    <dd><?= Text::escape($prisoner['system_name']) ?></dd>
    <dt><?= $released ? 'Last recorded prison' : 'Current prison' ?></dt>
    <dd><?= Text::escape($prisoner['prison_label'] ?? 'None recorded') ?></dd>
    <?php if ($released): ?>
        <dt>Released</dt>
        <dd><time><?= Text::escape($prisoner['released_on']) ?></time></dd>
    <?php endif ?>
</dl>

<?php if ($canLog || $canTransfer): ?>
    <p class="actions">
        <?php if ($canLog): ?>
            <a class="button primary" href="<?= Text::escape(Url::page('letter.php', $fromPrisoner)) ?>">Log letter</a>
        <?php endif ?>
        <?php if ($canTransfer): ?>
            <a class="button" href="<?= Text::escape(Url::page('transfer.php', $fromPrisoner)) ?>"><?= $prisoner['prison_id'] === null ? 'Set prison' : 'Transfer prisoner' ?></a>
        <?php endif ?>
    </p>
<?php endif ?>

<div class="columns">
    <div>
        <h2 id="books-heading">Books shipped</h2>
        <?php if ($held === []): ?>
            <p><?= $returned === [] ? 'No shipped books.' : 'All shipped books were returned.' ?></p>
        <?php else: ?>
            <ul>
                <?php foreach ($held as $copy): ?>
                    <li>
                        #<?= Text::escape($copy['copy_id']) ?> - <a href="<?= Text::escape(Url::page('book.php', ['copy' => $copy['copy_id']])) ?>"><?= Text::escape($copy['title']) ?></a>
                        <small><?= Text::escape($copy['authors']) ?></small>
                    </li>
                <?php endforeach ?>
            </ul>
            <?php Page::pagination($heldPager, $pageParams, '#books-heading', 'Pages of shipped books') ?>
        <?php endif ?>

        <?php if ($returned !== []): ?>
            <h2 id="returned-heading">Returned books</h2>
            <ul>
                <?php foreach ($returned as $copy): ?>
                    <li>
                        #<?= Text::escape($copy['copy_id']) ?> - <a href="<?= Text::escape(Url::page('book.php', ['copy' => $copy['copy_id']])) ?>"><?= Text::escape($copy['title']) ?></a>
                        <small><?= Text::escape($copy['authors']) ?></small>
                    </li>
                <?php endforeach ?>
            </ul>
            <?php Page::pagination($returnedPager, $pageParams, '#returned-heading', 'Pages of returned books') ?>
        <?php endif ?>
    </div>

    <div>
        <?php Block::placementHistory($placements, 'history-heading') ?>
        <?php Page::pagination($historyPager, $pageParams, '#history-heading', 'Pages of prison history') ?>

        <h2 id="letters-heading">Letters</h2>
        <?php if ($letters === []): ?>
            <p>No letters.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($letters as $letter): ?>
                    <?php $letterParams = ['letter' => $letter['letter_id'], 'return_to' => $prisonerUrl] ?>
                    <li>
                        <time><?= Text::escape($letter['received_on']) ?></time> - <?= Text::escape($letter['requested_subjects'] ?? 'No subjects recorded') ?>
                        <?php if ($letter['requested_subjects'] === null): ?>
                            <?php if ($canCorrect): ?>
                                <a href="<?= Text::escape(Url::page('letter.php', $letterParams)) ?>">Add subjects</a>
                            <?php endif ?>
                        <?php elseif ($letter['has_unreturned_package']): ?>
                            <small>Packed or shipped</small>
                        <?php elseif ($canPick): ?>
                            <a href="<?= Text::escape(Url::page('pick.php', $letterParams)) ?>">Pick copies</a>
                        <?php endif ?>
                    </li>
                <?php endforeach ?>
            </ul>
            <?php Page::pagination($letterPager, $pageParams, '#letters-heading', 'Pages of letters') ?>
        <?php endif ?>
    </div>
</div>
<?php Page::footer();
