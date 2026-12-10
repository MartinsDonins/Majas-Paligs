<?php

declare(strict_types=1);

use App\Models\Building;

/*
 * Round 5 (PARK-020…023) test helpers: switch the house's neighbour tools on (all OFF by default).
 */

/**
 * @param  list<string>  $features  owner_notice | problem_reports | guest_passes
 * @param  array<string, int>  $limits  guest_pass_month | guest_pass_active | main_per_apartment
 */
function neighbourFeatures(Building $b, array $features, array $limits = []): Building
{
    $on = array_fill_keys(['owner_notice', 'problem_reports', 'guest_passes'], false);
    foreach ($features as $f) {
        $on[$f] = true;
    }

    $b->forceFill(['settings' => $b->settings->with(['parking_features' => $on] + ($limits !== [] ? ['parking_limits' => $limits] : []))])->save();

    return $b->refresh();
}

/**
 * A synthetic JPEG with an APP1 Exif segment carrying a fake GPS marker (to prove it is stripped).
 */
function neighbourJpeg(string $path, int $w = 800, int $h = 600): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 90, 140, 90));
    ob_start();
    imagejpeg($img, null, 80);
    $jpeg = (string) ob_get_clean();

    $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x00GPSLatitude-test";
    $app1 = "\xFF\xE1".pack('n', strlen($tiff) + 8)."Exif\x00\x00".$tiff;
    file_put_contents($path, substr($jpeg, 0, 2).$app1.substr($jpeg, 2));

    return $path;
}
