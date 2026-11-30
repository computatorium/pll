<?php

namespace Util\View;

use Util\Text;

/**
 * This class provides static methods for generating HTML for various blocks of content, including:
 * - placement history (a list of prison placements)
 * - restrictions (a list of prison restrictions)
 * - prison cell (a display of the prisoner's current or last recorded prison)
 *
 * These methods use {@see Text::escape()} for text read from records.
 *
 * @see self::placementHistory()
 * @see self::restrictions()
 * @see self::prisonCell()
 */
final class Block
{
    /**
     * This method echoes the prison history heading and the prisoner's recorded placements from {@see \Handler\PrisonerHandler::placements()}.
     *
     * @see Page::pagination()
     * @param array<array{placed_on: string, prison: string, notes: string}> $placements The placement rows in display order.
     * @param string $headingId The HTML ID for the heading so pagination links can return to this section.
     * @return void
     */
    public static function placementHistory(array $placements, string $headingId): void
    {
        ?>
        <h2 id="<?= Text::escape($headingId) ?>">Prison history</h2>
        <?php if ($placements === []): ?>
            <p>No prison history recorded.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($placements as $placement): ?>
                    <li><time><?= Text::escape($placement['placed_on']) ?></time> - <?= Text::escape($placement['prison']) ?>
                        <?php if ($placement['notes'] !== ''): ?><small><?= Text::escape($placement['notes']) ?></small><?php endif ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
        <?php
    }

    /**
     * This method echoes prison restrictions and their known limits, followed by the optional note on book bans.
     * The restrictions can come from {@see \Handler\PrisonHandler::restrictions()}.
     *
     * @param array<array{label: string, scope: string, max_value: int|null}> $restrictions The restrictions to display.
     * @param string $banNote An optional note about the prison system's book bans.
     * @return void
     */
    public static function restrictions(array $restrictions, string $banNote = ''): void
    {
        $lines = array_map(fn(array $restriction) => $restriction['label'] . match (true) {
            $restriction['max_value'] !== null => ': ' . $restriction['max_value'],
            $restriction['scope'] === 'package' => ' (limit unknown). Ask a coordinator.',
            default => '',
        }, $restrictions);

        if ($banNote !== '') {
            $lines[] = $banNote;
        }
        ?>
        <?php if ($lines === []): ?>
            <p>No restrictions are listed.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($lines as $line): ?>
                    <li><?= Text::escape($line) ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
        <?php
    }

    /**
     * This method echoes the current prison or the release status and last recorded prison for a table cell.
     * It uses {@see Text::escape()} for the prison name.
     *
     * @param string|null $releasedOn The release date, if recorded.
     * @param string|null $prison The name or label of the last recorded prison.
     * @return void
     */
    public static function prisonCell(?string $releasedOn, ?string $prison): void
    {
        echo match (true) {
            $releasedOn === null => Text::escape($prison ?? 'No current prison'),
            $prison === null => 'Released',
            default => 'Released<br><small>Last recorded prison: ' . Text::escape($prison) . '</small>',
        };
    }
}
