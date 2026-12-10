<?php
declare(strict_types=1);

/**
 * A lazy part of the order page (order wizard 2026-12-10): rendered without the layout for
 * GET /orders/{id}?tab=…&part=… (public/index.php) from the same data as show.php, read only. The page fetches it when
 * the reviewer opens the drawer that holds it, so the step itself stays light.
 *
 * @var string $orderPart
 */
require __DIR__ . '/partials/order_context.php';
if (($orderPart ?? '') === 'reader') {
    $orderPartReader = true;
    require __DIR__ . '/tabs/quantities_reader.php';
}
