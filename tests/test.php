<?php
// Simulated Symcon API. Does not replace a test in real Symcon.
date_default_timezone_set('Europe/Berlin');
const IPS_KERNELSTARTED=10001; const VM_UPDATE=10603; const KR_READY=10103;
class IPSModuleStrict {
    public int $InstanceID=999; public array $props=[],$attrs=[],$buf=[],$messages=[]; public $lastView; public int $status=0;
    public function Create():void{} public function ApplyChanges():void{} public function MessageSink(int $TimeStamp,int $SenderID,int $Message,array $Data):void{} public function RequestAction(string $Ident,mixed $Value):void{} public function GetVisualizationTile():string{return '';}
    public function RegisterPropertyInteger($k,$v){$this->props[$k]??=$v;} public function RegisterPropertyBoolean($k,$v){$this->props[$k]??=$v;} public function RegisterPropertyString($k,$v){$this->props[$k]??=$v;}
    public function ReadPropertyInteger($k){return $this->props[$k];} public function ReadPropertyBoolean($k){return $this->props[$k];} public function ReadPropertyString($k){return $this->props[$k];}
    public function RegisterAttributeString($k,$v){$this->attrs[$k]??=$v;} public function ReadAttributeString($k){return $this->attrs[$k];} public function WriteAttributeString($k,$v){$this->attrs[$k]=$v;}
    public function SetBuffer($k,$v){$this->buf[$k]=$v;} public function GetBuffer($k){return $this->buf[$k]??'';} public function RegisterTimer(...$a){} public function SetTimerInterval(...$a){} public function SetVisualizationType(...$a){} public function SetStatus($s){$this->status=$s;}
    public function RegisterMessage($id,$msg){$this->messages[$id]=$msg;} public function UnregisterMessage($id,$msg){unset($this->messages[$id]);}
    public function UpdateVisualizationValue($v){$this->lastView=$v;} public function SendDebug(...$a){}
}
$instances=[100=>['ModuleInfo'=>['ModuleName'=>'OCPP Splitter'],'ConnectionID'=>0],200=>['ModuleInfo'=>['ModuleName'=>'OCPP Charging Point'],'ConnectionID'=>100],300=>['ModuleInfo'=>['ModuleName'=>'SMTP'],'ConnectionID'=>0],999=>['ModuleInfo'=>['ModuleName'=>'OCPP Abrechnung'],'ConnectionID'=>0]];
$cfg=[100=>['ValidIdTagList'=>json_encode([['IdTag'=>'AB12','FirstName'=>'Max','LastName'=>'Test','EMail'=>'max@example.test','Information'=>'Test','Extra'=>'preserve']])]];
$vars=[];$mails=[];$locks=[];
function IPS_GetKernelVersion(){return '9.0';} function IPS_GetKernelRunlevel(){return KR_READY;} function IPS_GetInstanceList(){return array_keys($GLOBALS['instances']);} function IPS_InstanceExists($id){return isset($GLOBALS['instances'][$id]);} function IPS_GetInstance($id){return $GLOBALS['instances'][$id];} function IPS_GetConfiguration($id){return json_encode($GLOBALS['cfg'][$id]??[]);} function IPS_SetProperty($id,$k,$v){$GLOBALS['cfg'][$id][$k]=$v;} function IPS_ApplyChanges($id){} function IPS_GetName($id){return 'P04LP13';} function IPS_GetChildrenIDs($id){return array_keys(array_filter($GLOBALS['vars'],fn($v)=>$v['parent']===$id));} function IPS_VariableExists($id){return isset($GLOBALS['vars'][$id]);} function IPS_GetVariable($id){return $GLOBALS['vars'][$id];} function IPS_GetParent($id){return $GLOBALS['vars'][$id]['parent'];} function IPS_GetObject($id){return $GLOBALS['vars'][$id];} function GetValue($id){return $GLOBALS['vars'][$id]['value'];}
function IPS_SemaphoreEnter($key,$timeout){if(isset($GLOBALS['locks'][$key]))return false;$GLOBALS['locks'][$key]=true;return true;} function IPS_SemaphoreLeave($key){unset($GLOBALS['locks'][$key]);}
function SMTP_SendMailAttachmentEx($id,$email,$subject,$body,$path){if(!empty($GLOBALS['smtpFail'])){trigger_error('Test SMTP connection refused',E_USER_WARNING);return false;}$GLOBALS['mails'][]=[$email,file_get_contents($path)];return true;}
function addVar($id,$name,$type,$value,$t,$parent=200){$GLOBALS['vars'][$id]=['ObjectName'=>$name,'ObjectIdent'=>'test'.$id,'VariableType'=>$type,'VariableChanged'=>$t,'VariableUpdated'=>$t,'value'=>$value,'parent'=>$parent];}
function updateVar($id,$v,$t){$GLOBALS['vars'][$id]['value']=$v;$GLOBALS['vars'][$id]['VariableChanged']=$t;$GLOBALS['vars'][$id]['VariableUpdated']=$t;}
function check($bool,$message){if(!$bool)throw new RuntimeException('FAIL: '.$message);echo 'OK: '.$message.PHP_EOL;}
require __DIR__.'/../OCPP Abrechnung/module.php';
$now=time()-60;$old=strtotime('first day of last month 12:00:00');
foreach([1,2] as $connector){$n=$connector*10;foreach([1=>['Status',3,'Available'],2=>['Transaktion Id Tag',3,'AB12'],3=>['Transaktion Id',1,123],4=>['Transaktion Zählerstand Start',1,100000],5=>['Transaktion Zählerstand Ende',1,99000],6=>['Transaktion',0,false]] as $k=>$a)addVar($n+$k,$a[0].' (Anschluss '.$connector.')',$a[1],$a[2],$now-100);}
addVar(1,'Status (Anschluss 0)',3,'Available',$now);
$o=new OCPPAbrechnung();$o->Create();$o->ApplyChanges();check($o->status===102,'automatic detection');check(count(json_decode($o->buf['Map'],true))===2,'two connectors, connector 0 ignored');
$o->props['Recording']=true;$o->props['Management']=true;$o->props['MailEnabled']=true;$o->props['SMTP']=300;$o->props['Accounting']='office@example.test';
function state($o){return json_decode($o->attrs['Data'],true);} function callAction($o,$name,$p){$o->RequestAction($name,json_encode($p));}
updateVar(14,100000,$now-1);updateVar(16,true,$now-1);updateVar(11,'Charging',$now);$o->MessageSink($now,11,VM_UPDATE,['Charging',true,'Available']);check(count(state($o)['active'])===1,'Charging starts session');$id=array_values(state($o)['active'])[0]['transaction_id'];
updateVar(11,'SuspendedEV',$now+1);$o->MessageSink($now+1,11,VM_UPDATE,['SuspendedEV',true,'Charging']);check(count(state($o)['active'])===1,'pause keeps session');
updateVar(11,'Charging',$now+2);$o->MessageSink($now+2,11,VM_UPDATE,['Charging',true,'SuspendedEV']);check(array_values(state($o)['active'])[0]['transaction_id']===$id,'resume same session');
updateVar(11,'Available',$now+3);$o->MessageSink($now+3,11,VM_UPDATE,['Available',true,'Charging']);check(count(state($o)['active'])===1,'stale end not billed');
updateVar(15,123456,$now+4);updateVar(16,false,$now+4);updateVar(13,0,$now+4);$o->Tick();check(count(state($o)['active'])===0&&state($o)['sessions'][$id]['verbrauch']===23.456,'delayed end, Wh to kWh');
$o->Tick();check(count(state($o)['sessions'])===1,'no duplicated end on poll');
callAction($o,'SaveRFID',['rfid'=>'AB12','first'=>'Max','last'=>'Updated','email'=>'max@example.test','info'=>'New']);$w=json_decode($cfg[100]['ValidIdTagList'],true)[0];check($w['Extra']==='preserve'&&$w['LastName']==='Updated','whitelist writes only intended fields, preserves extra');check(state($o)['sessions'][$id]['name']==='Max Test','historic name is frozen');
callAction($o,'SaveGroup',['name'=>'Firma','email'=>'client@example.test','send'=>true,'rfids'=>['ab12']]);check(state($o)['groups']['Firma']['rfids']===['AB12'],'group normalized');callAction($o,'SaveGroup',['name'=>'Duplicate','rfids'=>['AB12']]);check(!isset(state($o)['groups']['Duplicate']),'duplicate group assignment blocked');
callAction($o,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>'2,000','end_kwh'=>'12,500']);check(count(state($o)['sessions'])===2,'manual charge added');
$month=date('Y-m',$old);callAction($o,'SendMonth',['group'=>'Firma','month'=>$month]);$o->Tick();$o->Tick();check(count($mails)===2,'one accounting and one customer mail');check(str_contains($mails[0][1],'10,500'),'CSV decimal comma and consumption');callAction($o,'SendMonth',['group'=>'Firma','month'=>$month]);$o->Tick();check(count($mails)===2,'repeat send blocked');
check(OABEngine::due('2025-01',31,8,0)===strtotime('2025-02-28 08:00:00'),'short month clamps day');
$o->props['Recording']=false;$o->props['MailEnabled']=false;addVar(801,'OldSessions',3,json_encode([['rfid'=>'AB12','transaction_id'=>'0125-0042','wallbox'=>'P04LP13','startzeit'=>strtotime('2025-01-01'),'endzeit'=>strtotime('2025-01-02'),'start_kwh'=>1,'end_kwh'=>3]]),$now,0);$o->props['OldSessions']=801;check(str_starts_with($o->ImportLegacy(false),'Prüfung erfolgreich')&&count(state($o)['sessions'])===2,'dry-run import is read-only');check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&count(state($o)['sessions'])===3,'import');check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&count(state($o)['sessions'])===3,'idempotent import');check(state($o)['counters']['0125']===42,'historical counter reserved');
// Regression: old OCPP IDs 0 (string or int), missing ID, and a normal ID.
$z=['rfid'=>'AB12','transaction_id'=>0,'wallbox'=>'P04LP13','startzeit'=>strtotime('2025-02-01'),'endzeit'=>strtotime('2025-02-02'),'start_kwh'=>1,'end_kwh'=>3];
$z2=array_merge($z,['transaction_id'=>'0','startzeit'=>strtotime('2025-02-03'),'endzeit'=>strtotime('2025-02-04'),'start_kwh'=>3,'end_kwh'=>6]);
$z3=array_merge($z,['startzeit'=>strtotime('2025-02-05'),'endzeit'=>strtotime('2025-02-06'),'start_kwh'=>6,'end_kwh'=>8]);unset($z3['transaction_id']);
updateVar(801,json_encode([$z,$z2,$z3]),$now);
$before=state($o);check(str_starts_with($o->ImportLegacy(false),'Prüfung erfolgreich')&&state($o)===$before,'zero-ID dry-run read-only');
check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&count(state($o)['sessions'])===6,'two distinct zero-ID sessions and missing ID imported');
$imported=array_values(array_filter(state($o)['sessions'],fn($r)=>str_starts_with($r['transaction_id'],'ALT-')));
check(count($imported)===3&&count(array_unique(array_column($imported,'transaction_id')))===3&&array_column($imported,'legacy_id')===['0','0',''],'unique stable IDs and original IDs retained');
check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&count(state($o)['sessions'])===6,'zero-ID import idempotent');
updateVar(801,json_encode([$z,array_merge($z,['end_kwh'=>4])]),$now);$before=state($o);
check(str_contains($o->ImportLegacy(true),'Lade-ID-Konflikt')&&state($o)['sessions']===$before['sessions']&&count(state($o)['legacyReview'])===1,'contradictory zero-ID record quarantined');
updateVar(801,json_encode([$z,$z2,$z3]),$now);
$map=json_decode($o->buf['Map'],true);$p=array_values($map)[0];
$a=['aktiv'=>true,'rfid'=>'AB12','transaction_id'=>0,'wallbox'=>$p['name'],'startzeit'=>strtotime('2025-02-07'),'start_kwh'=>8];
addVar(802,'OldActive',3,json_encode(['WB1'=>$a]),$now,0);$o->props['OldActive']=802;
check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&count(state($o)['active'])===1,'active zero-ID session imported');
check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&count(state($o)['active'])===1,'active zero-ID import idempotent');
$active=array_values(state($o)['active'])[0];check(str_starts_with($active['transaction_id'],'ALT-')&&$active['legacy_id']==='0','active original ID retained');
// Regression: a valid-looking monthly billing ID can also be duplicated.
$d1=array_merge($z,['transaction_id'=>'0626-0012','startzeit'=>strtotime('2026-06-01 10:00'),'endzeit'=>strtotime('2026-06-01 11:00')]);
$d2=array_merge($d1,['startzeit'=>strtotime('2026-06-02 10:00'),'endzeit'=>strtotime('2026-06-02 11:00'),'start_kwh'=>3,'end_kwh'=>7]);
$d3=array_merge($d1,['wallbox'=>'P05LP14','start_kwh'=>10,'end_kwh'=>15]);
updateVar(801,json_encode([$d1,$d2,$d3,$d1]),$now); $before=state($o);
$report=$o->ImportLegacy(false); check(str_starts_with($report,'Prüfung erfolgreich')&&str_contains($report,'Mehrfach vergebene Lade-IDs ersetzt: 2')&&state($o)===$before,'regular duplicate IDs dry-run and count');
check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&count(state($o)['sessions'])===9,'three distinct regular-ID records, identical duplicate skipped');
$after=state($o); $renamed=array_values(array_filter($after['sessions'],fn($r)=>($r['legacy_id']??null)==='0626-0012'));
check(count($renamed)===2&&isset($after['sessions']['0626-0012'])&&$after['counters']['0626']===12,'regular ID retained once, two replacements and counter reserved');
check(array_sum(array_column($renamed,'verbrauch'))===9.0,'distinct consumption preserved');
updateVar(801,json_encode([$d3,$d2,$d1]),$now);
check(str_starts_with($o->ImportLegacy(true),'Import erfolgreich')&&state($o)===$after,'regular ID reimport in reverse order stable');
updateVar(801,json_encode([$d2,array_merge($d2,['end_kwh'=>8])]),$now);
check(str_contains($o->ImportLegacy(true),'Lade-ID-Konflikt')&&state($o)['sessions']===$after['sessions']&&count(state($o)['legacyReview'])===2,'same regular start different end quarantined');
updateVar(801,json_encode([$d2,array_merge($d2,['rfid'=>'OTHER'])]),$now);
check(str_contains($o->ImportLegacy(true),'Lade-ID-Konflikt')&&state($o)['sessions']===$after['sessions']&&count(state($o)['legacyReview'])===3,'same regular start different RFID quarantined');
updateVar(801,json_encode([$d1,$d2,$d3]),$now);
// Use a separate fresh module to test active versus completed ID collision.
$o2=new OCPPAbrechnung();$o2->Create();$o2->ApplyChanges();$o2->props['OldSessions']=801;$o2->props['OldActive']=802;
$a2=array_merge($a,['transaction_id'=>'0626-0012','startzeit'=>strtotime('2026-06-03 10:00')]);updateVar(802,json_encode(['WB1'=>$a2]),$now);
check(str_starts_with($o2->ImportLegacy(true),'Import erfolgreich')&&count(state($o2)['sessions'])===3&&count(state($o2)['active'])===1,'active regular ID colliding with completed record is imported separately');
$act2=array_values(state($o2)['active'])[0];check(str_starts_with($act2['transaction_id'],'ALT-')&&$act2['legacy_id']==='0626-0012','active regular collision retains original ID');
$before2=state($o2);check(str_starts_with($o2->ImportLegacy(true),'Import erfolgreich')&&state($o2)===$before2,'active regular collision idempotent');
// Mixed legacy data: one bad row must never prevent importing the valid rows.
$o3=new OCPPAbrechnung();$o3->Create();$o3->ApplyChanges();$o3->props['OldSessions']=801;$o3->props['OldActive']=802;$o3->props['OldGroups']=803;$o3->props['OldCounters']=804;
$t=strtotime('2025-03-01 10:00');
$good=['rfid'=>'AB12','transaction_id'=>'0325-0001','wallbox'=>'P04LP13','startzeit'=>$t,'endzeit'=>$t+3600,'start_kwh'=>10,'end_kwh'=>15,'verbrauch'=>5];
$badMeter=array_merge($good,['transaction_id'=>'0325-0002','startzeit'=>$t+7200,'endzeit'=>$t+10800,'end_kwh'=>9,'verbrauch'=>0]);
$badTime=array_merge($good,['transaction_id'=>'0325-0003','startzeit'=>$t+14400,'endzeit'=>$t+12000]);
$badConsumption=array_merge($good,['transaction_id'=>'0325-0004','startzeit'=>$t+18000,'endzeit'=>$t+21600,'verbrauch'=>99]);
$badMissing=array_merge($good,['transaction_id'=>'0325-0005','startzeit'=>$t+25000]);unset($badMissing['end_kwh']);
$badDate=array_merge($good,['transaction_id'=>'0325-0006','startzeit'=>'2025-02-30 10:00']);
$badFuture=array_merge($good,['transaction_id'=>'0325-0007','startzeit'=>time()+86400]);
$badField=array_merge($good,['transaction_id'=>'0325-0008','rfid'=>['bad']]);
$good2=array_merge($good,['transaction_id'=>'0325-0009','startzeit'=>$t+30000,'endzeit'=>$t+33000]);
$duplicate=array_merge($good,['transaction_id'=>'0325-0010']);
$conflict=array_merge($good,['transaction_id'=>'0325-0011','end_kwh'=>20,'verbrauch'=>10]);
$input=[$badMeter,$good,$badTime,$badConsumption,$badMissing,$badDate,$badFuture,$badField,'bad row',$good2,$duplicate,$conflict];
updateVar(801,json_encode($input),$now);
updateVar(802,json_encode(['bad'=>array_merge($a,['wallbox'=>'NOT FOUND'])]),$now);
addVar(803,'OldGroups',3,json_encode(['Firma'=>['email'=>'client@example.test','send'=>true,'rfids'=>['AB12']],'Bad'=>['email'=>'bad','rfids'=>['CD']]]),$now,0);
addVar(804,'OldCounters',3,json_encode(['0325'=>20,'bad'=>-1]),$now,0);
$before=state($o3);$report=$o3->ImportLegacy(false);check(str_starts_with($report,'Prüfung erfolgreich')&&str_contains($report,'Neue Prüffälle: 12')&&state($o3)===$before,'mixed dry run reports all 12 issues without writing');
$report=$o3->ImportLegacy(true);$mixed=state($o3);check(str_starts_with($report,'Import erfolgreich')&&count($mixed['sessions'])===2&&count($mixed['legacyReview'])===12,'mixed import preserves two valid charges and 12 raw review records');
check($mixed['counters']['0325']===20&&isset($mixed['groups']['Firma'])&&!isset($mixed['groups']['Bad']),'valid group and counter imported despite invalid peers');
check(in_array($badMeter,array_column($mixed['legacyReview'],'raw')),'negative meter original preserved');
check(str_starts_with($o3->ImportLegacy(true),'Import erfolgreich')&&state($o3)===$mixed,'mixed import idempotent');
check(json_decode(GetValue(801),true)===$input,'original source unchanged');
$o3->props['Recording']=true;$o3->props['Management']=true;$o3->props['MailEnabled']=true;$o3->props['SMTP']=300;$o3->props['Accounting']='office@example.test';
callAction($o3,'SendMonth',['group'=>'Firma','month'=>'2025-03']);check(count(state($o3)['jobs'])===0&&str_contains($o3->buf['Notice'],'Altdaten-Prüffälle'),'billing blocked for unresolved legacy records');
$keys=array_keys($mixed['legacyReview']);callAction($o3,'ResolveLegacyReview',['key'=>$keys[0],'reason'=>'']);check(state($o3)['legacyReview'][$keys[0]]['status']==='open','review cannot be resolved without reason');
foreach($keys as $k)callAction($o3,'ResolveLegacyReview',['key'=>$k,'reason'=>'Test: manually reviewed']);
check(count(state($o3)['legacyReview'])===12&&state($o3)['legacyReview'][$keys[0]]['status']==='resolved','review resolution keeps raw data');
callAction($o3,'SendMonth',['group'=>'Firma','month'=>'2025-03']);check(count(state($o3)['jobs'])===1,'billing allowed after explicit review');
$o3->props['Recording']=false;$o3->props['MailEnabled']=false;updateVar(801,'{broken',$now);updateVar(802,'null',$now);$before=state($o3);$report=$o3->ImportLegacy(true);check(str_contains($report,'OldSessions')&&str_contains($report,'OldActive')&&state($o3)===$before,'unreadable sources reported together; no changes');
check(str_contains($o3->GetVisualizationTile(),'Altdaten-Prüffälle'),'review UI present');
check(str_contains($o->GetVisualizationTile(),'Max Test'),'initial HTML contains saved data');
// v0.5: migration, master switch, invalid auto month, and cancellation.
$o4=new OCPPAbrechnung();$o4->Create();$o4->ApplyChanges();
$o4->props['Recording']=true;$o4->props['Management']=true;$o4->props['SMTP']=300;$o4->props['Accounting']='office@example.test';
callAction($o4,'SaveGroup',['name'=>'Firma','email'=>'client@example.test','send'=>true,'rfids'=>['AB12']]);
callAction($o4,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>2,'end_kwh'=>12]);
$sent=count($mails);callAction($o4,'SendMonth',['group'=>'Firma','month'=>$month]);$o4->Tick();
check(count($mails)===$sent&&!state($o4)['jobs']&&str_contains($o4->buf['Notice'],'gesperrt'),'master switch blocks manual send by default');
$o4->props['MailEnabled']=true;callAction($o4,'SendMonth',['group'=>'Firma','month'=>$month]);
$jobKey=array_key_first(state($o4)['jobs']);$raw=state($o4);unset($raw['jobs'][$jobKey]['mailPolicy']);$o4->attrs['Data']=OABEngine::encode($raw);
$o4->props['MailEnabled']=false;$o4->props['AutoMail']=true;$o4->props['AutoFrom']='11/2026';$o4->Tick();
check(count($mails)===$sent&&state($o4)['jobs'][$jobKey]['recipients']['office@example.test']['status']==='paused','old queued job migrated and held');
check(str_contains(json_decode($o4->lastView,true)['mailConfigError'],'Erster Abrechnungsmonat in der Instanzkonfiguration ungültig'),'specific configuration warning');
callAction($o4,'CancelMail',['key'=>$jobKey,'addr'=>'client@example.test']);check(state($o4)['jobs'][$jobKey]['recipients']['client@example.test']['status']==='canceled','cancel held recipient with master disabled');
$o4->props['MailEnabled']=true;$o4->Tick();check(count($mails)===$sent,'enabling master never auto releases migrated job');
// Charge completion in the same Tick must persist even when auto month is invalid.
updateVar(14,130000,$now+5);updateVar(13,456,$now+5);updateVar(16,true,$now+5);updateVar(11,'Charging',$now+6);$o4->MessageSink($now+6,11,VM_UPDATE,['Charging',true,'Available']);
updateVar(11,'Available',$now+7);$o4->MessageSink($now+7,11,VM_UPDATE,['Available',true,'Charging']);updateVar(15,140000,$now+8);updateVar(16,false,$now+8);updateVar(13,0,$now+8);$o4->Tick();
check(count(state($o4)['sessions'])===2&&count(state($o4)['active'])===0,'invalid auto month does not roll back completed charge');
$o4->props['AutoMail']=false;$o4->props['AutoFrom']='';callAction($o4,'RetryMail',['key'=>$jobKey,'addr'=>'office@example.test']);$o4->Tick();
check(count($mails)===$sent+1&&state($o4)['jobs'][$jobKey]['recipients']['office@example.test']['status']==='sent'&&state($o4)['jobs'][$jobKey]['recipients']['client@example.test']['status']==='canceled','only explicitly released recipient sent');
// Current pending jobs also respect the master switch.
callAction($o4,'RetryMail',['key'=>$jobKey,'addr'=>'client@example.test']);$o4->props['MailEnabled']=false;$o4->Tick();check(count($mails)===$sent+1,'master stops current queued mail');
callAction($o4,'CancelMail',['key'=>$jobKey,'addr'=>'client@example.test']);$o4->props['MailEnabled']=true;$o4->Tick();check(count($mails)===$sent+1,'canceled job not sent after re-enabling');
// v0.6: independent recipient settings, SMTP test, and paused migration.
$o6=new OCPPAbrechnung();$o6->Create();$o6->ApplyChanges();$o6->props['Management']=true;$o6->props['SMTP']=300;$o6->props['TestRecipient']='test@example.test';
$sent=count($mails);$before=state($o6);$report=$o6->TestMail();
check(str_contains($report,'TRUE')&&count($mails)===$sent+1&&$mails[$sent]===['test@example.test',"Test;Ergebnis\nOCPP;SMTP-Test\n"]&&state($o6)===$before,'test SMTP uses harmless CSV and never changes queue with master off');
$GLOBALS['smtpFail']=true;$report=$o6->TestMail();check(str_contains($report,'FALSE')&&str_contains($report,'Test SMTP connection refused')&&count($mails)===$sent+1,'test SMTP false and warning surfaced');$GLOBALS['smtpFail']=false;
$o6->props['MailEnabled']=true;check(str_contains($o6->TestMail(),'abgebrochen'),'test blocked with production master enabled');
$g=['name'=>'Customer','email'=>'customer@example.test','send'=>true,'accounting'=>false,'rfids'=>['AB12']];callAction($o6,'SaveGroup',$g);
callAction($o6,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>2,'end_kwh'=>12]);
$sent=count($mails);callAction($o6,'SendMonth',['group'=>'Customer','month'=>$month]);$o6->Tick();$o6->Tick();
$key=array_key_first(state($o6)['jobs']);check(count($mails)===$sent+1&&$mails[$sent][0]==='customer@example.test'&&count(state($o6)['jobs'][$key]['recipients'])===1,'customer-only without accounting address or active recording');
callAction($o6,'SendMonth',['group'=>'Customer','month'=>$month]);$o6->Tick();check(count($mails)===$sent+1,'customer-only cannot double send');
$o6->props['Accounting']='office@example.test';callAction($o6,'SaveGroup',array_merge($g,['accounting'=>true]));callAction($o6,'SendMonth',['group'=>'Customer','month'=>$month]);$o6->Tick();check(count($mails)===$sent+2&&$mails[$sent+1][0]==='office@example.test','explicit additional recipient gets original CSV once');
// A changed recipient policy must prevent release of old pending accounting mail.
$o7=new OCPPAbrechnung();$o7->Create();$o7->ApplyChanges();$o7->props['SMTP']=300;$o7->props['Accounting']='office@example.test';$o7->props['Management']=true;$o7->props['MailEnabled']=true;
callAction($o7,'SaveGroup',array_merge($g,['accounting'=>true]));callAction($o7,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>2,'end_kwh'=>12]);callAction($o7,'SendMonth',['group'=>'Customer','month'=>$month]);
$key=array_key_first(state($o7)['jobs']);$raw=state($o7);$raw['jobs'][$key]['mailPolicy']=1;$o7->attrs['Data']=OABEngine::encode($raw);$sent=count($mails);$o7->Tick();check(count($mails)===$sent&&state($o7)['jobs'][$key]['recipients']['office@example.test']['status']==='paused','v0.5 pending jobs paused during migration');
callAction($o7,'SaveGroup',$g);callAction($o7,'RetryMail',['key'=>$key,'addr'=>'office@example.test']);$o7->Tick();check(count($mails)===$sent&&state($o7)['jobs'][$key]['recipients']['office@example.test']['status']==='paused','excluded accounting recipient cannot be released');
callAction($o7,'RetryMail',['key'=>$key,'addr'=>'customer@example.test']);$GLOBALS['smtpFail']=true;$o7->Tick();check(state($o7)['jobs'][$key]['recipients']['customer@example.test']['status']==='error'&&str_contains(state($o7)['jobs'][$key]['recipients']['customer@example.test']['error'],'Test SMTP connection refused'),'real CSV failure logged with SMTP warning');$GLOBALS['smtpFail']=false;
$o7->Tick();check(count($mails)===$sent,'SMTP failure does not blindly retry');callAction($o7,'RetryMail',['key'=>$key,'addr'=>'customer@example.test']);$o7->Tick();check(count($mails)===$sent+1&&$mails[$sent][0]==='customer@example.test','explicit customer retry succeeds without accounting');
$o8=new OCPPAbrechnung();$o8->Create();$o8->ApplyChanges();$o8->props['SMTP']=300;$o8->props['Accounting']='office@example.test';$o8->props['Management']=true;$o8->props['MailEnabled']=true;
callAction($o8,'SaveGroup',array_merge($g,['email'=>'']));callAction($o8,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>2,'end_kwh'=>12]);callAction($o8,'SendMonth',['group'=>'Customer','month'=>$month]);check(!state($o8)['jobs']&&str_contains($o8->buf['Notice'],'kein E-Mail-Empfänger'),'no recipient no mail');
callAction($o8,'SaveGroup',array_merge($g,['email'=>'','accounting'=>true]));$sent=count($mails);callAction($o8,'SendMonth',['group'=>'Customer','month'=>$month]);$o8->Tick();check(count($mails)===$sent+1&&$mails[$sent][0]==='office@example.test','accounting only');
// Import older group shape without overwriting new accounting choice.
$o7->props['MailEnabled']=false;$o7->props['OldGroups']=805;addVar(805,'OldGroups',3,json_encode(['Customer'=>['email'=>'customer@example.test','send'=>true,'rfids'=>['AB12']]]),$now,0);$before=state($o7);check(str_starts_with($o7->ImportLegacy(true),'Import erfolgreich')&&state($o7)['groups']===$before['groups']&&state($o7)['legacyReview']===$before['legacyReview'],'legacy group reimport preserves accounting opt-out');
$o9=new OCPPAbrechnung();$o9->Create();$o9->ApplyChanges();$o9->props['SMTP']=300;$o9->props['Management']=true;$o9->props['MailEnabled']=true;$o9->props['Recording']=true;$o9->props['AutoMail']=true;$o9->props['AutoFrom']=$month;$o9->props['Day']=1;$o9->props['Hour']=0;$o9->props['Minute']=0;
callAction($o9,'SaveGroup',$g);callAction($o9,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>2,'end_kwh'=>12]);$sent=count($mails);$o9->Tick();$o9->Tick();check(count($mails)===$sent+1&&$mails[$sent][0]==='customer@example.test','automatic customer-only billing with empty accounting address');
// v0.7: independent tag policies, group precedence, recipient-level overlap, archive.
$whitelist=json_decode($cfg[100]['ValidIdTagList'],true);$whitelist[]=['IdTag'=>'XY34','FirstName'=>'Single','LastName'=>'Test','EMail'=>'single@example.test','Information'=>''];$cfg[100]['ValidIdTagList']=json_encode($whitelist);
$o10=new OCPPAbrechnung();$o10->Create();$o10->ApplyChanges();$o10->props['Management']=true;$o10->props['SMTP']=300;$o10->props['MailEnabled']=true;$o10->props['Accounting']='office@example.test';
callAction($o10,'ManualSession',['rfid'=>'XY34','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>2,'end_kwh'=>12]);
callAction($o10,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old+7200,'endzeit'=>$old+10800,'start_kwh'=>12,'end_kwh'=>17]);
$sent=count($mails);callAction($o10,'SendMonth',['kind'=>'individual','tag'=>'XY34','month'=>$month]);$o10->Tick();
check(count($mails)===$sent+1&&$mails[$sent][0]==='single@example.test'&&str_contains($mails[$sent][1],'XY34')&&!str_contains($mails[$sent][1],'AB12'),'single RFID manual sends only own rows, default customer only');
callAction($o10,'SendMonth',['kind'=>'individual','tag'=>'XY34','month'=>$month]);$o10->Tick();check(count($mails)===$sent+1,'single manual dedupe');
callAction($o10,'SaveIndividual',['rfid'=>'XY34','customer'=>false,'accounting'=>true,'send'=>false]);callAction($o10,'SendMonth',['kind'=>'individual','tag'=>'XY34','month'=>$month]);$o10->Tick();check(count($mails)===$sent+2&&$mails[$sent+1][0]==='office@example.test','single accounting only, add new recipient');
callAction($o10,'SaveGroup',['name'=>'Mixed','email'=>'single@example.test','accounting'=>false,'send'=>true,'rfids'=>['XY34','AB12']]);callAction($o10,'SendMonth',['group'=>'Mixed','month'=>$month]);$o10->Tick();check(count($mails)===$sent+2&&str_contains($o10->buf['Notice'],'Überschneidung'),'group cannot send overlapping records to same recipient');
callAction($o10,'SaveGroup',['name'=>'Mixed','email'=>'other@example.test','accounting'=>false,'send'=>true,'rfids'=>['XY34','AB12']]);callAction($o10,'SendMonth',['group'=>'Mixed','month'=>$month]);$o10->Tick();check(count($mails)===$sent+3&&$mails[$sent+2][0]==='other@example.test','explicit group to distinct recipient allowed');
callAction($o10,'SaveIndividual',['rfid'=>'XY34','customer'=>true,'accounting'=>false,'send'=>true]);check(str_contains($o10->buf['Notice'],'Exportgruppe')&&!state($o10)['individual']['XY34']['send'],'grouped tag cannot enable individual automation');
$o11=new OCPPAbrechnung();$o11->Create();$o11->ApplyChanges();$o11->props['Management']=true;$o11->props['SMTP']=300;$o11->props['MailEnabled']=true;$o11->props['Recording']=true;$o11->props['AutoMail']=true;$o11->props['AutoFrom']=$month;$o11->props['Day']=1;$o11->props['Hour']=0;$o11->props['Minute']=0;
callAction($o11,'ManualSession',['rfid'=>'XY34','wallbox'=>'P04LP13','startzeit'=>$old,'endzeit'=>$old+3600,'start_kwh'=>2,'end_kwh'=>12]);callAction($o11,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$old+7200,'endzeit'=>$old+10800,'start_kwh'=>12,'end_kwh'=>17]);
callAction($o11,'SaveIndividual',['rfid'=>'XY34','customer'=>true,'accounting'=>false,'send'=>true]);check(state($o11)['individual']['XY34']['from']===date('Y-m'),'new individual automation starts current month');
$sent=count($mails);$o11->Tick();check(count($mails)===$sent,'no retroactive individual automatic send');
$raw=state($o11);$raw['individual']['XY34']['from']=$month;$o11->attrs['Data']=OABEngine::encode($raw);$o11->Tick();$o11->Tick();check(count($mails)===$sent+1&&$mails[$sent][0]==='single@example.test','automatic individual without confirmation even with unrelated unassigned tag');
check(str_contains(state($o11)['issues']['mail:'.$month]['text'],'AB12'),'unassigned tag warning retained');
callAction($o11,'SaveGroup',['name'=>'New','email'=>'group@example.test','accounting'=>false,'send'=>true,'rfids'=>['XY34']]);check(!state($o11)['individual']['XY34']['send'],'group assignment disables individual auto');
callAction($o11,'DeleteGroup',['name'=>'New']);check(!state($o11)['individual']['XY34']['send'],'group removal does not silently reactivate single auto');
// Archive an old v0.6-shaped state; preserve original CSV, old IDs and recipient status.
$o12=new OCPPAbrechnung();$o12->Create();$o12->ApplyChanges();$o12->props['Management']=true;$o12->props['SMTP']=300;$o12->props['MailEnabled']=true;$o12->props['VisibleYears']=5;
$archiveYear=(int)date('Y')-2;$archiveMonth=$archiveYear.'-06';$t=strtotime($archiveMonth.'-01 12:00');
callAction($o12,'SaveGroup',['name'=>'Old','email'=>'archive@example.test','accounting'=>false,'send'=>true,'rfids'=>['AB12']]);callAction($o12,'ManualSession',['rfid'=>'AB12','wallbox'=>'P04LP13','startzeit'=>$t,'endzeit'=>$t+3600,'start_kwh'=>1,'end_kwh'=>3]);callAction($o12,'SendMonth',['group'=>'Old','month'=>$archiveMonth]);$o12->Tick();$key=array_key_first(state($o12)['jobs']);$original=state($o12)['jobs'][$key];$id=array_key_first(state($o12)['sessions']);
$raw=state($o12);$raw['jobs'][$key]['recipients']['waiting@example.test']=['email'=>'waiting@example.test','status'=>'pending','at'=>0,'error'=>''];unset($raw['archive'],$raw['autoFloor'],$raw['individual']);$o12->attrs['Data']=OABEngine::encode($raw);$o12->props['VisibleYears']=2;$o12->props['MailEnabled']=false;$o12->Tick();$stored=state($o12);$view=json_decode($o12->lastView,true);
check(!isset($stored['sessions'][$id],$stored['jobs'][$key])&&isset($stored['archive'][$archiveYear]['sessions'][$id],$stored['archive'][$archiveYear]['jobs'][$key]),'v0.6 data archived atomically');
check($stored['archive'][$archiveYear]['jobs'][$key]['csv']===$original['csv']&&$stored['archive'][$archiveYear]['jobs'][$key]['recipients']['archive@example.test']['status']==='sent','archive keeps original CSV and sent ledger');
check($stored['archive'][$archiveYear]['jobs'][$key]['recipients']['waiting@example.test']['status']==='paused','old pending paused even with master off');
check(!$view['sessions']&&!$view['jobs']&&$view['archive'][0]['year']===$archiveYear&&$view['archive'][0]['open']===1,'old details excluded from normal visualization, open archive warning');
$archive=json_decode($o12->ExportArchive($archiveYear),true);check(isset($archive['sessions'][$id],$archive['jobs'][$key])&&$archive['jobs'][$key]['csv']===$original['csv'],'archive export contains original sessions and CSV');
callAction($o12,'ExportArchive',['year'=>$archiveYear,'token'=>'test_token']);check(json_decode($o12->lastView,true)['archiveExport']['token']==='test_token','archive download response token');
$sent=count($mails);$o12->props['MailEnabled']=true;callAction($o12,'SendMonth',['group'=>'Old','month'=>$archiveMonth]);$o12->Tick();check(count($mails)===$sent&&str_contains($o12->buf['Notice'],'Archivierter Monat'),'archived month cannot send');
$o12->props['VisibleYears']=5;$o12->Tick();check(isset(state($o12)['sessions'][$id],state($o12)['jobs'][$key])&&state($o12)['jobs'][$key]['csv']===$original['csv'],'expanding window restores records without loss');callAction($o12,'SendMonth',['group'=>'Old','month'=>$archiveMonth]);$o12->Tick();check(count($mails)===$sent,'restored sent recipient still deduplicated');
check(state($o12)['autoFloor']===date('Y',strtotime('-1 year')).'-01','expanding years never lowers automatic billing floor');
check(OABEngine::firstYear(2,2029)===2028&&OABEngine::firstYear(2,2030)===2029&&OABEngine::firstYear(0,2030)===1970,'calendar rollover, two years and unlimited');
if (isset($argv[1]))file_put_contents($argv[1],$o->GetVisualizationTile());
echo 'ALL TESTS PASSED'.PHP_EOL;
