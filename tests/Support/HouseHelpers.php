<?php

declare(strict_types=1);

/*
 * ---- Round 5 helpers (requests to the manager, stairwell log, water losses). Prefixed `house…` so they never clash
 * with the global helpers of other test files. Synthetic data only. ----
 */

use App\Models\Building;

/**
 * A generated, gate-open building (default 2 stairwells × 3 floors × 4 = apartments 1..24; stairwell 2 = 13..24)
 * with the round-5 modules switched on.
 *
 * @param  array<string, bool>  $modules
 */
function houseBuilding(string $slug = 'house-r5', int $sections = 2, int $floors = 3, array $modules = ['requests' => true, 'stairwell_log' => true, 'water' => true]): Building
{
    $b = makeBuilding($slug, $sections, $floors, open: true);
    $b->forceFill(['settings' => $b->settings->with(['modules' => $modules])])->save();

    return $b->refresh();
}

/**
 * A JPEG of $w × $h with an APP1 Exif segment (incl. a fake GPS marker) injected after SOI.
 */
function houseJpegWithExif(string $path, int $w = 1200, int $h = 900): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 90, 140, 180));
    ob_start();
    imagejpeg($img, null, 80);
    $jpeg = (string) ob_get_clean();

    $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x00GPSLatitude-house";
    $app1 = "\xFF\xE1".pack('n', strlen($tiff) + 8)."Exif\x00\x00".$tiff;
    file_put_contents($path, substr($jpeg, 0, 2).$app1.substr($jpeg, 2));

    return $path;
}
