<?php
declare(strict_types=1);
require_once __DIR__ . '/_products.php';
if ($_SERVER['REQUEST_METHOD']!=='GET') json_response(405,['ok'=>false,'error'=>'Use GET.']);
try {
    $products = array_values(array_filter(product_list(), static fn($p)=>!empty($p['published'])));
    usort($products, static fn($a,$b)=>($b['featured']<=>$a['featured']) ?: strcmp($b['createdAt'],$a['createdAt']));
    header('Cache-Control: public, max-age=60');
    json_response(200,['ok'=>true,'products'=>array_map('public_product',$products)]);
} catch (Throwable $e) { error_log('StickerHaven product list: '.$e->getMessage());json_response(500,['ok'=>false,'error'=>'Catalog is temporarily unavailable.']); }
