<?php
require __DIR__.'/server/bootstrap.php';
$done=is_file(__DIR__.'/server/data/admin.json');
$msg='';
if($_SERVER['REQUEST_METHOD']==='POST' && !$done){
  $key=(string)($_POST['install_key']??''); $pass=(string)($_POST['admin_password']??''); $confirm=(string)($_POST['confirm_password']??'');
  $expected=getenv('INSTALL_KEY') ?: '';
  if(!$expected || !hash_equals($expected,$key)) $msg='Install key is incorrect or missing in .env.';
  elseif(strlen($pass)<12) $msg='Admin password must be at least 12 characters.';
  elseif($pass!==$confirm) $msg='Passwords do not match.';
  else {
    try { $payload=['password_hash'=>password_hash($pass,PASSWORD_DEFAULT),'created_at'=>date(DATE_ATOM)]; file_put_contents(__DIR__.'/server/data/admin.json',json_encode($payload),LOCK_EX); chmod(__DIR__.'/server/data/admin.json',0600); $done=true; $msg='Admin password created. Delete install_key.php after confirming panel.php works.'; }
    catch(Throwable $e){$msg='Setup failed. Check .env database settings and create the database in GoogieHost cPanel first.'; error_log((string)$e);}
  }
}
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Install admin</title><style>body{font:16px system-ui;background:#101827;color:#eee;display:grid;place-items:center;min-height:100vh;margin:0}.card{width:min(420px,90vw);background:#1e293b;padding:28px;border-radius:18px}input,button{box-sizing:border-box;width:100%;padding:13px;margin:8px 0;border-radius:9px;border:1px solid #475569;background:#0f172a;color:white}button{background:#d97706;color:#111827;font-weight:800;cursor:pointer}.msg{color:#fbbf24}.muted{color:#94a3b8;font-size:13px}</style><div class="card"><h1>⚙️ Admin installation</h1><?php if($done):?><p>Admin is already installed. Remove this file from hosting.</p><a href="panel.php" style="color:#fbbf24">Open admin panel</a><?php else:?><p class="muted">Set INSTALL_KEY in .env before using this page. This creates the admin password hash; the key itself is never stored in the database.</p><form method="post"><input name="install_key" type="password" placeholder="Install key" required><input name="admin_password" type="password" placeholder="New admin password (12+ chars)" required><input name="confirm_password" type="password" placeholder="Confirm admin password" required><button>Create admin password</button></form><?php endif;?><?php if($msg):?><p class="msg"><?=htmlspecialchars($msg,ENT_QUOTES,'UTF-8')?></p><?php endif;?></div></html>
