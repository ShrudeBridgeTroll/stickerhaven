<?php
declare(strict_types=1);
require_once __DIR__ . '/_core.php';
header('X-Robots-Tag: noindex');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(405,['ok'=>false,'error'=>'Use GET.']);
function get_shows(): array {
    $path = data_root() . '/shows.json';
    $shows = is_file($path) ? json_decode((string)file_get_contents($path),true) : [];
    if (!is_array($shows)) return [];
    usort($shows, fn($a,$b)=>strcmp($a['date']??'',$b['date']??''));
    return $shows;
}
json_response(200,['ok'=>true,'shows'=>get_shows()]);
