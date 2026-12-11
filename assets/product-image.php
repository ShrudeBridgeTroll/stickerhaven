<?php
declare(strict_types=1);
require_once __DIR__ . '/_products.php';
$id = safe_text($_GET['id']??'',40);
if (!product_id_ok($id)) {http_response_code(404);exit;}
try {
    $p = null;
    foreach (product_list() as $item) if (($item['id']??'')===$id) {$p=$item;break;}
    if (!$p) {http_response_code(404);exit;}
    if (empty($p['published'])) {
        api_session();
        if (empty($_SESSION['admin'])) {http_response_code(404);exit;}
        header('Cache-Control: private, no-store');
    } else header('Cache-Control: public, max-age=3600');
    $file=$p['imageFile']??'';
    if (!preg_match('/^'.preg_quote($id,'/').'-[a-f0-9]{10}\.(png|jpg|webp)$/D',$file)) {http_response_code(404);exit;}
    $path=product_store().'/'.$file;
    if (!is_file($path)) {http_response_code(404);exit;}
    header('Content-Type: '.($p['imageMime']??'image/jpeg'));
    header('Content-Length: '.filesize($path));
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
} catch(Throwable $e) {error_log('Product image error '.$e->getMessage());http_response_code(404);}
