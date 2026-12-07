<?php
declare(strict_types=1);

/**
 * RN-061 §5 — default of $rn061Markers for the frame templates. No calculation here (review of track-ui H2 / M1): the
 * checks, thresholds and codes live only in MiPro\OrderFrameChecks (evaluate → templateMarkers), passed in by the order
 * page and the printout. When the variable was not supplied the frames show no marker.
 */
if (!isset($rn061Markers) || !is_array($rn061Markers)) {
    $rn061Markers = ['banners' => [], 'boq_cells' => [], 'mat_cells' => [], 'has_red' => false, 'has_amber' => false];
}
