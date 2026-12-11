<?php
declare(strict_types=1);
require_once __DIR__ . '/_products.php';
header('X-Robots-Tag: noindex, nofollow');
if ($_SERVER['REQUEST_METHOD']!=='POST') json_response(405,['ok'=>false,'error'=>'Use POST.']);
if (!same_site_origin()) json_response(403,['ok'=>false,'error'=>'Origin not allowed.']);
try {
    if (safe_text($_POST['website']??'',100)!=='')json_response(200,['ok'=>true,'orderId'=>'REQUEST-RECEIVED']);
    $id=safe_text($_POST['productId']??'',40);
    $name=safe_text($_POST['name']??'',100);
    $email=safe_text($_POST['email']??'',200);
    $phone=safe_text($_POST['phone']??'',30);
    $quantity=trim((string)($_POST['quantity']??'1'));
    $fulfillment=safe_text($_POST['fulfillment']??'',30);
    $notes=safe_text($_POST['notes']??'',1200);
    if (!product_id_ok($id))throw new InvalidArgumentException('Choose a sticker from the catalog.');
    if(strlen($name)<2 || !filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Please enter your name and valid email.');
    if(!ctype_digit($quantity)||(int)$quantity<1||(int)$quantity>500)throw new InvalidArgumentException('Quantity must be between 1 and 500.');
    if(!allowed($fulfillment,['Shipping','Local show pickup']))throw new InvalidArgumentException('Select shipping or show pickup.');
    $product=null;
    foreach(product_list() as $item)if(($item['id']??'')===$id && !empty($item['published'])){$product=$item;break;}
    if(!$product)throw new InvalidArgumentException('That sticker is not currently available.');
    if($product['stock']===0)throw new InvalidArgumentException('That sticker is currently sold out.');
    if($product['stock']!==null && (int)$quantity>(int)$product['stock'])throw new InvalidArgumentException('Only '.$product['stock'].' are currently available. Please lower the quantity.');
    $root=data_root();
    $rateFile=$root.'/cooldown-'.hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown'));
    $now=time();
    if(is_file($rateFile)&&$now-(int)file_get_contents($rateFile)<15)throw new InvalidArgumentException('Please allow a few seconds between requests.');
    $orderId='SH-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
    $record=[
        'id'=>$orderId,'createdAt'=>gmdate('c'),'updatedAt'=>gmdate('c'),'status'=>'new',
        'customer'=>['name'=>$name,'email'=>$email,'phone'=>$phone,'neededBy'=>''],
        'design'=>[
            'type'=>'Ready-made sticker', 'shape'=>'As pictured', 'size'=>'As listed',
            'quantity'=>(int)$quantity,'finish'=>'As listed','weatherResistantRequested'=>false,
            'overlayText'=>$product['title'],'textStyle'=>'—','textColor'=>'—','textSize'=>'—',
            'artworkZoom'=>'—','artworkRotation'=>'—',
            'notes'=>'Catalog product: '.$product['title'].' ('.$id.') | Listed price: $'.number_format($product['priceCents']/100,2).' each. Customer notes: '.$notes,
            'fulfillment'=>$fulfillment,'showPickup'=>$fulfillment==='Local show pickup'?'To be arranged':'',
        ],
        'files'=>['artwork'=>null,'mockup'=>null]
    ];
    write_order($orderId,$record);
    file_put_contents($rateFile,(string)$now,LOCK_EX);
    if(filter_var(NOTIFICATION_EMAIL,FILTER_VALIDATE_EMAIL)) {
        $headers=['Content-Type: text/plain; charset=UTF-8'];
        if(filter_var(REPLY_FROM_EMAIL,FILTER_VALIDATE_EMAIL))$headers[]='From: '.REPLY_FROM_EMAIL;
        @mail(NOTIFICATION_EMAIL,'StickerHaven catalog inquiry '.$orderId,
            "New catalog inquiry: $orderId\nProduct: {$product['title']} ($id)\nQuantity: $quantity\nCustomer: $name\nEmail: $email\n\nOpen the StickerHaven owner dashboard.",implode("\r\n",$headers));
    }
    json_response(201,['ok'=>true,'orderId'=>$orderId]);
} catch(InvalidArgumentException $e){json_response(422,['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('StickerHaven product inquiry: '.$e->getMessage());json_response(500,['ok'=>false,'error'=>'Could not save your request. Please try again.']);}
