<?php
declare(strict_types=1);
require_once __DIR__ . '/_core.php';
header('X-Robots-Tag: noindex, nofollow');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(405,['ok'=>false,'error'=>'Use POST.']);
if (!same_site_origin()) json_response(403,['ok'=>false,'error'=>'Request origin is not allowed.']);
try {
    if (safe_text($_POST['website'] ?? '', 100) !== '') json_response(200,['ok'=>true,'orderId'=>'REQUEST-RECEIVED']); // honeypot
    $name = safe_text($_POST['name'] ?? '', 100);
    $email = safe_text($_POST['email'] ?? '', 200);
    $phone = safe_text($_POST['phone'] ?? '', 30);
    $message = safe_text($_POST['notes'] ?? '', 2000);
    $text = safe_text($_POST['overlayText'] ?? '', 65);
    $designType = safe_text($_POST['designType'] ?? '', 60);
    $shape = safe_text($_POST['shape'] ?? '', 30);
    $size = safe_text($_POST['size'] ?? '', 30);
    $quantity = safe_text($_POST['quantity'] ?? '', 30);
    $finish = safe_text($_POST['finish'] ?? '', 30);
    $fulfillment = safe_text($_POST['fulfillment'] ?? '', 30);
    $style = safe_text($_POST['textStyle'] ?? '', 30);
    $color = safe_text($_POST['textColor'] ?? '', 20);
    $neededBy = safe_text($_POST['neededBy'] ?? '', 20);
    $pickup = safe_text($_POST['pickupShow'] ?? '', 120);
    $scale = (int)($_POST['imageScale'] ?? 100);
    $rotation = (int)($_POST['imageRotate'] ?? 0);
    $textSize = (int)($_POST['textSize'] ?? 31);
    $weatherproof = ($_POST['weatherproof'] ?? '') === 'yes';
    if (strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Please provide a name and valid email address.');
    if (($_POST['ownership'] ?? '') !== 'on') throw new InvalidArgumentException('Please confirm you have permission to reproduce the artwork.');
    if (!allowed($designType,['Personal / just for fun','Photo stickers','Name & text stickers','Business labels','Party & event favors','Other custom idea'])) throw new InvalidArgumentException('Invalid design type.');
    if (!allowed($shape,['Die-cut','Circle','Square','Rounded'])) throw new InvalidArgumentException('Invalid shape.');
    if (!allowed($size,['2','3','4','5','custom']) || !allowed($quantity,['10','25','50','100','250','custom'])) throw new InvalidArgumentException('Invalid sticker size or quantity.');
    if (!allowed($finish,['Matte','Glossy','Holographic']) || !allowed($fulfillment,['Shipping','Local show pickup'])) throw new InvalidArgumentException('Invalid finish or delivery method.');
    if (!allowed($style,['handwritten','classic','bold']) || !preg_match('/^#[a-f0-9]{6}$/i',$color)) throw new InvalidArgumentException('Invalid text design.');
    if ($scale < 60 || $scale > 180 || $rotation < -45 || $rotation > 45 || $textSize < 16 || $textSize > 60) throw new InvalidArgumentException('Invalid preview settings.');
    if ($neededBy !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d',$neededBy);
        if (!$date || $date->format('Y-m-d') !== $neededBy) throw new InvalidArgumentException('Invalid requested date.');
    }
    if (in_array('custom',[$size,$quantity],true) && $message === '') throw new InvalidArgumentException('Please describe your custom size or quantity.');
    if (!isset($_FILES['artwork']) && $text === '') throw new InvalidArgumentException('Please upload artwork or add a sticker message.');
    $root = data_root();
    // A lightweight anti-spam cooldown per visitor without permanently storing IP addresses.
    $ipHash = hash('sha256',(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $rateFile = $root . '/cooldown-' . $ipHash;
    $now = time();
    if (is_file($rateFile) && $now - (int)file_get_contents($rateFile) < 15) {
        throw new InvalidArgumentException('Please allow a few seconds between requests.');
    }
    $id = 'SH-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
    $dir = $root . '/orders/' . $id . '-files';
    if (!mkdir($dir,0700,true)) throw new RuntimeException('Upload storage could not be created.');
    $artwork = order_upload($_FILES['artwork'] ?? [], $dir,'artwork',ORDER_MAX_FILE_BYTES,[
        'image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','application/pdf'=>'pdf'
    ]);
    if (!$artwork && $text === '') throw new InvalidArgumentException('Please upload artwork or add sticker text.');
    $mockup = order_upload($_FILES['mockup'] ?? [], $dir,'mockup',3*1024*1024,['image/png'=>'png']);
    $record = [
        'id'=>$id,'createdAt'=>gmdate('c'),'updatedAt'=>gmdate('c'),'status'=>'new',
        'customer'=>['name'=>$name,'email'=>$email,'phone'=>$phone,'neededBy'=>$neededBy],
        'design'=>[
            'type'=>$designType,'shape'=>$shape,'size'=>$size,'quantity'=>$quantity,
            'finish'=>$finish,'weatherResistantRequested'=>$weatherproof,
            'overlayText'=>$text,'textStyle'=>$style,'textColor'=>$color,'textSize'=>$textSize,
            'artworkZoom'=>$scale,'artworkRotation'=>$rotation,'notes'=>$message,
            'fulfillment'=>$fulfillment,'showPickup'=>$pickup
        ],
        'files'=>['artwork'=>$artwork,'mockup'=>$mockup]
    ];
    write_order($id,$record);
    file_put_contents($rateFile,(string)$now,LOCK_EX);
    if (filter_var(NOTIFICATION_EMAIL,FILTER_VALIDATE_EMAIL)) {
        $subject='StickerHaven custom quote request ' . $id;
        $body="A new sticker request has arrived.\n\nOrder: $id\nCustomer: $name\nEmail: $email\nShape: $shape\nSize: $size\nQuantity: $quantity\nFinish: $finish\n\nSign in to the StickerHaven admin dashboard to review artwork and details.";
        $headers=['Content-Type: text/plain; charset=UTF-8'];
        if (filter_var(REPLY_FROM_EMAIL,FILTER_VALIDATE_EMAIL)) $headers[]='From: '.REPLY_FROM_EMAIL;
        @mail(NOTIFICATION_EMAIL,$subject,$body,implode("\r\n",$headers));
    }
    json_response(201,['ok'=>true,'orderId'=>$id]);
} catch (InvalidArgumentException $e) {
    json_response(422,['ok'=>false,'error'=>$e->getMessage()]);
} catch (Throwable $e) {
    error_log('StickerHaven: ' . $e->getMessage());
    json_response(500,['ok'=>false,'error'=>'The server could not save the request. Please contact the shop.']);
}
