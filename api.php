<?php
declare(strict_types=1);
require __DIR__ . '/server/bootstrap.php';
try {
    $action = $_GET['action'] ?? '';
    if ($action === 'csrf') json_out(['ok'=>true,'csrf'=>csrf_token()]);
    if ($action === 'register' && $_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $b=body(); $name=trim((string)($b['username']??'')); $pass=(string)($b['password']??'');
        if (!safe_username($name)) json_out(['ok'=>false,'error'=>'Username must be 3–24 characters: letters, numbers, underscore.'],422);
        if (strlen($pass)<8 || strlen($pass)>200) json_out(['ok'=>false,'error'=>'Password must be at least 8 characters.'],422);
        $q=db()->prepare('INSERT INTO users(username,password_hash) VALUES(?,?)');
        try {$q->execute([$name,password_hash($pass,PASSWORD_DEFAULT)]);} catch(PDOException $e){ if($e->getCode()==='23000') json_out(['ok'=>false,'error'=>'That username is already taken.'],409); throw $e; }
        $_SESSION['uid']=(int)db()->lastInsertId(); json_out(['ok'=>true,'user'=>current_user(),'csrf'=>csrf_token()]);
    }
    if ($action === 'login' && $_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $b=body(); $q=db()->prepare('SELECT * FROM users WHERE username=?'); $q->execute([trim((string)($b['username']??''))]); $u=$q->fetch();
        if(!$u || !password_verify((string)($b['password']??''),$u['password_hash'])) json_out(['ok'=>false,'error'=>'Incorrect username or password.'],401);
        if((int)$u['is_banned']===1) json_out(['ok'=>false,'error'=>'This account is banned. '.($u['ban_reason']??'')],403);
        $_SESSION['uid']=(int)$u['id']; json_out(['ok'=>true,'user'=>current_user(),'csrf'=>csrf_token()]);
    }
    if ($action === 'logout' && $_SERVER['REQUEST_METHOD']==='POST') { require_csrf(); unset($_SESSION['uid']); json_out(['ok'=>true]); }
    if ($action === 'me') {
        $u=current_user(); if(!$u) json_out(['ok'=>true,'user'=>null,'csrf'=>csrf_token()]);
        $q=db()->prepare('SELECT item_id,quantity FROM inventory WHERE user_id=? AND quantity>0'); $q->execute([$u['id']]);
        $items=[]; foreach($q->fetchAll() as $it) $items[]=['id'=>(int)$it['item_id'],'quantity'=>(int)$it['quantity'],'item'=>item_catalog()[(int)$it['item_id']]??['id'=>(int)$it['item_id'],'name'=>'Unknown item','icon'=>'📦']];
        $q=db()->prepare('SELECT upgrade_key,level FROM upgrades WHERE user_id=?'); $q->execute([$u['id']]);
        json_out(['ok'=>true,'user'=>$u,'items'=>$items,'upgrades'=>$q->fetchAll(),'csrf'=>csrf_token()]);
    }
    if ($action==='admin_login' && $_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $file=__DIR__.'/server/data/admin.json'; if(!is_file($file)) json_out(['ok'=>false,'error'=>'Admin not installed. Visit install_key.php first.'],503);
        $cfg=json_decode(file_get_contents($file),true) ?: [];
        if(!password_verify((string)(body()['password']??''),$cfg['password_hash']??'')) json_out(['ok'=>false,'error'=>'Wrong admin password.'],401);
        session_regenerate_id(true); $_SESSION['admin_ok']=true; json_out(['ok'=>true]);
    }
    $u=require_user();
    if ($action==='profile' && $_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $b=body(); $sets=[]; $vals=[];
        if(isset($b['username'])) { $n=trim((string)$b['username']); if(!safe_username($n)) json_out(['ok'=>false,'error'=>'Invalid username format.'],422); $sets[]='username=?'; $vals[]=$n; }
        if(isset($b['avatar'])) { $a=(string)$b['avatar']; if(!in_array($a,['⚔️','🛡️','🧙','🏹','🐉','👑','🤖','🦊','🐺','💀'],true)) json_out(['ok'=>false,'error'=>'Avatar not allowed.'],422); $sets[]='avatar=?'; $vals[]=$a; }
        if(isset($b['new_password'])) { $p=(string)$b['new_password']; if(strlen($p)<8) json_out(['ok'=>false,'error'=>'New password must be at least 8 characters.'],422); $sets[]='password_hash=?'; $vals[]=password_hash($p,PASSWORD_DEFAULT); }
        if(!$sets) json_out(['ok'=>false,'error'=>'Nothing to update.'],422);
        $vals[]=$u['id']; try { db()->prepare('UPDATE users SET '.implode(',',$sets).' WHERE id=?')->execute($vals); } catch(PDOException $e){ if($e->getCode()==='23000') json_out(['ok'=>false,'error'=>'Username already exists.'],409); throw $e; }
        json_out(['ok'=>true,'user'=>current_user()]);
    }
    if ($action==='buy' && $_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $b=body(); $id=(int)($b['item_id']??0); $qty=max(1,min(99,(int)($b['quantity']??1))); $cat=item_catalog();
        $prices=[1001=>['gold',180],1002=>['gold',300],1003=>['ruby',4],1004=>['gold',500],1005=>['ruby',15]];
        if(!isset($cat[$id],$prices[$id])) json_out(['ok'=>false,'error'=>'Unknown item.'],404);
        [$currency,$price]=$prices[$id]; $total=$price*$qty; db()->beginTransaction();
        $q=db()->prepare("SELECT $currency FROM users WHERE id=? FOR UPDATE"); $q->execute([$u['id']]); $balance=(int)$q->fetchColumn();
        if($balance<$total){db()->rollBack();json_out(['ok'=>false,'error'=>"Not enough $currency."],422);}
        db()->prepare("UPDATE users SET $currency=$currency-? WHERE id=?")->execute([$total,$u['id']]);
        db()->prepare('INSERT INTO inventory(user_id,item_id,quantity) VALUES(?,?,?) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)')->execute([$u['id'],$id,$qty]);
        db()->prepare('INSERT INTO transactions(user_id,admin_label,currency,amount,note) VALUES(?,?,?,?,?)')->execute([$u['id'],'SHOP',$currency,-$total,'Bought item '.$id]);
        db()->commit(); json_out(['ok'=>true]);
    }
    if ($action==='upgrade' && $_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $b=body(); $key=(string)($b['key']??''); $defs=['income'=>['gold',250,'Increase profile Gold reward bonus (meta progression)'],'vitality'=>['gold',300,'Profile upgrade'],'fortune'=>['ruby',8,'Ruby upgrade']];
        if(!isset($defs[$key])) json_out(['ok'=>false,'error'=>'Unknown upgrade.'],404);
        [$cur,$base]=$defs[$key]; db()->beginTransaction();
        $q=db()->prepare('SELECT level FROM upgrades WHERE user_id=? AND upgrade_key=? FOR UPDATE'); $q->execute([$u['id'],$key]); $lvl=(int)($q->fetchColumn()?:0); $cost=$base*($lvl+1);
        $q=db()->prepare("SELECT $cur FROM users WHERE id=? FOR UPDATE");$q->execute([$u['id']]); if((int)$q->fetchColumn()<$cost){db()->rollBack();json_out(['ok'=>false,'error'=>"Not enough $cur."],422);}
        db()->prepare("UPDATE users SET $cur=$cur-? WHERE id=?")->execute([$cost,$u['id']]);
        db()->prepare('INSERT INTO upgrades(user_id,upgrade_key,level) VALUES(?,?,1) ON DUPLICATE KEY UPDATE level=level+1')->execute([$u['id'],$key]);
        db()->commit(); json_out(['ok'=>true,'cost'=>$cost]);
    }
    if ($action==='redeem' && $_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $code=strtoupper(trim((string)(body()['code']??''))); db()->beginTransaction();
        $q=db()->prepare('SELECT * FROM redeem_codes WHERE code=? FOR UPDATE');$q->execute([$code]);$c=$q->fetch();
        if(!$c || (int)$c['uses'] >= (int)$c['max_uses'] || ($c['expires_at'] && strtotime($c['expires_at'])<time())){db()->rollBack();json_out(['ok'=>false,'error'=>'Code invalid, expired or fully used.'],422);}
        try { db()->prepare('INSERT INTO code_redemptions(code_id,user_id) VALUES(?,?)')->execute([$c['id'],$u['id']]); } catch(PDOException $e){db()->rollBack();json_out(['ok'=>false,'error'=>'You already redeemed this code.'],409);}
        if($c['reward_type']==='item') db()->prepare('INSERT INTO inventory(user_id,item_id,quantity) VALUES(?,?,?) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)')->execute([$u['id'],$c['reward_id'],$c['amount']]);
        else if($c['reward_type']==='xp') db()->prepare('UPDATE users SET xp=xp+?,level=? WHERE id=?')->execute([$c['amount'],recalc_level((int)$u['xp']+(int)$c['amount']),$u['id']]);
        else db()->prepare("UPDATE users SET {$c['reward_type']}={$c['reward_type']}+? WHERE id=?")->execute([$c['amount'],$u['id']]);
        db()->prepare('UPDATE redeem_codes SET uses=uses+1 WHERE id=?')->execute([$c['id']]); db()->commit(); json_out(['ok'=>true]);
    }
    if ($action==='leaderboard') { $rows=db()->query('SELECT username,avatar,level,gold,ruby FROM users WHERE is_banned=0 ORDER BY level DESC,xp DESC LIMIT 50')->fetchAll(); json_out(['ok'=>true,'rows'=>$rows]); }
    if (str_starts_with($action,'admin_')) {
        require_admin();
        if ($action==='admin_users') {
            $rows=db()->query('SELECT id,username,avatar,gold,ruby,xp,level,is_banned,ban_reason,is_muted,mute_until,created_at FROM users ORDER BY id DESC LIMIT 200')->fetchAll();
            json_out(['ok'=>true,'users'=>$rows]);
        }
        if ($action==='admin_items') json_out(['ok'=>true,'items'=>array_values(item_catalog())]);
        if ($action==='admin_adjust' && $_SERVER['REQUEST_METHOD']==='POST') {
            require_csrf(); $b=body(); $id=(int)($b['user_id']??0); $kind=(string)($b['kind']??''); $amount=(int)($b['amount']??0);
            if($id<1 || !in_array($kind,['gold','ruby','xp','item'],true) || $amount===0 || abs($amount)>1000000000) json_out(['ok'=>false,'error'=>'Invalid adjustment.'],422);
            db()->beginTransaction(); $q=db()->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$id]);if(!$q->fetch()){db()->rollBack();json_out(['ok'=>false,'error'=>'User not found.'],404);}
            if($kind==='item') { $item=(int)($b['item_id']??0); if($item<1){db()->rollBack();json_out(['ok'=>false,'error'=>'Enter a valid item ID.'],422);} db()->prepare('INSERT INTO inventory(user_id,item_id,quantity) VALUES(?,?,GREATEST(0,?)) ON DUPLICATE KEY UPDATE quantity=GREATEST(0,quantity+VALUES(quantity))')->execute([$id,$item,$amount]); }
            else { if($kind==='xp') { $q=db()->prepare('SELECT xp FROM users WHERE id=?');$q->execute([$id]);$newXp=max(0,(int)$q->fetchColumn()+$amount);db()->prepare('UPDATE users SET xp=?,level=? WHERE id=?')->execute([$newXp,recalc_level($newXp),$id]); } else db()->prepare("UPDATE users SET $kind=GREATEST(0,$kind+?) WHERE id=?")->execute([$amount,$id]); db()->prepare('INSERT INTO transactions(user_id,admin_label,currency,amount,note) VALUES(?,?,?,?,?)')->execute([$id,'ADMIN',$kind,$amount,substr((string)($b['note']??''),0,255)]); }
            db()->commit(); json_out(['ok'=>true]);
        }
        if ($action==='admin_status' && $_SERVER['REQUEST_METHOD']==='POST') {
            require_csrf(); $b=body(); $id=(int)($b['user_id']??0); $op=(string)($b['op']??'');
            if(!in_array($op,['ban','unban','mute','unmute'],true)) json_out(['ok'=>false,'error'=>'Invalid operation.'],422);
            if($op==='ban') db()->prepare('UPDATE users SET is_banned=1,ban_reason=? WHERE id=?')->execute([substr((string)($b['reason']??'Admin action'),0,255),$id]);
            if($op==='unban') db()->prepare('UPDATE users SET is_banned=0,ban_reason=NULL WHERE id=?')->execute([$id]);
            if($op==='mute') db()->prepare('UPDATE users SET is_muted=1,mute_until=? WHERE id=?')->execute([!empty($b['minutes'])?date('Y-m-d H:i:s',time()+min(525600,(int)$b['minutes'])*60):null,$id]);
            if($op==='unmute') db()->prepare('UPDATE users SET is_muted=0,mute_until=NULL WHERE id=?')->execute([$id]);
            json_out(['ok'=>true]);
        }
        if ($action==='admin_code' && $_SERVER['REQUEST_METHOD']==='POST') {
            require_csrf(); $b=body(); $code=strtoupper(preg_replace('/[^A-Z0-9-]/','',(string)($b['code']??''))); $type=(string)($b['reward_type']??'gold'); $amount=(int)($b['amount']??0); $max=max(1,min(100000,(int)($b['max_uses']??1))); $rid=$type==='item'?(int)($b['item_id']??0):null;
            if(strlen($code)<4 || !in_array($type,['gold','ruby','xp','item'],true) || $amount<1 || ($type==='item' && $rid<1)) json_out(['ok'=>false,'error'=>'Invalid code data.'],422);
            try {db()->prepare('INSERT INTO redeem_codes(code,reward_type,reward_id,amount,max_uses,expires_at) VALUES(?,?,?,?,?,?)')->execute([$code,$type,$rid,$amount,$max,!empty($b['expires_at'])?$b['expires_at']:null]);}catch(PDOException $e){json_out(['ok'=>false,'error'=>'Code already exists.'],409);}
            json_out(['ok'=>true,'code'=>$code]);
        }
        if ($action==='admin_codes') json_out(['ok'=>true,'codes'=>db()->query('SELECT code,reward_type,reward_id,amount,max_uses,uses,expires_at FROM redeem_codes ORDER BY id DESC LIMIT 100')->fetchAll()]);
        if ($action==='admin_transactions') { $q=db()->query('SELECT t.*,u.username FROM transactions t JOIN users u ON u.id=t.user_id ORDER BY t.id DESC LIMIT 100');json_out(['ok'=>true,'transactions'=>$q->fetchAll()]);}
    }
    json_out(['ok'=>false,'error'=>'Unknown action.'],404);
} catch(Throwable $e) {
    error_log((string)$e);
    json_out(['ok'=>false,'error'=>getenv('APP_ENV')==='production'?'Server error. Check PHP error log and .env/database settings.':$e->getMessage()],500);
}
