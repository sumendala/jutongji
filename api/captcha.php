<?php
declare(strict_types=1);
require __DIR__ . '/../config.php';

$a = random_int(2, 9);
$b = random_int(1, 9);
$_SESSION['captcha'] = (string)($a + $b);

$w = 120; $h = 38;
$im = imagecreatetruecolor($w, $h);
$bg = imagecolorallocate($im, 244, 247, 251);
imagefilledrectangle($im, 0, 0, $w, $h, $bg);
for ($i = 0; $i < 3; $i++) {
    $c = imagecolorallocate($im, 186 + $i * 12, 198 + $i * 8, 216 - $i * 10);
    imageline($im, 0, random_int(2, $h - 2), $w, random_int(2, $h - 2), $c);
}
$tc = imagecolorallocate($im, 38, 56, 84);
imagestring($im, 5, 14, 11, $a . ' + ' . $b . ' = ?', $tc);
header('Content-Type: image/png');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
imagepng($im);
imagedestroy($im);
