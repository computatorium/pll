<?php

use Handler\VolunteerHandler;
use Util\{Pager, Text};
use Util\Http\{Request, Session, Url};
use Util\View\Page;

require __DIR__ . '/../bootstrap.php';

// Ensure the user can manage accounts.
Session::requirePermission('manage_accounts');

// Search for volunteers and paginate the results.
$search = Request::get('search');
$pager = Pager::paginate(VolunteerHandler::countVolunteers($search));
$volunteers = VolunteerHandler::volunteers($search, $pager['limit'], $pager['offset']);
$listUrl = Url::page('volunteers.php', ['search' => $search, 'page' => $pager['param']]);

Page::header('Volunteer accounts', 'settings.php');
?>
<form method="get" class="filters">
    <label>
        Name, email, or username
        <input type="search" name="search" value="<?= Text::escape($search) ?>" maxlength="255">
    </label>
    <button>Search</button>
</form>
<p class="actions"><a class="button primary" href="<?= Text::escape(Url::page('volunteer.php', ['return_to' => $listUrl])) ?>">Add volunteer</a></p>

<?php if ($volunteers === []): ?>
    <p><?= $search === '' ? 'No volunteers yet.' : 'No matching volunteers.' ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Username</th>
                    <th>Access role</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($volunteers as $volunteer): ?>
                    <?php $volunteerUrl = Url::page('volunteer.php', ['id' => $volunteer['volunteer_id'], 'return_to' => $listUrl]) ?>
                    <tr>
                        <th><a href="<?= Text::escape($volunteerUrl) ?>"><?= Text::escape($volunteer['name']) ?></a></th>
                        <td><?= Text::escape($volunteer['email']) ?></td>
                        <?php if ($volunteer['username'] === null): ?>
                            <td><a href="<?= Text::escape($volunteerUrl) ?>" aria-label="Create account for <?= Text::escape($volunteer['name']) ?>">Create account</a></td>
                            <td>-</td>
                            <td>No account</td>
                        <?php else: ?>
                            <td><?= Text::escape($volunteer['username']) ?></td>
                            <td><?= Text::escape(Text::humanize($volunteer['access_role'])) ?></td>
                            <td><?= $volunteer['active'] ? 'Active' : 'Inactive' ?></td>
                        <?php endif ?>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <?php Page::pagination($pager, ['search' => $search]) ?>
<?php endif ?>
<?php Page::footer();
