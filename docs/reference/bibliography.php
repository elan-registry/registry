<?php

declare(strict_types=1);

/**
 * Bibliography - Lotus Elan Registry
 *
 * Books that the registry cites. To add a book, add one entry to $books.
 * Pages that cite a book link to bibliography.php#<id>.
 *
 * @package ElanRegistry
 */

$pageTitle = 'Lotus Elan Registry Bibliography';
$pageDescription = 'Books that the Lotus Elan Registry cites as sources for chassis numbers, production figures, and model details.';

require_once '../../users/init.php';
require_once $abs_us_root . $us_url_root . 'usersc/includes/elanregistry_prep.php';

use ElanRegistry\Documentation\DocumentPortalTemplate;

if (!securePage($php_self)) {
    die();
}

/** @var list<array{id: string, authors: string, title: string, publisher: string, year: int, isbn: ?string, url: ?string}> $books */
$books = [
    [
        'id'        => 'robinshaw-ross',
        'authors'   => 'Robinshaw, Paul, and Christopher Ross',
        'title'     => 'Authentic Lotus Elan & Plus 2 1962-1974',
        'publisher' => 'Motor Racing Publications',
        'year'      => 1995,
        'isbn'      => '0-947981-95-0',
        'url'       => 'https://www.amazon.com/Authentic-Lotus-1962-1974-Marques-Models/dp/0947981950',
    ],
];

usort($books, static fn (array $a, array $b): int => strcmp($a['authors'], $b['authors']));

?>
<div class="page-wrapper">
    <div class="container">
        <?= DocumentPortalTemplate::renderBreadcrumb('reference', $us_url_root, 'Bibliography', 'fa-book') ?>
        <?= DocumentPortalTemplate::renderPortalHeader([
            'title'       => 'Bibliography',
            'description' => 'Books that the registry cites as sources',
            'titleIcon'   => 'fa-book',
        ]) ?>

        <div class="row mb-4">
            <div class="col-12">
                <div class="card registry-card">
                    <div class="card-header card-header-er-primary">
                        <h4 class="mb-0 card-header-er-primary-text">
                            <i class="fas fa-book"></i> Books
                        </h4>
                    </div>
                    <div class="card-body">
                        <?php foreach ($books as $book) : ?>
                            <div class="card border-left-primary mb-3" id="<?= htmlspecialchars($book['id'], ENT_QUOTES, 'UTF-8') ?>">
                                <div class="card-body">
                                    <p class="mb-2">
                                        <?= htmlspecialchars($book['authors'], ENT_QUOTES, 'UTF-8') ?>.
                                        <cite><?= htmlspecialchars($book['title'], ENT_QUOTES, 'UTF-8') ?></cite>.
                                        <?= htmlspecialchars($book['publisher'], ENT_QUOTES, 'UTF-8') ?>, <?= (int) $book['year'] ?>.
                                        <?php if ($book['isbn'] !== null) : ?>
                                            ISBN <?= htmlspecialchars($book['isbn'], ENT_QUOTES, 'UTF-8') ?>.
                                        <?php endif; ?>
                                    </p>
                                    <?php if ($book['url'] !== null) : ?>
                                        <p class="mb-0">
                                            <a href="<?= htmlspecialchars($book['url'], ENT_QUOTES, 'UTF-8') ?>"
                                               target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary">
                                                <i class="fas fa-external-link-alt" aria-hidden="true"></i> View on Amazon
                                                <span class="visually-hidden">(opens in a new tab)</span>
                                            </a>
                                        </p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once $abs_us_root . $us_url_root . 'users/includes/html_footer.php'; ?>
