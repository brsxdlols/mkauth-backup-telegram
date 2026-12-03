<?php
// Root-only backend. Never return Telegram responses, URLs or credentials.
if (PHP_SAPI !== 'cli' || posix_geteuid() !== 0) exit(1);
function backup_process_open($command,$descriptors,&$pipes) {
 if(is_array($command))$command=implode(' ',array_map('escapeshellarg',$command));
 return proc_open($command,$descriptors,$pipes);
}
const STATE = '/var/lib/mka-backup-telegram';
function readj($name, $default=[]) { $v=json_decode(@file_get_contents(STATE.'/'.$name),true); return is_array($v)?$v:$default; }
function writej($name,$v) { $p=STATE.'/'.$name; $t=$p.'.tmp'; if(file_put_contents($t,json_encode($v,JSON_UNESCAPED_UNICODE),LOCK_EX)===false) throw new Exception('Falha ao salvar configuração.'); chmod($t,0600); rename($t,$p); }
function latest() { $files=[]; foreach(glob('/opt/mk-auth/bckp/*') as $p) if(is_file($p)&&!is_link($p)) $files[]=$p; usort($files,function($a,$b){return filemtime($b)<=>filemtime($a);}); return $files?$files[0]:null; }
function api($c,$method,$data=[],$progress=[]) {
 $h=curl_init('https://api.telegram.org/bot'.$c['token'].'/'.$method);
 curl_setopt_array($h,[CURLOPT_NOPROGRESS=>false,CURLOPT_PROGRESSFUNCTION=>function($h,$dt,$dn,$ut,$un)use($method,$progress){static $last=0;if($method==='sendDocument'&&microtime(true)-$last>0.8){$last=microtime(true);writej('progress.json',['percent'=>$ut>0?min(99,(int)floor((($progress['done']??0)+($progress['bytes']??$ut)*min(1,$un/$ut))/($progress['total']??$ut)*99)):0,'phase'=>$ut>0&&$un>=$ut?'Aguardando confirmação…':($progress['phase']??'Enviando arquivo…'),'updated'=>time()]);}return 0;},CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>($method==='sendDocument'?$data:http_build_query($data)),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>$method==='sendDocument'?600:30]);
 $raw=curl_exec($h);$code=curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);$r=is_string($raw)?json_decode($raw,true):null;
 if(!is_array($r)||empty($r['ok'])) { $msg=$code===401?'Token inválido.':($code===403?'O bot não tem permissão neste chat.':($code===413?'Backup acima do limite de envio.':($code===429?'Telegram limitou os envios. Aguarde e tente novamente.':'Falha na comunicação com o Telegram. Confira token, Chat ID e acesso do bot.'))); throw new Exception($msg); } return $r['result'];
}
// One private temporary part at a time. Original backups are never changed.
function sendBackup($c,$p,$limit=49000000) {
 $source=fopen($p,'rb');if(!$source)throw new Exception('Não foi possível abrir o backup.');
 $tmp=null;$sent=0;$count=0;
 try {
  $wouldBlock=0;
  if(!flock($source,LOCK_SH|LOCK_NB,$wouldBlock))throw new Exception($wouldBlock?'O backup está em uso. Tente novamente.':'Não foi possível obter a trava de leitura do backup. Atualize o addon para aplicar as permissões do AppArmor.');
  $before=fstat($source);$size=$before['size'];if($size<=0)throw new Exception('O arquivo de backup está vazio.');
  $count=(int)ceil($size/$limit);
  $caption='💾 MK-AUTH: '.$c['name']."\n📦 Backup: ".basename($p)."\n🕐 Gerado: ".date('d/m/Y H:i:s',$before['mtime'])."\n📤 Enviado: ".date('d/m/Y H:i:s');
  if($count===1){api($c,'sendDocument',['chat_id'=>$c['chat'],'document'=>new CURLFile($p),'caption'=>$caption]);return 'Backup '.basename($p).' enviado com sucesso.';}
  // A unique batch prevents mixing parts from different attempts of the same backup.
  $batch='backup-'.date('Ymd-His').'-'.bin2hex(random_bytes(4));
  $hash=hash_init('sha256');$done=0;
  // Remove only our abandoned temporary parts from interrupted runs (global job lock held).
  foreach(glob(STATE.'/upload-*.tmp') as $old)if(!is_link($old)&&is_file($old))@unlink($old);
  $tmp=STATE.'/upload-'.bin2hex(random_bytes(12)).'.tmp';
  register_shutdown_function(function()use($tmp){if(is_file($tmp))@unlink($tmp);});
  for($i=1;$i<=$count;$i++){
   $bytes=min($limit,$size-$done);$phase='Enviando parte '.$i.' de '.$count.'…';
   writej('progress.json',['percent'=>(int)floor($done/$size*99),'phase'=>'Preparando parte '.$i.' de '.$count.'…','updated'=>time()]);
   $part=fopen($tmp,'wb');if(!$part)throw new Exception('Sem espaço ou permissão para preparar a parte.');chmod($tmp,0600);
   try {
    $remaining=$bytes;
    while($remaining>0){$block=fread($source,min(1048576,$remaining));if($block===false||$block==='')throw new Exception('Falha ao ler o backup.');
     hash_update($hash,$block);$length=strlen($block);$offset=0;
     while($offset<$length){$written=fwrite($part,substr($block,$offset));if($written===false||$written===0)throw new Exception('Sem espaço para preparar a parte.');$offset+=$written;}
     $remaining-=$length;
    }
   } finally {fclose($part);}
   $partName=$batch.'.part'.sprintf('%06d',$i);
   api($c,'sendDocument',['chat_id'=>$c['chat'],'document'=>new CURLFile($tmp,'application/octet-stream',$partName),'caption'=>$caption."\nParte ".$i.' de '.$count."\nLote: ".$batch."\nJunte todas as partes antes de restaurar. Aguarde a confirmação final do lote."],['done'=>$done,'bytes'=>$bytes,'total'=>$size,'phase'=>$phase]);
   $sent++;$done+=$bytes;unlink($tmp);
  }
  clearstatcache(true,$p);$after=stat($p);
  if(!$after||$before['size']!==$after['size']||$before['mtime']!==$after['mtime']||$before['ino']!==$after['ino'])throw new Exception('O backup mudou durante o envio. Descarte este lote e tente novamente.');
  $digest=hash_final($hash);
  // The manifest is delivered only after every part has been acknowledged.
  $guide="LOTE COMPLETO: ".$batch."\nBackup original: ".basename($p)."\nPartes: ".$count."\nBytes: ".$size."\nSHA-256 do arquivo reunido: ".$digest."\n\nBaixe TODAS as partes deste lote na mesma pasta vazia, sem renomear.\nLinux (nessa pasta):\ncat ".$batch.".part* > backup-restaurar.maz\nsha256sum backup-restaurar.maz\n\nWindows (Prompt de Comando, nessa pasta):\ncopy /b ".$batch.".part* backup-restaurar.maz\ncertutil -hashfile backup-restaurar.maz SHA256\n\nConfira o total de partes e compare o SHA-256 com o valor acima. Só restaure backup-restaurar.maz se forem iguais. As partes isoladas não são restauráveis. Não misture lotes. A conferência não substitui uma restauração de teste.\n";
  if(file_put_contents($tmp,$guide)===false)throw new Exception('Falha ao preparar instruções de restauração.');chmod($tmp,0600);
  writej('progress.json',['percent'=>99,'phase'=>'Enviando instruções e SHA-256…','updated'=>time()]);
  api($c,'sendDocument',['chat_id'=>$c['chat'],'document'=>new CURLFile($tmp,'text/plain',$batch.'-RESTAURAR.txt'),'caption'=>'Lote completo: '.$count.' partes. Leia as instruções e confira o SHA-256 antes de restaurar.'],['done'=>$size,'bytes'=>0,'total'=>$size,'phase'=>'Enviando instruções…']);
  return 'Backup '.basename($p).' enviado com sucesso em '.$count.' partes. Lote: '.$batch.'. Instruções e SHA-256 enviados ao chat.';
 } catch(Throwable $e){
  if($count>1)throw new Exception('Lote não concluído ('.$sent.' de '.$count.' partes confirmadas). Descarte as partes deste envio e repita. '.$e->getMessage());
  throw $e;
 } finally {if($tmp!==null&&is_file($tmp))@unlink($tmp);fclose($source);}
}
$a=isset($argv[1])&&$argv[1]==='tick'?['action'=>'tick']:json_decode(stream_get_contents(STDIN,8193),true);
$c=readj('config.json');$action=is_array($a)?($a['action']??''):'';
try {
 if($action==='status') { $p=latest(); echo json_encode(['ok'=>true,'config'=>['chat'=>$c['chat']??'','name'=>$c['name']??'','time'=>$c['time']??'06:30','enabled'=>!empty($c['enabled']),'token_set'=>!empty($c['token'])],'latest'=>$p?['name'=>basename($p),'size'=>filesize($p),'date'=>date('d/m/Y H:i',filemtime($p))]:null,'progress'=>readj('progress.json'),'history'=>readj('history.json'),'timezone'=>date_default_timezone_get()]);exit; }
 if($action==='discover'){
 $token=trim((string)($a['token']??''));if($token==='')$token=$c['token']??'';
 if(!preg_match('/^\d{5,20}:[A-Za-z0-9_-]{20,150}$/D',$token))throw new Exception('Informe o token do bot antes de buscar chats.');
 $candidate=['token'=>$token];$bot=api($candidate,'getMe');$webhook=api($candidate,'getWebhookInfo');
 if(!empty($webhook['url']))throw new Exception('Este bot usa webhook em outra integração. A busca automática não está disponível; informe o Chat ID manualmente ou use um bot exclusivo para backups.');
 $updates=api($candidate,'getUpdates',['limit'=>100,'timeout'=>0]);$chats=[];
 foreach($updates as $update){foreach(['message','edited_message','channel_post'] as $kind){$m=$update[$kind]??null;if(!is_array($m)||empty($m['chat']['id']))continue;$chat=$m['chat'];$id=(string)$chat['id'];$chats[$id]=['id'=>$id,'title'=>$chat['title']??trim(($chat['first_name']??'').' '.($chat['last_name']??'')),'type'=>$chat['type']??'chat'];}}
 echo json_encode(['ok'=>true,'message'=>$chats?'Selecione o chat de destino e depois salve a configuração.':'Nenhum chat encontrado. Adicione o bot ao grupo, envie /start@'.($bot['username']??'seu_bot').' e clique em Buscar chats novamente.','chats'=>array_values($chats),'bot'=>$bot['username']??''],JSON_INVALID_UTF8_SUBSTITUTE);exit;
 }
 if($action==='download'){$p=latest();if(!$p)exit(1);readfile($p);exit;}
 $lock=fopen(STATE.'/lock','c');if(!flock($lock,LOCK_EX|LOCK_NB))throw new Exception('Já existe uma operação em andamento. Aguarde.');
 if($action==='toggle'){$c['enabled']=!empty($a['enabled']);writej('config.json',$c);echo json_encode(['ok'=>true,'message'=>$c['enabled']?'Envio automático ativado.':'Envio automático desativado.']);exit;}
 if($action==='inspect'){
 $p=latest();if(!$p)throw new Exception('Nenhum backup disponível.');if(time()-filemtime($p)<120)throw new Exception('Aguarde a geração do backup terminar.');if(file_get_contents($p,false,null,0,3)!=='BZh')throw new Exception('Formato não reconhecido para validação.');$before=stat($p);
 $job=backup_process_open(['/usr/bin/timeout','120','/bin/bzip2','-t',$p],[['file','/dev/null','r'],['file','/dev/null','w'],['file','/dev/null','w']],$pipes);if(!is_resource($job)||proc_close($job)!==0)throw new Exception('Teste falhou ou excedeu o tempo limite. O arquivo pode estar incompleto ou corrompido.');clearstatcache(true,$p);$after=stat($p);if($before['size']!==$after['size']||$before['mtime']!==$after['mtime'])throw new Exception('Arquivo alterado durante a verificação. Repita o teste.');$message='Compressão bzip2 íntegra, sem corrupção detectada: '.basename($p).'. SHA-256: '.hash_file('sha256',$p).'. Não substitui uma restauração de teste.';$history=readj('history.json');array_unshift($history,['date'=>date('d/m/Y H:i:s'),'action'=>'inspect','ok'=>true,'message'=>$message]);writej('history.json',array_slice($history,0,100));echo json_encode(['ok'=>true,'message'=>$message]);exit;
 }
 if($action==='reveal'){
 $login=$a['native_user']??'';$password=$a['reveal_password']??'';
 if(!is_string($login)||$login===''||strlen($login)>255||!is_string($password)||strlen($password)>200)throw new Exception('Confirme a senha do usuário conectado ao MK-AUTH.');
 $attemptFile='native-reveal-'.hash('sha256',$login).'.json';$attempts=readj($attemptFile);
 if(($attempts['blocked_until']??0)>time())throw new Exception('Muitas tentativas. Aguarde cinco minutos e tente novamente.');
 $verified=false;
 // Native database bootstrap is scoped to the function: no credential duplication.
 $verifyNative=function($login,$password){
  require '/opt/mk-auth/include/conexao.php';
  $stmt=$LOADMYSQL->prepare("SELECT a.sha FROM sis_acesso a WHERE a.login=? AND a.ativo='sim' AND EXISTS(SELECT 1 FROM sis_perm p WHERE p.usuario=a.login AND p.nome='perm_backup' AND p.permissao='sim') LIMIT 1");
  if(!$stmt)throw new Exception('Não foi possível validar o usuário no MK-AUTH.');
  $stmt->bind_param('s',$login);$stmt->execute();$stmt->bind_result($hash);$found=$stmt->fetch();$stmt->close();$LOADMYSQL->close();
  return $found && is_string($hash) && password_verify(hash('sha256',$password),$hash);
 };
 $verified=$verifyNative($login,$password);
 if(!$verified){$count=(int)($attempts['count']??0)+1;writej($attemptFile,['count'=>$count>=5?0:$count,'blocked_until'=>$count>=5?time()+300:0]);throw new Exception('Senha incorreta ou usuário sem permissão de backup. Use a senha do usuário conectado ao MK-AUTH.');}
 writej($attemptFile,['count'=>0,'blocked_until'=>0]);echo json_encode(['ok'=>true,'token'=>$c['token']??'']);exit;
 }
 if($action==='save') {
  $token=trim((string)($a['token']??''));if($token==='')$token=$c['token']??'';
  $chat=trim((string)($a['chat']??''));$name=trim((string)($a['name']??''));$time=(string)($a['time']??'');
  if(!preg_match('/^\d{5,20}:[A-Za-z0-9_-]{20,150}$/D',$token))throw new Exception('Informe um token válido.');
  if(!preg_match('/^-?\d{1,25}$/D',$chat))throw new Exception('Informe um Chat ID numérico válido.');
  if($name===''||strlen($name)>120||preg_match('/[\x00-\x1f]/',$name))throw new Exception('Informe um nome com até 120 caracteres.');
  if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time))throw new Exception('Horário inválido.');
  $c=['token'=>$token,'chat'=>$chat,'name'=>$name,'time'=>$time,'enabled'=>!empty($a['enabled'])];writej('config.json',$c);
  echo json_encode(['ok'=>true,'message'=>'Configuração salva.']);exit;
 }
 if(!in_array($action,['test','send','tick'],true))throw new Exception('Operação inválida.');
 if($action==='tick') { $run=readj('schedule.json');$today=date('Y-m-d');if(empty($c['enabled'])||date('H:i')<($c['time']??'06:30')||($run['date']??'')===$today)exit; writej('schedule.json',['date'=>$today]); }
 if(empty($c['token'])||empty($c['chat']))throw new Exception('Salve o token e o Chat ID primeiro.');
 if($action==='test') { $bot=api($c,'getMe'); api($c,'getChat',['chat_id'=>$c['chat']]);api($c,'sendMessage',['chat_id'=>$c['chat'],'text'=>'✅ Integração de backup MK-AUTH validada: '.$c['name']]);$message='Integração validada e mensagem recebida pelo chat. Bot: @'.($bot['username']??''); }
 else {
  writej('progress.json',['percent'=>0,'phase'=>'Preparando envio…','updated'=>time()]);
  $p=latest();if(!$p)throw new Exception('Nenhum backup encontrado em /opt/mk-auth/bckp.');
  if(time()-filemtime($p)<120)throw new Exception('O backup é muito recente e pode estar sendo gerado. Aguarde dois minutos.');
  $message=sendBackup($c,$p);
 }

 $history=readj('history.json');array_unshift($history,['date'=>date('d/m/Y H:i:s'),'action'=>$action,'ok'=>true,'message'=>$message]);writej('history.json',array_slice($history,0,100));echo json_encode(['ok'=>true,'message'=>$message]);
} catch(Throwable $e) { $message=$e instanceof Exception?$e->getMessage():'Falha interna na operação.';if(!in_array($action,['status','save','discover','reveal'],true)){$h=readj('history.json');array_unshift($h,['date'=>date('d/m/Y H:i:s'),'action'=>$action,'ok'=>false,'message'=>$message]);writej('history.json',array_slice($h,0,100));} echo json_encode(['ok'=>false,'message'=>$message]);exit(1); }
