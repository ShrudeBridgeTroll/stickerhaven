<?php
declare(strict_types=1);
require_once __DIR__ . '/_products.php';
header('X-Robots-Tag: noindex, nofollow');
api_session();
if (empty($_SESSION['admin'])) json_response(401,['ok'=>false,'error'=>'Please sign in to manage products.']);
$action = safe_text($_GET['action']??'',24);
$method = $_SERVER['REQUEST_METHOD'];
if ($action==='list' && $method==='GET') {
    try { $products=product_list();usort($products,static fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt']));json_response(200,['ok'=>true,'products'=>array_map(static fn($p)=>array_merge(public_product($p),['published'=>$p['published'],'imageVersion'=>$p['imageVersion']]),$products)]); }
    catch(Throwable $e) {error_log($e->getMessage());json_response(500,['ok'=>false,'error'=>'Could not load products.']);}
}
if ($method!=='POST') json_response(405,['ok'=>false,'error'=>'Use POST.']);
if (!same_site_origin() || !hash_equals((string)($_SESSION['csrf']??''),(string)($_POST['csrf']??''))) json_response(403,['ok'=>false,'error'=>'Security token expired. Sign in again or reload the page.']);
try {
    if ($action==='save') {
        $id = safe_text($_POST['id']??'',40);
        if ($id!=='' && !product_id_ok($id)) throw new InvalidArgumentException('Invalid product ID.');
        $title = safe_text($_POST['title']??'',100);
        $description = safe_text($_POST['description']??'',600);
        $category = safe_text($_POST['category']??'',50);
        $price = trim((string)($_POST['price']??''));
        $stock = trim((string)($_POST['stock']??''));
        $published = ($_POST['published']??'')==='on';
        $featured = ($_POST['featured']??'')==='on';
        if (strlen($title)<2 || !in_array($category,PRODUCT_CATEGORIES,true)) throw new InvalidArgumentException('Enter a product name and category.');
        $extraRaw = $_POST['categories'] ?? [];
        if (!is_array($extraRaw) || count($extraRaw)>3) throw new InvalidArgumentException('Choose up to 3 additional categories.');
        $categories = [$category];
        foreach ($extraRaw as $extra) {
            if (!is_string($extra)) throw new InvalidArgumentException('Invalid extra category.');
            $extra = safe_text($extra, 60);
            if (!in_array($extra, PRODUCT_CATEGORIES, true)) throw new InvalidArgumentException('Invalid extra category.');
            if (!in_array($extra, $categories, true)) $categories[]=$extra;
        }
        if (count($categories)>4) throw new InvalidArgumentException('Choose up to 4 categories in total.');
        if (!preg_match('/^\d{1,5}(?:\.\d{1,2})?$/D',$price)) throw new InvalidArgumentException('Enter a valid price such as 3.50.');
        $priceCents=(int)round((float)$price*100);
        if ($priceCents<1 || $priceCents>9999999) throw new InvalidArgumentException('Price must be between $0.01 and $99,999.99.');
        if ($stock!=='' && (!ctype_digit($stock) || strlen($stock)>6 || (int)$stock>999999)) throw new InvalidArgumentException('Stock must be a whole number or blank for made-to-order.');
        $hasUpload=isset($_FILES['image'])&&($_FILES['image']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
        if ($id==='' && !$hasUpload) throw new InvalidArgumentException('Add a product photo before saving.');
        $newImage=null;$oldImage=null;
        if ($id==='') $id='PR-'.strtoupper(bin2hex(random_bytes(6)));
        if ($hasUpload) $newImage=product_image_upload($_FILES['image'],$id);
        try {
            update_products(function (&$list) use($id,$title,$description,$category,$categories,$priceCents,$stock,$published,$featured,$newImage,&$oldImage) {
                $index=null;
                foreach($list as $k=>$p) if(($p['id']??'')===$id){$index=$k;break;}
                if ($index===null && count($list)>=2000) throw new InvalidArgumentException('Catalog limit reached (2000 products).');
                $old=$index===null?null:$list[$index];
                $oldImage=$old['imageFile']??null;
                if (!$newImage && !$old) throw new InvalidArgumentException('Add a product photo.');
                $now=gmdate('c');
                $item=['id'=>$id,'title'=>$title,'description'=>$description,'category'=>$category,'categories'=>$categories,
                  'priceCents'=>$priceCents,'stock'=>$stock===''?null:(int)$stock,'published'=>$published,
                  'featured'=>$featured,'imageFile'=>$newImage['file']??$old['imageFile'],
                  'imageMime'=>$newImage['mime']??$old['imageMime'],
                  'imageVersion'=>$newImage['version']??$old['imageVersion'],
                  'createdAt'=>$old['createdAt']??$now,'updatedAt'=>$now];
                if ($index===null) $list[]=$item;else $list[$index]=$item;
            });
        }catch(Throwable $e){if($newImage)remove_product_image($newImage['file']);throw $e;}
        if ($newImage && $oldImage)remove_product_image($oldImage);
        json_response(200,['ok'=>true,'id'=>$id]);
    }
    if ($action==='delete') {
        $id=safe_text($_POST['id']??'',40);
        if (!product_id_ok($id)) throw new InvalidArgumentException('Invalid product.');
        $image=null;
        update_products(function (&$list) use($id,&$image) {
            foreach ($list as $i=>$p) if (($p['id']??'')===$id) {$image=$p['imageFile'];array_splice($list,$i,1);return;}
            throw new InvalidArgumentException('Product not found.');
        });
        remove_product_image($image);
        json_response(200,['ok'=>true]);
    }
    json_response(404,['ok'=>false,'error'=>'Unknown action.']);
} catch (InvalidArgumentException $e) {json_response(422,['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e) {error_log('StickerHaven products: '.$e->getMessage());json_response(500,['ok'=>false,'error'=>'Unable to save product. Check server storage permissions.']);}
