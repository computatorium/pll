<?php

use Handler\PrisonerHandler;
use Util\{Pager, Text};
use Util\Http\{Request, Session, Url};
use Util\View\{Block, Page};

require __DIR__ . '/../bootstrap.php';

// Ensure the user is signed in.
Session::requireSignIn();

// Get the search from the request parameters.
$search = Request::get('search');

// Retrieve the matching prisoners and paginate the results.
$pager = Pager::paginate(PrisonerHandler::countPrisoners($search));
$prisoners = PrisonerHandler::prisoners($search, $pager['limit'], $pager['offset']);

Page::header('Prisoners', 'prisoners.php');
?>
<form method="get" class="filters">
    <label>
        Name or prisoner number
        <input type="search" name="search" value="<?= Text::escape($search) ?>">
    </label>
    <button>Search</button>
</form>

<?php if ($prisoners === []): ?>
    <p><?= $search === '' ? 'No prisoners recorded.' : 'No matching prisoners.' ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Prisoner number</th>
                    <th>Prison system</th>
                    <th>Prison</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($prisoners as $prisoner): ?>
                    <tr>
                        <th><a href="<?= Text::escape(Url::page('prisoner.php', ['id' => $prisoner['prisoner_id']])) ?>"><?= Text::escape($prisoner['name']) ?></a></th>
                        <td><?= Text::escape($prisoner['prisoner_number']) ?></td>
                        <td><?= Text::escape($prisoner['system_name']) ?></td>
                        <td><?php Block::prisonCell($prisoner['released_on'], $prisoner['prison_label']) ?></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <?php Page::pagination($pager, ['search' => $search]) ?>
<?php endif ?>
<?php Page::footer();
