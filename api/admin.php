<?php
declare(strict_types=1);
require_once __DIR__ . '/_core.php';
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
api_session();
$action = safe_text($_GET['action'] ?? '', 30);
$method = $_SERVER['REQUEST_METHOD'];
if ($action === 'login' && $method === 'POST') {
    if (!same_site_origin()) json_response(403,['ok'=>false,'error'=>'Origin not allowed.']);
    $email = safe_text($_POST['email'] ?? '', 200);
    $password = (string)($_POST['password'] ?? '');
    $key = data_root() . '/login-lock-' . hash('sha256',(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $failures = is_file($key) ? json_decode((string)file_get_contents($key),true) : null;
    if (($failures['until'] ?? 0) > time()) json_response(429,['ok'=>false,'error'=>'Too many attempts. Please try again later.']);
    if (hash_equals(ADMIN_LOGIN,$email) && password_verify($password,current_password_hash())) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        @unlink($key);
        json_response(200,['ok'=>true,'csrf'=>$_SESSION['csrf']]);
    }
    $count = (($failures['since'] ?? 0) > time()-900) ? (int)($failures['count']??0)+1 : 1;
    file_put_contents($key,json_encode(['since'=>time(),'count'=>$count,'until'=>$count>=7?time()+900:0]),LOCK_EX);
    json_response(401,['ok'=>false,'error'=>'Email or password is incorrect.']);
}
if (empty($_SESSION['admin'])) json_response(401,['ok'=>false,'error'=>'Please sign in.']);
if ($action === 'session' && $method === 'GET') json_response(200,['ok'=>true,'csrf'=>$_SESSION['csrf']]);
if (in_array($action,['logout','update','password','save-show','delete-show'],true)) {
    if ($method !== 'POST') json_response(405,['ok'=>false,'error'=>'Use POST.']);
    if (!same_site_origin() || !hash_equals((string)($_SESSION['csrf']??''),(string)($_POST['csrf']??''))) json_response(403,['ok'=>false,'error'=>'Security token invalid. Refresh the page.']);
}
if ($action === 'logout') { $_SESSION=[];session_destroy();json_response(200,['ok'=>true]); }
if ($action === 'password') {
    $old = (string)($_POST['oldPassword']??'');
    $new = (string)($_POST['newPassword']??'');
    if (!password_verify($old,current_password_hash())) json_response(422,['ok'=>false,'error'=>'Current password is incorrect.']);
    if (strlen($new)<14 || strlen($new)>200) json_response(422,['ok'=>false,'error'=>'Use a password at least 14 characters long.']);
    $path = data_root() . '/admin-password.json';
    if (file_put_contents($path,json_encode(['hash'=>password_hash($new,PASSWORD_DEFAULT)]),LOCK_EX) === false) json_response(500,['ok'=>false,'error'=>'Unable to change password.']);
    @chmod($path,0600);
    json_response(200,['ok'=>true]);
}
if ($action === 'shows' && $method === 'GET') {
    $path=data_root().'/shows.json';
    $shows=is_file($path)?json_decode((string)file_get_contents($path),true):[];
    json_response(200,['ok'=>true,'shows'=>is_array($shows)?$shows:[]]);
}
if (in_array($action,['save-show','delete-show'],true)) {
    $path=data_root().'/shows.json';
    $shows=is_file($path)?json_decode((string)file_get_contents($path),true):[];
    if(!is_array($shows))$shows=[];
    if($action==='delete-show') {
        $id=safe_text($_POST['id']??'',50);
        $shows=array_values(array_filter($shows,fn($e)=>($e['id']??'')!==$id));
    } else {
        if(count($shows)>=100)json_response(422,['ok'=>false,'error'=>'Maximum 100 show dates.']);
        $title=safe_text($_POST['title']??'',100);
        $date=safe_text($_POST['date']??'',20);
        $start=safe_text($_POST['startTime']??'',8);
        $end=safe_text($_POST['endTime']??'',8);
        $venue=safe_text($_POST['venue']??'',150);
        $city=safe_text($_POST['city']??'',80);
        $notes=safe_text($_POST['notes']??'',250);
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$d||$d->format('Y-m-d')!==$date||strlen($title)<3)json_response(422,['ok'=>false,'error'=>'Provide a name and valid date.']);
        if(($start!==''&&!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/',$start))||($end!==''&&!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/',$end)))json_response(422,['ok'=>false,'error'=>'Invalid event time.']);
        $shows[]=['id'=>'EV-'.strtoupper(bin2hex(random_bytes(4))),'title'=>$title,'date'=>$date,'startTime'=>$start,'endTime'=>$end,'venue'=>$venue,'city'=>$city,'notes'=>$notes];
    }
    if(file_put_contents($path,json_encode($shows,JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE),LOCK_EX)===false)json_response(500,['ok'=>false,'error'=>'Failed to save shows.']);
    @chmod($path,0600);
    json_response(200,['ok'=>true]);
}
if ($action === 'orders' && $method === 'GET') {
    $items=[];
    foreach (glob(data_root().'/orders/SH-*.json') ?: [] as $path) {
        $id=basename($path,'.json');
        $record=read_order($id);
        if ($record) $items[]=$record;
    }
    usort($items,fn($a,$b)=>strcmp($b['createdAt']??'',$a['createdAt']??''));
    json_response(200,['ok'=>true,'orders'=>array_slice($items,0,500)]);
}
if ($action === 'update') {
    $id=safe_text($_POST['id']??'',50);
    $status=safe_text($_POST['status']??'',30);
    if (!allowed($status,['new','reviewing','quoted','approved','completed','cancelled'])) json_response(422,['ok'=>false,'error'=>'Invalid status.']);
    $order=read_order($id);
    if (!$order) json_response(404,['ok'=>false,'error'=>'Order not found.']);
    $order['status']=$status;$order['updatedAt']=gmdate('c');
    write_order($id,$order);
    json_response(200,['ok'=>true]);
}
if ($action === 'download' && $method === 'GET') {
    $id=safe_text($_GET['id']??'',50);
    $fileKey=safe_text($_GET['file']??'',20);
    $order=read_order($id);
    if (!$order || !in_array($fileKey,['artwork','mockup'],true) || empty($order['files'][$fileKey])) {http_response_code(404);exit('File not found');}
    $file=$order['files'][$fileKey];
    $allowedNames=['artwork.png','artwork.jpg','artwork.webp','artwork.pdf','mockup.png'];
    if (!in_array($file['stored'],$allowedNames,true)) {http_response_code(404);exit('Invalid file');}
    $path=data_root().'/orders/'.$id.'-files/'.$file['stored'];
    if (!is_file($path)) {http_response_code(404);exit('File missing');}
    header('Content-Type: '.$file['type']);
    header('Content-Length: '.filesize($path));
    header('Content-Disposition: attachment; filename="'.$id.'-'.$file['stored'].'"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);exit;
}
if ($action === 'export' && $method === 'GET') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="stickerhaven-orders.csv"');
    header('Cache-Control: no-store');
    $out=fopen('php://output','w');
    fputcsv($out,['Order ID','Date (UTC)','Status','Name','Email','Phone','Design type','Shape','Size','Quantity','Finish','Water resistance','Sticker text','Fulfillment','Show pickup','Needed by','Notes']);
    foreach (glob(data_root().'/orders/SH-*.json')?:[] as $path) {
        $r=read_order(basename($path,'.json'));if(!$r)continue;
        $c=$r['customer'];$d=$r['design'];
        $row=[$r['id'],$r['createdAt'],$r['status'],$c['name'],$c['email'],$c['phone'],$d['type'],$d['shape'],$d['size'],$d['quantity'],$d['finish'],$d['weatherResistantRequested']?'yes':'no',$d['overlayText'],$d['fulfillment'],$d['showPickup'],$c['neededBy'],$d['notes']];
        fputcsv($out,array_map(static fn($v)=>preg_match('/^[=+\-@\t\r]/',(string)$v) ? "'".$v : $v,$row));
    }
    fclose($out);exit;
}
json_response(404,['ok'=>false,'error'=>'Unknown admin action.']);
