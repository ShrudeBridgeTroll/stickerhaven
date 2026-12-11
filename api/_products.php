<?php
declare(strict_types=1);
require_once __DIR__ . '/_core.php';


const PRODUCT_CATEGORIES = [
    'Cute & fun',
    'Animals & nature',
    'Faith & inspiration',
    'Seasonal & holidays',
    'Names & lettering',
    'Business & branding',
    'TV Shows & Movies',
    'X-Mas',
    'Mother\'s Day / Mom Stickers',
    'Father\'s Day / Dad Stickers',
    'Humor / Comedy',
    'Reading / Book Lover',
    'Naughty Stickers',
    'Political',
    '90s',
    'HomeSchool',
    'Pride',
    'Other'
];

function product_store(): string {
    $dir = data_root() . '/product-images';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cannot create product image storage.');
    return $dir;
}
function product_file(): string { return data_root() . '/products.json'; }
function product_id_ok(string $id): bool { return (bool)preg_match('/^PR-[A-F0-9]{12}$/D', $id); }
function product_list(): array {
    $file = product_file();
    if (!is_file($file)) return [];
    $h = fopen($file, 'r');
    if (!$h) throw new RuntimeException('Cannot read products.');
    try {
        flock($h, LOCK_SH);
        $data = json_decode(stream_get_contents($h) ?: '[]', true);
        flock($h, LOCK_UN);
    } finally { fclose($h); }
    if (!is_array($data)) throw new RuntimeException('Invalid product data.');
    return array_values(array_filter($data, 'is_array'));
}
function update_products(callable $update): mixed {
    // A dedicated lock avoids concurrency issues with replacing the JSON file.
    $lock = fopen(data_root() . '/products.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Could not lock product catalog.');
    try {
        $list = product_list();
        $result = $update($list);
        $tmp = product_file() . '.tmp-' . bin2hex(random_bytes(4));
        try {
            if (file_put_contents($tmp, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) === false) throw new RuntimeException('Cannot save products.');
            @chmod($tmp,0600);
            if (!rename($tmp, product_file())) throw new RuntimeException('Cannot publish product data.');
            @chmod(product_file(),0600);
        } finally { @unlink($tmp); }
        return $result;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
function public_product(array $p): array {
    return [
        'id'=>$p['id'], 'title'=>$p['title'], 'category'=>$p['category'],
        'categories'=>array_values(array_unique(array_merge([$p['category']], array_values(array_filter(is_array($p['categories']??null)?$p['categories']:[], 'is_string'))))),
        'description'=>$p['description'], 'priceCents'=>$p['priceCents'],
        'stock'=>$p['stock'], 'featured'=>$p['featured'],
        'imageUrl'=>'api/product-image.php?id='.rawurlencode($p['id']).'&v='.rawurlencode((string)($p['imageVersion']??1)),
        'createdAt'=>$p['createdAt']
    ];
}
function product_image_upload(array $file, string $id): array {
    if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']??'')) throw new InvalidArgumentException('Choose a PNG, JPG or WEBP product photo.');
    if (($file['size']??0)<100 || ($file['size']??0)>8*1024*1024) throw new InvalidArgumentException('Product photos must be under 8 MB.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$mime]??null;
    if (!$ext) throw new InvalidArgumentException('Only PNG, JPG and WEBP images are supported.');
    $dimensions = @getimagesize($file['tmp_name']);
    if (!$dimensions || $dimensions[0]<80 || $dimensions[1]<80 || $dimensions[0]>7000 || $dimensions[1]>7000) throw new InvalidArgumentException('Use a valid image from 80 to 7000 pixels on each side.');
    $version = bin2hex(random_bytes(5));
    $name = $id . '-' . $version . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], product_store().'/'.$name)) throw new RuntimeException('Unable to save product image.');
    @chmod(product_store().'/'.$name, 0600);
    return ['file'=>$name,'mime'=>$mime,'version'=>$version];
}
function remove_product_image(?string $name): void {
    if ($name && preg_match('/^PR-[A-F0-9]{12}-[a-f0-9]{10}\.(png|jpg|webp)$/D', $name)) @unlink(product_store().'/'.$name);
}
