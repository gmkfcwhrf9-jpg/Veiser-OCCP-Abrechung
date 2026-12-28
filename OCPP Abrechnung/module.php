<?php
require_once __DIR__.'/engine.php';

class OABBillingBlocked extends RuntimeException {}

class OCPPAbrechnung extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('Central',0);
        $this->RegisterPropertyInteger('LiveLegacy',0);
        $this->RegisterPropertyInteger('LiveLegacyActive',0);
        $this->RegisterPropertyString('LiveLegacyFrom','2026-12-15');
        $this->RegisterPropertyString('LiveLegacyPoints','P22LP06,P27LP11,P28LP12,P24LP8,P25LP09,P23LP07,P26LP10,P06LP2,P30LP01,P20LP04,P19LP03');
        $this->RegisterPropertyInteger('SMTP',0);
        $this->RegisterPropertyBoolean('Recording',false);
        $this->RegisterPropertyBoolean('Management',false);
        $this->RegisterPropertyBoolean('AutoMail',false);
        $this->RegisterPropertyBoolean('MailEnabled',false);
        $this->RegisterPropertyString('AutoFrom','');
        $this->RegisterPropertyString('Accounting','');
        $this->RegisterPropertyString('TestRecipient','');
        $this->RegisterPropertyString('AlertRecipient','');
        $this->RegisterPropertyBoolean('CustomMailSignature',false);
        $this->RegisterPropertyString('MailSignature','');
        $this->RegisterPropertyString('MailExtra','');
        $this->RegisterPropertyInteger('Day',3);
        $this->RegisterPropertyInteger('VisibleYears',2);
        $this->RegisterPropertyInteger('Hour',8);
        $this->RegisterPropertyInteger('Minute',0);
        $this->RegisterPropertyString('ManualMap','[]');
        foreach(['OldSessions','OldActive','OldGroups','OldCounters'] as $p) { $this->RegisterPropertyInteger($p,0); }
        $this->RegisterAttributeString('Data',OABEngine::encode(OABEngine::blank()));
        $this->RegisterTimer('Tick',0,'OAB_Tick($_IPS["TARGET"]);');
        $this->SetVisualizationType(1);
    }
    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetVisualizationType(version_compare(IPS_GetKernelVersion(),'9.1','>=')?2:1);
        $this->RegisterMessage(0,IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel()===KR_READY) { $this->Refresh(); }
        if ($this->GetBuffer('Error')==='Ungültiger Monat.') { $this->SetBuffer('Error',''); }
        $this->SetTimerInterval('Tick',5000);
    }
    public function MessageSink(int $TimeStamp,int $SenderID,int $Message,array $Data): void
    {
        if ($Message===IPS_KERNELSTARTED) { $this->Refresh(); return; }
        if ($Message!==VM_UPDATE || !$this->ReadPropertyBoolean('Recording')) { return; }
        try {
            foreach($this->map() as $key=>$p) {
                if (!in_array($SenderID,$this->watchIDs($p),true)) { continue; }
                if (!empty($p['incomplete'])) { $this->Refresh(); $p=$this->map()[$key]??$p; if (!empty($p['incomplete'])) return; }
                $this->locked(function(array &$s) use($key,$p,$SenderID,$Data,$TimeStamp) {
                    if ($this->legacyManaged($s,$key,$p)) return;
                    if ($this->location($s,$key)['type']==='home') {
                        $this->homeEvent($s,$key,$p,$SenderID,$Data,$TimeStamp);
                    }
                    if (($p['status']??0)===$SenderID && ($Data[1]??false)) {
                        $this->observe($s,$key,$p,(string)$Data[0],$TimeStamp,false);
                    } elseif (isset($s['pendingStart'][$key]) || isset($s['active'][$key]) || isset($s['excluded'][$key]) || $this->location($s,$key)['type']==='home') {
                        $v=$this->snapshot($p);
                        $this->observe($s,$key,$p,(string)($v['status']??''),(int)($v['statusChanged']??time()),true);
                    }
                });
                $this->publish(); return;
            }
        } catch(Throwable $e) { $this->failure($e); }
    }
    private function state(): array
    {
        $s=OABEngine::decode($this->ReadAttributeString('Data'));
        if (($s['schema']??0)!==1) { throw new RuntimeException('Unbekanntes Datenformat; keine Daten überschrieben.'); }
        $s['budgets'] ??= [];
        $s['budgetMonths'] ??= [];
        $s['budgetMail'] ??= [];
        $s['legacyReview'] ??= [];
        $s['individual'] ??= [];
        $s['pendingStart'] ??= [];
        $s['issueHistory'] ??= [];
        $s['alerts'] ??= [];
        $s['excluded'] ??= [];
        $s['observed'] ??= [];
        $s['homeEvidence'] ??= [];
        $s=OABEngine::unpackArchive($s);
        // v0.7 recovery messages are advisory if a complete, plausible record exists.
        foreach($s['issues'] as $key=>$issue) {
            if (!str_starts_with((string)$key,'recovery:')) { continue; }
            $r=$s['sessions'][substr((string)$key,9)]??null;
            if ($r && $this->plausible($r)) { $this->archiveIssue($s,(string)$key,'Vollständige Ladung; Startzeit-Hinweis ohne Versandblockade.'); }
        }
        foreach($s['issues'] as $key=>$issue) {
            if (!str_starts_with((string)$key,'missed:') || !isset($issue['snapshot'],$issue['pending'])) continue;
            $v=$issue['snapshot']; $t=(int)$issue['pending']['at']; $point=substr((string)$key,7,-strlen((string)$t)-1);
            foreach($s['sessions'] as $r) {
                if (($r['point_key']??'')!==$point || !$this->plausible($r) || (int)$r['startzeit']!==$t || OABEngine::rfid($v['rfid']??'')!==$r['rfid'] || empty($v['tx']) || (int)($r['ocpp_tx']??0)!==(int)$v['tx'] || !isset($v['start'],$v['end']) || abs($r['start_kwh']-$v['start']/1000)>0.0009 || abs($r['end_kwh']-$v['end']/1000)>0.0009) continue;
                $this->archiveIssue($s,(string)$key,'Identische Transaktion bereits vollständig abgerechnet.'); break;
            }
        }
        // Upgrade: pause existing pending deliveries for explicit review of the recipient policy.
        foreach ($s['jobs'] as &$job) {
            if (($job['mailPolicy']??0)===2) {
                // Only old automatic jobs paused by the obsolete data gate; never release canceled/uncertain jobs.
                foreach($job['recipients'] as &$r) {
                    if (!empty($job['automatic']) && ($r['status']??'')==='paused' && in_array($r['error']??'',['Nachträglich erkannter Ladestart noch nicht geprüft.','Offene Prüfhinweise im Abrechnungsmonat.','Offene Ladevorgänge im Abrechnungsmonat.'],true)) {
                        $r['status']='pending'; $r['error']='';
                    }
                }
                unset($r); continue;
            }
            foreach ($job['recipients'] as &$r) {
                if ($r['status']==='pending') { $r['status']='paused'; $r['error']='Altauftrag: vor Freigabe bisherigen Versand prüfen.'; }
                elseif ($r['status']==='sending') { $r['status']='uncertain'; $r['error']='Versandstatus vor Update unklar; Postausgang prüfen.'; }
            }
            unset($r); $job['mailPolicy']=2;
        }
        unset($job);
        return $s;
    }
    private function locked(callable $fn,bool $write=true): mixed
    {
        $lock='OAB_'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock,10000)) { throw new RuntimeException('Abrechnung beschäftigt.'); }
        try {
            $s=$this->state(); $old=$this->ReadAttributeString('Data'); $ret=$fn($s); $new=OABEngine::encode(OABEngine::packArchive($s,$this->firstYear()));
            if ($write && $old!==$new) { $this->WriteAttributeString('Data',$new); }
            return $ret;
        } finally { IPS_SemaphoreLeave($lock); }
    }
    private function firstYear(): int
    { return OABEngine::firstYear($this->ReadPropertyInteger('VisibleYears')); }
    public function ExportArchive(int $year): string
    {
        if ($year<1970 || $year >= $this->firstYear()) { throw new RuntimeException('Kein archiviertes Kalenderjahr.'); }
        $s=$this->state(); $a=OABEngine::archiveYear($s,$year);
        return OABEngine::encode(['format'=>'OCPP Abrechnung Jahresarchiv 1','year'=>$year,'exportedAt'=>time()]+$a);
    }
    private function failure(Throwable $e): void
    {
        $this->SetBuffer('Error',$e->getMessage());
        $this->SendDebug('OCPP Abrechnung',$e->getMessage(),0);
    }
    private function central(): int
    {
        $id=$this->ReadPropertyInteger('Central');
        if ($id>0) { $this->whitelist($id); return $id; }
        $found=[];
        foreach(IPS_GetInstanceList() as $i) {
            if ($i===$this->InstanceID) { continue; }
            $info=IPS_GetInstance($i)['ModuleInfo']['ModuleName']??'';
            if (stripos($info,'OCPP')===false || stripos($info,'Charging Point')!==false) { continue; }
            try { $this->whitelist($i); $found[]=$i; } catch(Throwable) { }
        }
        if (count($found)!==1) { throw new RuntimeException('OCPP-Zentralinstanz auswählen (automatisch nicht eindeutig).'); }
        return $found[0];
    }
    private function rawWhitelist(int $central): array
    {
        if (!IPS_InstanceExists($central)) { throw new RuntimeException('OCPP-Zentralinstanz fehlt.'); }
        $c=OABEngine::decode(IPS_GetConfiguration($central));
        if (!isset($c['ValidIdTagList']) || !is_string($c['ValidIdTagList'])) { throw new RuntimeException('Keine zentrale ValidIdTagList gefunden.'); }
        return OABEngine::decode($c['ValidIdTagList']);
    }
    private function whitelist(int $central): array
    {
        $list=$this->rawWhitelist($central);
        $stored=OABEngine::decode($this->ReadAttributeString('Data'));
        foreach($stored['budgets']??[] as $b) {
            if (($b['central']??0)!==$central || empty($b['held'])) continue;
            $tag=OABEngine::rfid($b['held']['IdTag']);
            if (!array_filter($list,fn($w)=>OABEngine::rfid($w['IdTag']??'')===$tag)) $list[]=$b['held'];
        }
        return $list;
    }
    private function budgetCalculate(array &$s): void
    {
        $month=date('Y-m');
        foreach($s['budgets'] as $tag=>&$b) {
            if (!empty($b['disabled'])) { $b['due']=false; continue; }
            $tot=[];
            foreach($s['sessions'] as $r) {
                if ($r['rfid']!== (string)$tag || $r['startzeit']<$b['since']) continue;
                $m=date('Y-m',$r['startzeit']); $price=0;
                foreach($b['prices'] as $v) if ($v['at']<=$r['startzeit']) $price=$v['price'];
                $tot[$m]=($tot[$m]??0)+$r['verbrauch']*($b['unit']==='EUR'?$price:1);
            }
            $m=date('Y-m',$b['since']);
            while($m<=$month) {
                $limit=$s['budgetMonths'][$tag][$m]['limit']??$b['limit'];
                if ($m===$month) $limit=$b['limit'];
                $used=round($tot[$m]??0,$b['unit']==='EUR'?2:3);
                $s['budgetMonths'][$tag][$m]=['limit'=>$limit,'used'=>$used,'unit'=>$b['unit']];
                $m=date('Y-m',strtotime($m.'-01 +1 month'));
            }
            $b['used']=$s['budgetMonths'][$tag][$month]['used']??0;
            $b['due']=$b['used']>=$b['limit'];
        }
        unset($b);
    }
    private function budgetSync(): void
    {
        $recording=$this->ReadPropertyBoolean('Recording');
        $this->locked(function(array &$s){$this->budgetCalculate($s);});
        $s=$this->state(); if (!$s['budgets']) return;
        $central=$this->central(); $lock='OAB_whitelist_'.$central;
        if (!IPS_SemaphoreEnter($lock,0)) return;
        try {
            foreach($s['budgets'] as $tag=>$b) {
                if ((!$recording && empty($b['disabled'])) || ($b['central']??0)!==$central || !empty($b['fault'])) continue;
                $list=$this->rawWhitelist($central); $idx=null;
                foreach($list as $i=>$w) if (OABEngine::rfid($w['IdTag']??'')===(string)$tag) {$idx=$i;break;}
                $hold=!empty($b['held']);
                if (!$hold && (!$b['due'] || $idx===null)) continue;
                if ($hold && $b['due'] && $idx===null && empty($b['pending'])) continue;
                if ($hold && $b['due'] && $idx!==null && empty($b['pending'])) {
                    $this->budgetFault((string)$tag,'RFID wurde extern wieder freigegeben. Bitte zentrale Liste prüfen.'); continue;
                }
                if (!$hold) {
                    $entry=$list[$idx];
                    $this->locked(function(array &$x) use($tag,$entry){$x['budgets'][$tag]['held']=$entry;$x['budgets'][$tag]['pending']=true;});
                    $b['held']=$entry;
                }
                try {
                    if ($b['due']) {if ($idx!==null) unset($list[$idx]);}
                    else {if ($idx===null) $list[]=$b['held'];}
                    IPS_SetProperty($central,'ValidIdTagList',OABEngine::encode(array_values($list))); IPS_ApplyChanges($central);
                    $present=false; foreach($this->rawWhitelist($central) as $w) if(OABEngine::rfid($w['IdTag']??'')===(string)$tag) $present=true;
                    if ($present===$b['due']) throw new RuntimeException('Zentrale Liste nicht bestätigt.');
                    $this->locked(function(array &$x) use($tag,$b){$x['budgets'][$tag]['pending']=false;if(!$b['due']) unset($x['budgets'][$tag]['held']);});
                } catch(Throwable $e) {$this->budgetFault((string)$tag,$e->getMessage());}
            }
        } finally {IPS_SemaphoreLeave($lock);}
    }
    private function budgetFault(string $tag,string $message): void
    {
        $this->locked(function(array &$s) use($tag,$message){$s['budgets'][$tag]['fault']=$message;});
    }
    private function budgetNotify(): void
    {
        if (!$this->ReadPropertyBoolean('MailEnabled')) return;
        $s=$this->state(); $month=date('Y-m'); $admin=$this->ReadPropertyString('AlertRecipient');
        foreach($s['budgets'] as $tag=>$b) {
            $fault=$b['fault']??''; if (!$fault && empty($b['due'])) continue;
            $key=$tag.':'.$month.($fault?':fault':':limit');
            if (isset($s['budgetMail'][$key])) continue;
            $emails=[$admin]; if (!$fault) foreach($this->whitelist($this->central()) as $w) if(OABEngine::rfid($w['IdTag']??'')===(string)$tag) $emails[]=$w['EMail']??'';
            $emails=array_unique(array_map(fn($e)=>strtolower(trim($e)),$emails));
            $this->locked(function(array &$x) use($key){$x['budgetMail'][$key]='attempt';});
            $errors=[]; foreach($emails as $email) {if(!filter_var($email,FILTER_VALIDATE_EMAIL)) {$errors[]='Empfänger fehlt';continue;} try {$body='RFID '.$tag.' / '.$month.' – '.($fault?:'Monatsbudget ausgeschöpft: '.$b['used'].' / '.$b['limit'].' '.$b['unit']);$this->sendAttachment($this->smtpInstance(),$email,'OCPP Ladebudget',$body,'ladebudget.txt',$body);} catch(Throwable $e){$errors[]=$e->getMessage();}}
            $this->locked(function(array &$x) use($key,$errors){$x['budgetMail'][$key]=$errors?implode('; ',$errors):'sent';});
        }
    }
    private function names(): array
    {
        $out=[];
        foreach($this->whitelist($this->central()) as $w) { $out[OABEngine::rfid($w['IdTag']??'')]=trim(($w['FirstName']??'').' '.($w['LastName']??''))?:'Unbekannt'; }
        return $out;
    }
    private function ancestor(int $id,int $central): bool
    {
        for($n=0;$n<12 && $id>0 && IPS_InstanceExists($id);$n++) {
            $id=(int)(IPS_GetInstance($id)['ConnectionID']??0);
            if ($id===$central) { return true; }
        }
        return false;
    }
    private function field(string $name,string $ident): ?array
    {
        $labels=[ 'status'=>['status'], 'rfid'=>['transaktion id tag','transaction id tag'], 'tx'=>['transaktion id','transaction id'], 'start'=>['transaktion zählerstand start','transaction meter start'], 'end'=>['transaktion zählerstand ende','transaction meter end'], 'transaction'=>['transaktion','transaction'] ];
        if (preg_match('/^(.+?)\s*\((?:Anschluss|Connector)\s*(\d+)\)$/iu',trim($name),$m)) {
            foreach($labels as $field=>$aliases) { foreach($aliases as $alias) { if (strtolower(strtr($m[1],['Ä'=>'ä','Ö'=>'ö','Ü'=>'ü']))===$alias) { return [$field,(int)$m[2]]; } } }
        }
        $i=strtolower(preg_replace('/[^a-zA-Z0-9]/','',$ident));
        $patterns=['status'=>'status','rfid'=>'transactionidtag','tx'=>'transactionid','start'=>'transactionmeterstart','end'=>'transactionmeterend','transaction'=>'transaction'];
        foreach($patterns as $field=>$prefix) {
            if (preg_match('/^'.$prefix.'(?:connector)?(\d+)$/D',$i,$m) || preg_match('/^(?:connector)?(\d+)'.$prefix.'$/D',$i,$m)) { return [$field,(int)$m[1]]; }
        }
        return null;
    }
    private function validatePoint(array $p): void
    {
        foreach(['status'=>3,'rfid'=>3,'tx'=>1,'start'=>1,'end'=>1,'transaction'=>0] as $field=>$type) {
            if (in_array($field,['transaction','tx'],true) && empty($p[$field])) { continue; }
            $id=(int)($p[$field]??0);
            if (!$id || !IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType']!==$type) { throw new RuntimeException('Ladepunkt '.$p['name'].': Variable '.$field.' fehlt oder falscher Typ.'); }
            if (IPS_GetParent($id)!==$p['instance']) { throw new RuntimeException('Variable '.$field.' liegt nicht im gewählten Ladepunkt.'); }
        }
        if ($p['connector']<1 || count(array_unique(array_filter([$p['status'],$p['rfid'],$p['start'],$p['end'],$p['tx']??0,$p['transaction']??0])))!==4+(!empty($p['tx'])?1:0)+(!empty($p['transaction'])?1:0)) { throw new RuntimeException('Ungültige Anschlusszuordnung.'); }
    }
    private function discover(): array
    {
        $central=$this->central(); $map=[]; $notes=[];
        foreach(IPS_GetInstanceList() as $id) {
            if (!$this->ancestor($id,$central)) { continue; }
            $fields=[];
            foreach(IPS_GetChildrenIDs($id) as $v) {
                if (!IPS_VariableExists($v)) { continue; }
                $o=IPS_GetObject($v); $f=$this->field($o['ObjectName'],$o['ObjectIdent']);
                if ($f && $f[1]>0) { if (isset($fields[$f[1]][$f[0]])) { $fields[$f[1]]['ambiguous']=true; } $fields[$f[1]][$f[0]]=$v; }
            }
            if (!$fields && preg_match('/charging point|charge point|ladepunkt/i',(string)(IPS_GetInstance($id)['ModuleInfo']['ModuleName']??''))) { $fields[1]=[]; }
            foreach($fields as $connector=>$p) {
                $p+=['instance'=>$id,'connector'=>$connector,'name'=>IPS_GetName($id).($connector>1?' / '.$connector:''),'tx'=>0,'transaction'=>0];
                try { if (!empty($p['ambiguous'])) { throw new RuntimeException('Mehrdeutige Variablen.'); } $this->validatePoint($p); $map[$id.':'.$connector]=$p; }
                catch(Throwable $e) { $notes[$id.':'.$connector]=$p['name'].': '.$e->getMessage(); $p['incomplete']=true; $map[$id.':'.$connector]=$p; }
            }
        }
        foreach(OABEngine::decode($this->ReadPropertyString('ManualMap')) as $p) {
            if (!is_array($p)) { throw new RuntimeException('Manuelle Zuordnung ist ungültig.'); }
            foreach(['instance','connector','status','rfid','tx','start','end','transaction'] as $f) { $p[$f]=(int)($p[$f]??0); }
            if (!$this->ancestor($p['instance'],$central)) { throw new RuntimeException('Manueller Ladepunkt gehört nicht zur Zentralinstanz.'); }
            $p['name']=trim((string)($p['name']??''))?:IPS_GetName($p['instance']).($p['connector']>1?' / '.$p['connector']:'');
            $this->validatePoint($p); $map[$p['instance'].':'.$p['connector']]=$p; unset($notes[$p['instance'].':'.$p['connector']],$notes[$p['instance'].':none']);
        }
        $seen=[]; foreach($map as $p) { if (!empty($p['incomplete'])) continue; if (isset($seen[$p['status']])) { throw new RuntimeException('Statusvariable mehrfach zugeordnet.'); } $seen[$p['status']]=true; }
        uasort($map,fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
        $this->SetBuffer('DiscoveryNotes',OABEngine::encode(array_values($notes)));
        return $map;
    }
    private function map(): array { return OABEngine::decode($this->GetBuffer('Map')?:'[]'); }
    private function watchIDs(array $p): array
    { return array_values(array_unique(array_filter(array_map(fn($f)=>(int)($p[$f]??0),['status','rfid','tx','start','end','transaction'])))); }
    public function Refresh(): void
    {
        try {
            $new=$this->discover(); $old=$this->map();
            $newIDs=[]; foreach($new as $p) { $newIDs=array_merge($newIDs,$this->watchIDs($p)); }
            foreach($old as $p) { foreach($this->watchIDs($p) as $id) { if (!in_array($id,$newIDs,true)) { $this->UnregisterMessage($id,VM_UPDATE); } } }
            $this->locked(function(array &$s) use($new) {
                if (!isset($s['locations']) && $new) {
                    $s['locations']=[];
                    foreach($new as $key=>$p) {
                        if (!empty($p['incomplete'])) continue;
                        $s['locations'][$key]=['type'=>'company','rfid'=>'','name'=>$p['name']];
                        $s['observed'][$key]=$this->signature($this->snapshot($p));
                    }
                }
            });
            $this->SetBuffer('Map',OABEngine::encode($new));
            foreach(array_unique($newIDs) as $id) { $this->RegisterMessage($id,VM_UPDATE); }
            $this->SetBuffer('LastScan',(string)time()); $this->SetBuffer('Error','');
            $this->SetStatus(count($new)>0?102:104);
            $this->publish();
        } catch(Throwable $e) {
            foreach($this->map() as $p) { foreach($this->watchIDs($p) as $id) { $this->UnregisterMessage($id,VM_UPDATE); } }
            $this->SetBuffer('Map','[]'); $this->SetBuffer('LastScan',(string)time()); $this->SetStatus(104); $this->failure($e); $this->publish();
        }
    }
    private function snapshot(array $p): array
    {
        $v=[];
        foreach(['status','rfid','tx','start','end','transaction'] as $field) {
            $id=$p[$field]??0;
            if ($id && IPS_VariableExists($id)) { $v[$field]=GetValue($id); $meta=IPS_GetVariable($id); $v[$field.'At']=$meta['VariableUpdated']; $v[$field.'Changed']=$meta['VariableChanged']; }
        }
        return $v;
    }
    private function location(array $s,string $key): array
    { return $s['locations'][$key]??['type'=>'unassigned','rfid'=>'','name'=>'']; }
    private function eligible(array $s,string $key,string $tag): bool
    {
        $loc=$this->location($s,$key);
        return $loc['type']==='company' || ($loc['type']==='home' && $this->knownTag($tag) && $tag===$loc['rfid']);
    }
    private function signature(array $v): array
    { return ['tx'=>(int)($v['tx']??0),'startAt'=>(int)($v['startAt']??0),'endAt'=>(int)($v['endAt']??0)]; }
    private function sameStart(array $a,array $b): bool
    { return ($a['tx']===$b['tx'] || ($a['tx']>0 && $b['tx']===0)) && $a['startAt']===$b['startAt']; }
    // The official OCPP charging point publishes a positive transaction ID, then start
    // registers, including the RFID. Only use fresh register events for a home charge.
    private function homeEvent(array &$s,string $key,array $p,int $sender,array $data,int $at): void
    {
        $v=$this->snapshot($p); $tx=(int)($v['tx']??0);
        if (($p['tx']??0)===$sender && (int)($data[0]??0)>0 && $tx===(int)$data[0]) {
            $s['homeEvidence'][$key]=['tx'=>$tx,'start'=>false,'tag'=>false,'end'=>false];
        }
        if (!isset($s['homeEvidence'][$key])) { return; }
        $e=&$s['homeEvidence'][$key];
        if ($tx>0 && $tx===$e['tx'] && !empty($v['transaction'])) {
            if ($sender===$p['start'] && (int)$data[0]===(int)$v['start']) { $e['start']=true; }
            if ($sender===$p['rfid'] && OABEngine::rfid($data[0])===OABEngine::rfid($v['rfid'])) { $e['tag']=true; }
            // Some versions emit the end meter before clearing Transaction. A start reset
            // is never a stop: require an active session and a later end-register event.
            if ($sender===$p['end'] && isset($s['active'][$key]) && (int)$data[0]===(int)$v['end'] && $at>(int)$s['active'][$key]['startzeit'] && $at>(int)($s['active'][$key]['endBaselineAt']??0)) {
                $e['endCandidateAt']=$at;
            }
        }
        if (($sender===($p['transaction']??0) || $sender===($p['tx']??0)) && isset($v['transaction']) && !$v['transaction'] && ($tx===0 || $tx===$e['tx']) && isset($e['endCandidateAt']) && (int)($v['endAt']??0)===(int)$e['endCandidateAt']) {
            $e['end']=true; $e['endAt']=$e['endCandidateAt'];
        }
        if ($sender===$p['end'] && isset($v['transaction']) && !$v['transaction'] && ($tx===0 || $tx===$e['tx']) && (int)$data[0]===(int)$v['end'] && $e['start'] && $e['tag']) {
            $e['end']=true; $e['endAt']=$at;
        }
    }
    private function homeProof(array $s,string $key,array $v): bool
    {
        $e=$s['homeEvidence'][$key]??[];
        return !empty($e['start']) && !empty($e['tag']) && (int)($v['tx']??0)>0 && (int)$v['tx']===(int)($e['tx']??0);
    }
    private function exclude(array &$s,string $key,array $v): void
    {
        // No private tag, meter value, charge ID or charge record is retained.
        $s['excluded'][$key]=$this->signature($v);
        $s['observed'][$key]=$this->signature($v);
        unset($s['pendingStart'][$key],$s['issues'][$key]);
    }
    private function canSetLocation(array $s,string $key,array $p,array $v): bool
    {
        $unassigned=$this->location($s,$key)['type']==='unassigned';
        if (($this->ReadPropertyBoolean('Recording') && !$unassigned) || isset($s['active'][$key]) || isset($s['pendingStart'][$key]) || !empty($v['transaction'])) return false;
        if (($v['status']??'')==='Available') return true;
        return $unassigned && !empty($p['incomplete']) && empty($p['ambiguous']) && in_array($v['status']??'',['','Unknown','Unbekannt'],true) && empty($v['tx']) && empty($v['start']) && empty($v['end']);
    }
    private function setLocation(array &$s,array $p): void
    {
        $key=(string)($p['key']??''); $map=$this->map();
        if (!isset($map[$key])) { throw new RuntimeException('Ladepunkt nicht erkannt.'); }
        $type=(string)($p['type']??'');
        if (!in_array($type,['company','home'],true)) { throw new RuntimeException('Standorttyp ungültig.'); }
        $tag=$type==='home'?OABEngine::rfid($p['rfid']??''):'';
        if ($type==='home') {
            $this->individualConfig($s,$tag);
            if (!$this->knownTag($tag)) { throw new RuntimeException('Firmen-RFID fehlt.'); }
            if (empty($map[$key]['incomplete']) && (empty($map[$key]['tx']) || empty($map[$key]['transaction']))) { throw new RuntimeException('Heimwallbox benötigt Transaktions-ID und Transaktionsstatus für die sichere RFID-Zuordnung.'); }
        }
        $v=$this->snapshot($map[$key]);
        if (!$this->canSetLocation($s,$key,$map[$key],$v)) { throw new RuntimeException('Ladepunkt muss frei sein. Bestehende Zuordnung nur bei ausgeschalteter Erfassung ändern.'); }
        $s['locations'][$key]=['type'=>$type,'rfid'=>$tag,'name'=>$map[$key]['name']];
        $s['observed'][$key]=$this->signature($v);
        unset($s['excluded'][$key],$s['homeEvidence'][$key]);
    }
    private function manualPoint(array $p): string
    {
        $map=$this->map(); $key=(string)($p['point_key']??'');
        if ($key!=='' && isset($map[$key])) { return $key; }
        $matches=array_keys(array_filter($map,fn($point)=>$this->pointAlias($point['name'])===$this->pointAlias((string)($p['wallbox']??''))));
        if (count($matches)!==1) { throw new RuntimeException('Ladepunkt für Nachtrag eindeutig aus der Liste auswählen.'); }
        return $matches[0];
    }
    private function knownTag(string $tag): bool
    { return $tag!=='' && $tag!=='UNBEKANNT' && $tag!=='UNKNOWN'; }
    private function plausible(array $r): bool
    {
        try { $valid=OABEngine::record($r); return $this->knownTag($valid['rfid']) && isset($r['verbrauch']) && is_numeric($r['verbrauch']) && abs((float)$r['verbrauch']-$valid['verbrauch'])<0.0009; }
        catch(Throwable $e) { return false; }
    }
    private function archiveIssue(array &$s,string $key,string $reason): void
    {
        if (!isset($s['issues'][$key])) { return; }
        $i=$s['issues'][$key]; $id=hash('sha256',OABEngine::encode([$key,$i]));
        $s['issueHistory'][$id]=$i+['key'=>$key,'resolution'=>$reason,'resolvedAt'=>time()]; unset($s['issues'][$key]);
    }
    private function issue(array &$s,string $key,string $message): void
    {
        $a=$s['active'][$key]??$s['pendingStart'][$key]??[];
        $meta=['severity'=>str_starts_with($key,'mail:')?'mail':'error','startzeit'=>(int)($a['startzeit']??$a['at']??time()),'rfid'=>(string)($a['rfid']??'')];
        if (($s['issues'][$key]['text']??'')!==$message || !isset($s['issues'][$key]['severity'])) { $s['issues'][$key]=['text'=>$message,'at'=>time()]+$meta; }
    }
    private function observe(array &$s,string $key,array $p,string $status,int $at,bool $recovery): void
    {
        $v=$this->snapshot($p); $at=max(1,min(time(),$at)); $a=$s['active'][$key]??null;
        $charging=in_array($status,['Charging','SuspendedEV','SuspendedEVSE'],true);
        $loc=$this->location($s,$key); $sig=$this->signature($v);
        if ($a===null && $loc['type']==='unassigned') { return; }
        if ($a===null && isset($s['excluded'][$key]) && $this->sameStart($s['excluded'][$key],$sig)) { return; }
        if ($a===null && $charging && $recovery && isset($v['transaction']) && !$v['transaction'] && !isset($s['pendingStart'][$key])) { return; }
        $homeEnd=$a!==null && ($a['location']??'company')==='home' && !empty($s['homeEvidence'][$key]['end']) && (int)$s['homeEvidence'][$key]['tx']===(int)($a['ocpp_tx']??0) && isset($v['transaction']) && !$v['transaction'];
        if ($homeEnd) {
            $s['active'][$key]['stopAt']??=0;
            if (empty($s['active'][$key]['stopAt'])) { $s['active'][$key]['stopAt']=max($a['startzeit'],min(time(),(int)$s['homeEvidence'][$key]['endAt'])); $s['active'][$key]['stopSeen']=time(); }
            $this->finishObserved($s,$key,$p,$v); return;
        }
        if ($a!==null && !empty($a['stopAt'])) { $this->finishObserved($s,$key,$p,$v); return; }
        if ($charging) {
            if (isset($s['pendingStart'][$key]['stopAt'])) { $this->missedStart($s,$key,$p,$v,true); if (isset($s['pendingStart'][$key])) return; }
            if ($a!==null) {
                if (!empty($a['stopAt']) || (!empty($a['ocpp_tx']) && !empty($v['tx']) && $a['ocpp_tx']!=(int)$v['tx'])) { $this->issue($s,$key,$p['name'].': neuer Start bei ungeklärtem Altvorgang. Bitte prüfen und abschließen.'); }
                return;
            }
            // Preserve the first Charging event even if OCPP publishes transaction fields later.
            if ($status!=='Charging' && !isset($s['pendingStart'][$key])) { return; }
            if (!isset($s['pendingStart'][$key])) {
                $s['pendingStart'][$key]=['at'=>$at,'firstSeen'=>time(),'event'=>!$recovery && $status==='Charging','wallbox'=>$p['name'],'rfid'=>'','status'=>$status];
            }
            $pending=&$s['pendingStart'][$key];
            if (!$recovery && $status==='Charging' && $at<=$pending['at']) { $pending['at']=$at; $pending['event']=true; }
            $t=(int)$pending['at'];
            foreach($s['legacyReview']??[] as $review) { if ($review['status']==='open' && $review['kind']==='Aktive Ladung' && is_array($review['raw']) && is_scalar($review['raw']['wallbox']??null) && $this->pointAlias((string)$review['raw']['wallbox'])===$this->pointAlias($p['name'])) { $this->issue($s,$key,$p['name'].': Aktiver Altdaten-Prüffall offen.'); return; } }
            // Never use a stale queued status event with a later session's registers.
            $tag=OABEngine::rfid($v['rfid']??''); $meterAt=(int)($v['startAt']??0); $tagAt=(int)($v['rfidAt']??0);
            $txAt=max((int)($v['txChanged']??0),(int)($v['transactionChanged']??0));
            $live=in_array($v['status']??'',['Charging','SuspendedEV','SuspendedEVSE'],true);
            $hasTag=$loc['type']==='home'?$tag!=='':$this->knownTag($tag);
            $ready=$live && isset($v['start']) && is_numeric($v['start']) && $v['start']>=0 && $hasTag && $meterAt>0 && $tagAt>0 && (!isset($v['transaction']) || $v['transaction']) && (!isset($v['tx']) || (int)$v['tx']>0);
            // Transaction start and RFID must belong to this transaction, not a previous one.
            $anchor=$pending['event']?$t:($txAt>0?min($t,$txAt):$t);
            $ready=$ready && $meterAt >= $anchor-120 && $tagAt >= $anchor-120 && $meterAt <= $t+120 && $tagAt <= $t+120 && ($txAt===0 || $txAt <= $t+120);
            // A previous session with the same OCPP transaction must not be captured again.
            if ($ready) {
                // A new transaction must not reuse registers from the previous completed charge.
                foreach($s['sessions'] as $r) {
                    if (!empty($r['point_key']) ? $r['point_key']!==$key : $r['wallbox']!==$p['name']) { continue; }
                    if ($r['endzeit']>$meterAt || $r['endzeit']>$tagAt || (!empty($v['tx']) && (int)($r['ocpp_tx']??0)===(int)$v['tx'] && $r['endzeit']>=$meterAt)) { $ready=false; break; }
                }
                if (($v['endAt']??0)>$meterAt && ($v['endAt']??0)<$t && $v['end']>0) { $ready=false; }
            }
            if ($ready && $loc['type']==='home') { $ready=$this->homeProof($s,$key,$v); }
            if ($ready && $loc['type']!=='home' && isset($s['excluded'][$key])) {
                $prev=$s['excluded'][$key];
                if ($meterAt<$prev['startAt'] || $tagAt<$prev['startAt'] || ($meterAt===$prev['startAt'] && $tagAt===$prev['startAt'])) { $ready=false; }
            }
            if (!$ready) {
                if (time()-(int)$pending['firstSeen']>=120) { $this->issue($s,$key,$p['name'].': Startdaten nach 120 Sekunden noch nicht eindeutig (RFID/Transaktion/Startzähler).'); }
                return;
            }
            if (!$this->eligible($s,$key,$tag)) { $this->exclude($s,$key,$v); return; }
            $start=$t; $source=$pending['event']?'automatic':'recovered';
            // If no Charging event survived, a coherent transaction start is the best estimate after a pause/restart.
            if (!$pending['event'] && $txAt>0 && abs($meterAt-$txAt)<=120 && $meterAt<$t-120) { $start=min($meterAt,$txAt); }
            if ($loc['type']==='home') { $this->individualConfig($s,$tag); }
            $name=$this->names()[$tag]??'Unbekannt';
            $s['active'][$key]=['aktiv'=>true,'rfid'=>$tag,'name'=>$name,'transaction_id'=>OABEngine::nextID($s,$start),'wallbox'=>$p['name'],'startzeit'=>$start,'start_kwh'=>OABEngine::number((float)$v['start']/1000),'ocpp_tx'=>(int)($v['tx']??0),'point_key'=>$key,'source'=>$source,'stopAt'=>0,'location'=>$loc['type'],'endBaselineAt'=>(int)($v['endAt']??0),'endBaselineValue'=>(int)($v['end']??0)];
            $s['observed'][$key]=$sig; unset($s['excluded'][$key]);
            unset($s['pendingStart'][$key],$s['issues'][$key]);
            // Only a genuinely uncertain month assignment needs a billing review.
            if (date('Y-m',$start)!==date('Y-m',$t)) {
                $id=$s['active'][$key]['transaction_id']; $s['issues']['boundary:'.$id]=['text'=>$p['name'].': Ladestart über Monatsgrenze rekonstruiert; Abrechnungsmonat prüfen.','at'=>time(),'severity'=>'error','startzeit'=>$start,'rfid'=>$tag,'months'=>[date('Y-m',$start),date('Y-m',$t)]];
            }
            $s['last']='Start '.$p['name'].' / '.$s['active'][$key]['transaction_id']; return;
        }
        $ended=$status==='Available' || ($status==='Finishing' && isset($v['transaction']) && !$v['transaction']);
        if ($ended && isset($s['pendingStart'][$key]) && $a===null) {
            // A short or incomplete transaction must never vanish silently.
            $s['pendingStart'][$key]['stopAt']??=$at; $s['pendingStart'][$key]['stopSeen']??=time();
            $this->missedStart($s,$key,$p,$v); return;
        }
        if ($ended && $a!==null) {
            if ($at<$a['startzeit']) { $this->issue($s,$key,$p['name'].': Statuszeit liegt vor Ladestart.'); return; }
            if (empty($a['stopAt'])) { $s['active'][$key]['stopAt']=$at; $s['active'][$key]['stopSeen']=time(); }
            $this->finishObserved($s,$key,$p,$v);
        }
    }
    private function missedStart(array &$s,string $key,array $p,array $v,bool $newStart=false): void
    {
        $pending=$s['pendingStart'][$key]; $id='missed:'.$key.':'.$pending['at'];
        $start=(int)$pending['at']; $stop=(int)($pending['stopAt']??$start);
        $tag=OABEngine::rfid($v['rfid']??''); $sig=$this->signature($v);
        $prev=$s['observed'][$key]??null;
        $fresh=$prev && $sig['startAt']>$prev['startAt'] && $sig['endAt']>$prev['endAt'] && $sig['startAt']>=$start-120 && $sig['startAt']<=$stop+120 && $sig['endAt']>=$start && $sig['endAt']<=$stop+120 && (int)($v['rfidAt']??0)>=$start-120 && (int)($v['rfidAt']??0)<=$stop+120;
        if (!$newStart && $this->location($s,$key)['type']==='company' && $fresh && $this->knownTag($tag) && empty($v['transaction']) && isset($v['start'],$v['end']) && is_numeric($v['start']) && is_numeric($v['end']) && $v['start']>=0 && $v['end']>=$v['start']) {
            $duplicate=false;
            foreach($s['sessions'] as $r) {
                if (($r['point_key']??'')!==$key && ($r['wallbox']??'')!==$p['name']) continue;
                if ((int)$r['endzeit']>=$sig['startAt']) { $duplicate=true; break; }
            }
            if (!$duplicate) {
                $s['active'][$key]=['aktiv'=>true,'rfid'=>$tag,'name'=>$this->names()[$tag]??'Unbekannt','transaction_id'=>OABEngine::nextID($s,$start),'wallbox'=>$p['name'],'startzeit'=>$start,'start_kwh'=>OABEngine::number((float)$v['start']/1000),'ocpp_tx'=>$sig['tx'],'point_key'=>$key,'source'=>'recovered','location'=>'company'];
                unset($s['pendingStart'][$key]); $this->complete($s,$key,(float)$v['end']/1000,max($start,$stop)); return;
            }
        }
        if (!$newStart && time()-(int)($pending['stopSeen']??time())<120) return;
        if ($newStart) { $s['issues'][$id]=['text'=>$p['name'].': Neuer Start vor Klärung der vorherigen Ladung.','at'=>time(),'severity'=>'error','startzeit'=>$start,'rfid'=>'']; unset($s['pendingStart'][$key],$s['issues'][$key]); return; }
        if ($this->location($s,$key)['type']==='home') {
            $tag=OABEngine::rfid($v['rfid']??'');
            $e=$s['homeEvidence'][$key]??[];
            $fresh=!empty($e['start']) && !empty($e['tag']) && ((int)($v['tx']??0)===(int)($e['tx']??0) || ((int)($v['tx']??0)===0 && !empty($e['end']))) && (int)($v['rfidAt']??0)>=(int)$pending['at']-120 && (int)($v['startAt']??0)>=(int)$pending['at']-120;
            if ($tag!=='' && $fresh && !$this->eligible($s,$key,$tag)) { $this->exclude($s,$key,$v); return; }
            $s['issues'][$id]=['text'=>$p['name'].': Heimladung nicht eindeutig zuordenbar; Firmenladung manuell prüfen.','at'=>time(),'severity'=>'error','startzeit'=>$pending['at'],'rfid'=>''];
            unset($s['pendingStart'][$key],$s['issues'][$key]); $s['observed'][$key]=$this->signature($v); return;
        }
        $s['issues'][$id]=['text'=>$p['name'].': Ladung beendet, bevor Startdaten eindeutig waren. Nachtrag prüfen.','at'=>time(),'severity'=>'error','startzeit'=>$pending['at'],'rfid'=>'','snapshot'=>$v,'pending'=>$pending];
        unset($s['pendingStart'][$key],$s['issues'][$key]); $s['observed'][$key]=$this->signature($v);
    }
    private function finishObserved(array &$s,string $key,array $p,array $v): void
    {
        $a=$s['active'][$key];
        if (empty($a['stopAt'])) { return; }
        // End register must have been updated during this session, not inherited from a prior one.
        $home=($a['location']??'company')==='home';
        $endProof=$home && !empty($s['homeEvidence'][$key]['end']) && (int)$s['homeEvidence'][$key]['tx']===(int)($a['ocpp_tx']??0);
        $terminal=$endProof || ($v['status']??'')==='Available' || (($v['status']??'')==='Finishing' && isset($v['transaction']) && !$v['transaction']);
        $freshEnd=!isset($a['endBaselineAt']) || ($v['endAt']??0)>$a['endBaselineAt'] || (($v['endAt']??0)===$a['endBaselineAt'] && (int)($v['end']??0)!==$a['endBaselineValue']);
        if (!$terminal || (!$freshEnd && !$endProof) || ($home && !$endProof) || !isset($v['end']) || ($v['endAt']??0)<$a['startzeit'] || (!empty($v['tx']) && !empty($a['ocpp_tx']) && (int)$v['tx']!==$a['ocpp_tx']) || !empty($v['transaction'])) {
            if (time()-(int)($a['stopSeen']??$a['stopAt'])>=120) { $this->issue($s,$key,$p['name'].': Ende gemeldet, aber Endzähler/Transaktion noch nicht eindeutig.'); } return;
        }
        if (($v['startAt']??0)>$a['stopAt']+2 || (isset($v['start']) && abs((float)$v['start']/1000-$a['start_kwh'])>0.0009)) {
            $this->issue($s,$key,$p['name'].': Startzähler inzwischen geändert. Keine automatische Abrechnung.'); return;
        }
        $end=(float)$v['end']/1000;
        if ($end<$a['start_kwh']) { $this->issue($s,$key,$p['name'].': negativer Verbrauch; manuelle Prüfung notwendig.'); return; }
        $this->complete($s,$key,$end,(int)$a['stopAt']);
    }
    private function complete(array &$s,string $key,float $end,int $at): void
    {
        $a=$s['active'][$key]; $r=OABEngine::record(array_merge($a,['end_kwh'=>$end,'endzeit'=>$at,'point_key'=>$key]));
        if (isset($s['sessions'][$r['transaction_id']])) { throw new RuntimeException('Lade-ID existiert bereits: '.$r['transaction_id']); }
        $s['sessions'][$r['transaction_id']]=$r; unset($s['active'][$key],$s['issues'][$key]);
        if (isset($this->map()[$key])) { $s['observed'][$key]=$this->signature($this->snapshot($this->map()[$key])); }
        unset($s['homeEvidence'][$key]);
        if ($this->plausible($r)) { $this->archiveIssue($s,'recovery:'.$r['transaction_id'],'Ladung vollständig und plausibel abgeschlossen.'); }
        $s['last']='Ende '.$r['wallbox'].' / '.$r['transaction_id'];
    }
    public function Tick(): void
    {
        if (IPS_GetKernelRunlevel()!==KR_READY) { return; }
        try {
            if (time()-(int)$this->GetBuffer('LastScan')>=5) { $this->Refresh(); }
            $map=$this->map();
            $this->locked(function(array &$s) use($map) {
                if ($this->ReadPropertyBoolean('Recording')) {
                    $this->syncLiveLegacy($s,$map);
                    foreach($map as $key=>$p) {
                        if (!empty($p['incomplete']) || $this->legacyManaged($s,$key,$p)) continue;
                        if ($this->location($s,$key)['type']==='home' && (empty($p['tx']) || empty($p['transaction']))) continue;
                        $v=$this->snapshot($p); $status=$v['status']??'';
                        if (!empty($s['active'][$key]['stopAt'])) { $this->finishObserved($s,$key,$p,$v); }
                        if (!empty($s['active'][$key]['stopAt']) && $status==='Charging') { continue; }
                        if (in_array($status,['Charging','Available','Finishing','SuspendedEV','SuspendedEVSE'],true)) {
                            $t=(int)(IPS_GetVariable($p['status'])['VariableChanged']??time());
                            // Imported active data can be older than the current status; never invent a stop time.
                            if ($status==='Available' && isset($s['active'][$key]) && $t<$s['active'][$key]['startzeit']) { $this->issue($s,$key,$p['name'].': Endzeit nicht sicher rekonstruierbar.'); continue; }
                            $this->observe($s,$key,$p,$status,$t,true);
                        }
                        if (in_array($status,['Available','Finishing'],true) && empty($v['transaction']) && !isset($s['active'][$key]) && !isset($s['pendingStart'][$key])) {
                            $sig=$this->signature($v); $prev=$s['observed'][$key]??null;
                            if ($prev && $sig['startAt']>0 && $sig['startAt']>$prev['startAt'] && $sig['endAt']>=$sig['startAt'] && !$this->sameStart($prev,$sig) && $this->location($s,$key)['type']!=='unassigned') {
                                $tag=OABEngine::rfid($v['rfid']??'');
                                if ($this->location($s,$key)['type']==='home' && $tag!=='' && (int)($v['rfidAt']??0)>=$sig['startAt'] && !$this->eligible($s,$key,$tag)) { $this->exclude($s,$key,$v); }
                                else {
                                    // VariableUpdated is a receipt time, not necessarily the actual offline charge time.
                                    $id='offline:'.$key.':'.$sig['tx'].':'.$sig['startAt'];
                                    $s['issues'][$id]=['text'=>$p['name'].': Transaktion ohne beobachteten Start/Ende. Originaldaten prüfen und ggf. manuell nachtragen.','at'=>time(),'severity'=>'error','startzeit'=>0,'rfid'=>$this->eligible($s,$key,$tag)?$tag:''];
                                    $s['observed'][$key]=$sig;
                                }
                            } elseif (!$prev) { $s['observed'][$key]=$sig; }
                        }
                    }
                    foreach($s['active']+$s['pendingStart'] as $key=>$a) { if (!isset($map[$key])) { $this->issue($s,$key,$a['wallbox'].': aktiver Ladepunkt nicht erkannt.'); } }
                }
                $this->schedule($s);
            });
            } catch(Throwable $e) { $this->failure($e); }
        try { $this->budgetSync(); $this->budgetNotify(); $this->processMail(); $this->processAlert(); } catch(Throwable $e) { $this->failure($e); }
        $this->publish();
    }
    private function smtpInstance(): int
    {
        $smtp=$this->ReadPropertyInteger('SMTP');
        if (!$smtp || !IPS_InstanceExists($smtp)) { throw new RuntimeException('SMTP-Instanz auswählen.'); }
        if (!function_exists('SMTP_SendMailAttachmentEx')) { throw new RuntimeException('SMTP_SendMailAttachmentEx nicht verfügbar. SMTP-Instanz prüfen.'); }
        return $smtp;
    }
    private function recipients(array $g): array
    {
        $emails=[];
        if ($g['accounting']??true) {
            $account=trim($this->ReadPropertyString('Accounting'));
            if (!filter_var($account,FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Für diese Gruppe eine gültige Buchhaltungsadresse konfigurieren oder Buchhaltungsversand deaktivieren.'); }
            $emails[strtolower($account)]=$account;
        }
        $customer=trim((string)($g['email']??''));
        if ($customer!=='') {
            if (!filter_var($customer,FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Ungültige Kundenadresse.'); }
            $emails[strtolower($customer)]=$customer;
        }
        return $emails;
    }
    private function sendAttachment(int $smtp,string $email,string $subject,string $body,string $filename,string $csv): void
    {
        $extra=trim($this->ReadPropertyString('MailExtra'));
        $signature=$this->ReadPropertyBoolean('CustomMailSignature')?trim($this->ReadPropertyString('MailSignature')):'';
        $body.=($extra!==''?"\n\n".$extra:'')."\n\n".($signature!==''?$signature:"Mit freundlichen Grüßen\nAutomatische Ladeabrechnung");
        $dir=null; $path=null; $warnings=[];
        // Use the same file path and SMTP function for a test and a real CSV.
        set_error_handler(static function(int $level,string $message) use (&$warnings): bool { $warnings[]=$message; return true; }, E_WARNING|E_USER_WARNING|E_NOTICE|E_USER_NOTICE);
        try {
            $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'oab_'.bin2hex(random_bytes(12));
            if (!mkdir($dir,0700)) { throw new RuntimeException('Temporäres Verzeichnis nicht anlegbar.'); }
            $path=$dir.DIRECTORY_SEPARATOR.basename($filename);
            if (file_put_contents($path,$csv,LOCK_EX)!==strlen($csv)) { throw new RuntimeException('CSV konnte nicht geschrieben werden.'); }
            if (SMTP_SendMailAttachmentEx($smtp,$email,$subject,$body,$path)!==true) { throw new RuntimeException('SMTP_SendMailAttachmentEx meldet FALSE.'); }
        } catch(Throwable $e) {
            throw new RuntimeException($e->getMessage().($warnings?' | '.implode(' | ',array_unique($warnings)):''),0,$e);
        } finally {
            if ($path && is_file($path)) { @unlink($path); } if ($dir && is_dir($dir)) { @rmdir($dir); }
            restore_error_handler();
        }
    }
    public function TestMail(): string
    {
        // Explicit admin-console test only; no real records and no release of the production queue.
        if ($this->ReadPropertyBoolean('MailEnabled') || $this->ReadPropertyBoolean('AutoMail')) { return 'Test abgebrochen: regulären E-Mail-Versand und Monatsversand ausschalten und Änderungen übernehmen.'; }
        $lock='OAB_mail_'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock,0)) { return 'Versand beschäftigt. Bitte erneut testen.'; }
        try {
            $smtp=$this->smtpInstance(); $email=trim($this->ReadPropertyString('TestRecipient'));
            if (!filter_var($email,FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Gültige Test-E-Mail-Adresse eintragen und Änderungen übernehmen.'); }
            $this->sendAttachment($smtp,$email,'OCPP Abrechnung – SMTP-Test','Test der SMTP-Schnittstelle mit CSV-Anhang. Keine Abrechnungsdaten.','ocpp_smtp_test.csv',"Test;Ergebnis\nOCPP;SMTP-Test\n");
            return 'SMTP-Test erfolgreich: Symcon meldet TRUE. Empfänger: '.$email.'; bitte Eingang und CSV-Anhang prüfen.';
        } catch(Throwable $e) { $this->SendDebug('SMTP-Test',$e->getMessage(),0); return 'SMTP-Test fehlgeschlagen: '.$e->getMessage(); }
        finally { IPS_SemaphoreLeave($lock); }
    }
    private function checkPeriod(array $s,string $month,?array $tags=null): void
    {
        [$start,$end]=OABEngine::period($month);
        if ($this->ReadPropertyInteger('LiveLegacy') && (time()-(int)($s['liveLegacyLastSync']??0)>60 || isset($s['issues']['livelegacy:source']))) throw new OABBillingBlocked('Parallelquelle nicht aktuell oder nicht lesbar.');
        if ((int)substr($month,0,4)<$this->firstYear()) { throw new RuntimeException('Archivierter Monat: Versand gesperrt. Jahresarchiv exportieren oder sichtbare Jahre erweitern.'); }
        if ($month>=date('Y-m')) { throw new RuntimeException('Versand nur für abgeschlossene Kalendermonate.'); }
        foreach($this->map() as $key=>$p) {
            $loc=$this->location($s,$key);
            if ($loc['type']==='unassigned') { throw new OABBillingBlocked('Neuen Ladepunkt zuerst als Firma oder Heimwallbox zuordnen.'); }
            if ($loc['type']==='home') {
                try { $this->individualConfig($s,$loc['rfid']); }
                catch(Throwable) { throw new OABBillingBlocked('Firmen-RFID einer Heimwallbox fehlt oder ist nicht eindeutig. Standortzuordnung prüfen.'); }
            }
        }
        $applies=fn($tag)=>$tags===null || !$this->knownTag((string)$tag) || in_array((string)$tag,$tags,true);
        foreach($this->openLegacyReviews($s,$month) as $review) {
            $raw=$review['raw']??null; $tag=in_array($review['kind'],['Ladung','Aktive Ladung'],true)&&is_array($raw)&&is_scalar($raw['rfid']??null)?OABEngine::rfid($raw['rfid']):'';
            if ($applies($tag)) { throw new OABBillingBlocked('Offene Altdaten-Prüffälle für diese Abrechnung. Diagnose prüfen.'); }
        }
        foreach(array_merge(array_values($s['active']+$s['pendingStart']),$this->ReadPropertyInteger('LiveLegacy')?($s['liveLegacyActive']??[]):[]) as $a) {
            $t=(int)($a['startzeit']??$a['at']??0);
            if ($t>=$start && $t<$end && $applies($a['rfid']??'')) { throw new OABBillingBlocked('Offene Ladevorgänge im Abrechnungsmonat.'); }
        }
        foreach($s['issues'] as $key=>$issue) {
            if (str_starts_with((string)$key,'mail:') || in_array($issue['severity']??'',['info','warning'],true)) { continue; }
            $r=str_starts_with((string)$key,'recovery:')?($s['sessions'][substr((string)$key,9)]??null):($s['active'][$key]??$s['pendingStart'][$key]??null);
            if (str_starts_with((string)$key,'recovery:') && $r && $this->plausible($r)) { continue; }
            $t=(int)($r['startzeit']??$r['at']??$issue['startzeit']??$issue['at']??0);
            if ((in_array($month,$issue['months']??[],true) || !$t || ($t>=$start && $t<$end)) && $applies($r['rfid']??$issue['rfid']??'')) { throw new OABBillingBlocked('Offene abrechnungsrelevante Prüfhinweise für diese Abrechnung.'); }
        }
        foreach(OABEngine::records($s,$month) as $r) { if ($applies($r['rfid']??'') && !$this->plausible($r)) { throw new OABBillingBlocked('Unplausibler oder nicht zugeordneter Ladevorgang: '.$r['transaction_id']); } }
        foreach(OABEngine::overlaps($s['groups']) as $tag=>$groups) { if ($applies($tag)) { throw new OABBillingBlocked('RFID ist mehreren Exportgruppen zugeordnet. Bitte korrigieren.'); } }
    }
    private function individualConfig(array $s,string $tag): array
    {
        $tag=OABEngine::rfid($tag); $matches=[];
        foreach($this->whitelist($this->central()) as $w) { if (OABEngine::rfid($w['IdTag']??'')===$tag) { $matches[]=$w; } }
        if (count($matches)!==1 || $tag==='') { throw new RuntimeException('RFID in der Whitelist nicht eindeutig vorhanden.'); }
        $policy=$s['individual'][$tag]??[];
        return ['rfids'=>[$tag],'email'=>($policy['customer']??true)?trim((string)($matches[0]['EMail']??'')):'','accounting'=>(bool)($policy['accounting']??false),'send'=>(bool)($policy['send']??false),'from'=>(string)($policy['from']??''),'label'=>'RFID '.$tag];
    }
    private function grouped(array $s,string $tag): bool
    { foreach($s['groups'] as $g) { if (in_array($tag,$g['rfids'],true)) { return true; } } return false; }
    private function jobConfig(array $s,array $job): array
    {
        if (($job['kind']??'group')==='home') {
            return ['rfids'=>null,'accounting'=>true,'email'=>'','send'=>true];
        }
        if (($job['kind']??'group')==='individual') { return $this->individualConfig($s,(string)$job['tag']); }
        return $s['groups'][$job['group']]??throw new RuntimeException('Exportgruppe fehlt.');
    }
    private function legacyMixed(array $job): bool
    {
        return !isset($job['format']) && str_contains(explode("\n",$job['csv']??'',2)[0],'Erstattungsfaehige Heimladung kWh');
    }
    private function jobRows(array $s,array $job): array
    {
        $kind=$job['kind']??'group';
        if ($kind==='home') { return OABEngine::homeRecords(OABEngine::records($s,$job['month'])); }
        $rows=$kind==='individual'?OABEngine::tagRecords($s,$job['month'],$job['tag']):OABEngine::records($s,$job['month'],$job['group']);
        // Only historical mixed v0.9 jobs use the old export format; do not rewrite them.
        return ($job['format']??'')==='combined' || $this->legacyMixed($job)?$rows:OABEngine::companyRecords($rows);
    }
    private function jobCsv(array $s,array $job): string
    {
        $rows=$this->jobRows($s,$job);
        return ($job['kind']??'group')==='home'?OABEngine::homeCsv($job['month'],$rows):OABEngine::csv($job['group'],$rows,($job['format']??'')==='combined'?true:null);
    }
    private function recipientConflict(array $s,string $key,array $job,string $addr): bool
    {
        foreach($s['jobs'] as $otherKey=>$other) {
            if ($otherKey===$key || $other['month']!==$job['month'] || !array_intersect($other['ids']??[], $job['ids']??[])) { continue; }
            // A historic mixed export must not be automatically paid a second time.
            if (($other['kind']??'group')==='home' || ($job['kind']??'group')==='home') { return true; }
            // Group/group overlaps remain prohibited, even with different recipients.
            if (($other['kind']??'group')==='group' && ($job['kind']??'group')==='group') { return true; }
            if (isset($other['recipients'][strtolower($addr)])) { return true; }
        }
        return false;
    }
    private function enqueue(array &$s,string $month,string $group,bool $automatic=false,string $kind='group'): void
    {
        $smtp=$this->smtpInstance();
        if (!in_array($kind,['group','individual'],true)) { throw new RuntimeException('Ungültige Abrechnungsart.'); }
        $tag=$kind==='individual'?OABEngine::rfid($group):'';
        $label=$kind==='home'?'Heimladeabrechnung':($kind==='individual'?'RFID '.$tag:$group);
        $key=hash('sha256',$kind==='group'?$month."\n".$group:($kind==='home'?"home\n".$month:"individual\n".$month."\n".$tag));
        $existing=$s['jobs'][$key]??null;
        if ($existing && $this->legacyMixed($existing)) { throw new RuntimeException('Historischer kombinierter Export: vor weiterer Abrechnung manuell prüfen; kein neuer Versand.'); }
        $job=$existing??['month'=>$month,'group'=>$label,'kind'=>$kind,'tag'=>$tag,'format'=>'combined'];
        $g=$this->jobConfig($s,$job);
        $this->checkPeriod($s,$month,$g['rfids']);
        if ($automatic && $kind==='individual' && ($this->grouped($s,$tag)||!$g['send']||$month<$g['from'])) { return; }
        $targets=$this->recipients($g);
        if (!$targets) { throw new RuntimeException('Für diese Abrechnung ist kein E-Mail-Empfänger eingestellt.'); }
        $rows=$this->jobRows($s,$job);
        if (!$rows) { throw new RuntimeException('Keine Ladevorgänge für diese Abrechnung im Monat.'); }
        // Existing group keys must stay unchanged across upgrades.
        $csv=$this->jobCsv($s,$job); $job['ids']=array_column($rows,'transaction_id');
        if ($existing) {
            if ($existing['csv']!==$csv) { throw new RuntimeException('Abrechnung wurde bereits erstellt; geänderte Daten nur als manuellen Korrektur-CSV exportieren.'); }
            if ($automatic) { return; }
            if ($existing['smtp']!==$smtp) { throw new RuntimeException('SMTP-Instanz des Originalauftrags geändert. Originalauftrag prüfen.'); }
        }
        $recipients=[]; $conflicts=[];
        foreach($targets as $addr=>$email) {
            if (isset($existing['recipients'][$addr])) { continue; }
            if ($this->recipientConflict($s,$key,$job,$addr)) { $conflicts[]=$email; continue; }
            $recipients[$addr]=['email'=>$email,'status'=>'pending','at'=>0,'error'=>''];
            if ($existing) { $recipients[$addr]['manualRetry']=true; }
        }
        if ($conflicts) {
            // Never silently send a partial set of requested recipients.
            throw new RuntimeException('Überschneidung mit vorhandener Abrechnung: '.implode(', ',$conflicts).'. Empfängerwahl prüfen; keine neue E-Mail eingeplant.');
        }
        if ($existing) { $s['jobs'][$key]['recipients'] += $recipients; return; }
        if (!$recipients) { return; }
        $s['jobs'][$key]=$job+['smtp'=>$smtp,'recipients'=>$recipients,'csv'=>$csv,'filename'=>$kind==='home'?'heimladeabrechnung_'.$month.'.csv':OABEngine::filename($month,$label),'count'=>count($rows),'created'=>time(),'automatic'=>$automatic,'mailPolicy'=>2];
    }
    private function autoConfigError(): string
    {
        $configured=trim($this->ReadPropertyString('AutoFrom'));
        if ($configured==='') { return ''; }
        try { OABEngine::period($configured); return ''; }
        catch(Throwable) { return 'Erster Abrechnungsmonat in der Instanzkonfiguration ungültig. Format JJJJ-MM (z. B. 2026-11) oder Feld leer lassen.'; }
    }
    private function schedule(array &$s): void
    {
        if (!$this->ReadPropertyBoolean('MailEnabled') || !$this->ReadPropertyBoolean('AutoMail') || !$this->ReadPropertyBoolean('Recording')) { return; }
        // Invalid mail settings must not roll back charge recording in the same transaction.
        if ($this->autoConfigError()!=='') { return; }
        $configured=trim($this->ReadPropertyString('AutoFrom'));
        if ($configured!=='') { $s['autoFrom']=$configured; }
        if (!$s['autoFrom']) { $s['autoFrom']=date('Y-m'); }
        try { OABEngine::period($s['autoFrom']); }
        catch(Throwable) { $this->issue($s,'mail:config','Gespeicherter erster Abrechnungsmonat ungültig. Bitte gültigen Monat konfigurieren.'); return; }
        unset($s['issues']['mail:config']);
        $month=max($s['autoFrom'],(string)($s['autoFloor']??''),sprintf('%04d-01',$this->firstYear()));
        for($i=0;$i<120 && $month<date('Y-m');$i++) {
            $due=OABEngine::due($month,$this->ReadPropertyInteger('Day'),$this->ReadPropertyInteger('Hour'),$this->ReadPropertyInteger('Minute'));
            if (time()<$due) { break; }
            if (!isset($s['periods'][$month])) {
                try {
                    if (!$this->map() || OABEngine::decode($this->GetBuffer('DiscoveryNotes')?:'[]')) { throw new RuntimeException('Ladepunkterkennung unvollständig; Diagnose prüfen.'); }
                    $this->smtpInstance();
                    $errors=[]; $unassigned=[]; $tags=array_merge([], ...array_column($s['groups'],'rfids'));
                    foreach(OABEngine::records($s,$month) as $r) { if (!in_array($r['rfid'],$tags,true)) { $unassigned[$r['rfid']]=true; } }
                    foreach($s['groups'] as $group=>$g) {
                        if (!$g['send']) { continue; }
                        try { $this->checkPeriod($s,$month,$g['rfids']); if (OABEngine::records($s,$month,(string)$group)) { $this->enqueue($s,$month,(string)$group,true); } } catch(Throwable $e) { $errors[]=$group.': '.$e->getMessage(); }
                    }
                    foreach($s['individual'] as $tag=>$policy) { if (!empty($policy['send']) && !$this->grouped($s,(string)$tag) && $month>=($policy['from']??'')) { $unassigned[$tag]=true; } }
                    foreach(array_keys($unassigned) as $tag) {
                        if (!isset($s['individual'][$tag])) { $errors[]='RFID '.$tag.' ohne Gruppe oder Einzelversand-Einstellung.'; continue; }
                        if (empty($s['individual'][$tag]['send']) || $month<($s['individual'][$tag]['from']??'')) { continue; }
                        try { $this->checkPeriod($s,$month,[(string)$tag]); if (OABEngine::tagRecords($s,$month,(string)$tag)) { $this->enqueue($s,$month,(string)$tag,true,'individual'); } } catch(Throwable $e) { $errors[]=$tag.': '.$e->getMessage(); }
                    }
                    if (!$s['groups'] && !$s['individual']) { try { $this->checkPeriod($s,$month,[]); } catch(OABBillingBlocked $e) { $errors[]=$e->getMessage(); } }
                    if ($errors) { $this->issue($s,'mail:'.$month,'Monatsversand '.$month.': '.implode(' | ',$errors)); }
                    else { $s['periods'][$month]=['at'=>time()]; unset($s['issues']['mail:'.$month]); }
                } catch(Throwable $e) { $this->issue($s,'mail:'.$month,'Monatsversand '.$month.': '.$e->getMessage()); }
            }
            if (isset($s['periods'][$month])) {
                foreach($s['jobs'] as $jkey=>$j) {
                    if ($j['month']!==$month || ($j['format']??'')!=='combined') continue;
                    if ($this->jobCsv($s,$j)!==$j['csv']) $this->issue($s,'mail:late:'.$jkey,'Abrechnung '.$month.' / '.$j['group'].': Daten nach Monatsabschluss geändert. Korrektur mit Buchhaltung abstimmen.');
                    else unset($s['issues']['mail:late:'.$jkey]);
                }
            }
            $month=date('Y-m',strtotime($month.'-01 +1 month'));
        }
    }
    private function processMail(): void
    {
        // The persisted sending reservation makes interrupted SMTP calls ambiguous, never automatically retried.
        if (!$this->ReadPropertyBoolean('MailEnabled')) { return; }
        $mailLock='OAB_mail_'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($mailLock,0)) { return; }
        try {
            $reservation=$this->locked(function(array &$s) {
                foreach($s['jobs'] as $key=>&$job) {
                    foreach($job['recipients'] as $addr=>&$r) {
                        if ($r['status']==='sending') { $r['status']='uncertain'; $r['error']='Versand unterbrochen; vor Wiederholung Postausgang prüfen.'; }
                    }
                    unset($r);
                }
                unset($job);
                foreach($s['jobs'] as $key=>&$job) {
                    foreach($job['recipients'] as $addr=>&$r) {
                        if ($r['status']==='pending' && (int)substr($job['month'],0,4)<$this->firstYear()) { $r['status']='paused'; $r['error']='Archivierter Monat; kein automatischer Altversand.'; continue; }
                        if (!empty($job['automatic']) && (!$this->ReadPropertyBoolean('AutoMail') || !$this->ReadPropertyBoolean('Recording') || $this->autoConfigError()!=='') && empty($r['manualRetry'])) { continue; }
                        if ($r['status']!=='pending') { continue; }
                        try {
                            if ($this->legacyMixed($job)) { throw new RuntimeException('Historischer kombinierter Export: nicht erneut versenden; manuell prüfen.'); }
                            $smtp=$this->smtpInstance(); $g=$this->jobConfig($s,$job); $this->checkPeriod($s,$job['month'],$g['rfids']);
                            if (!empty($job['automatic']) && empty($r['manualRetry']) && (!$g['send'] || (($job['kind']??'group')==='individual' && ($this->grouped($s,$job['tag']) || $job['month']<$g['from'])))) { throw new RuntimeException('Automatik für diese Abrechnung deaktiviert oder RFID einer Gruppe zugeordnet.'); }
                            $targets=$this->recipients($g);
                            if ($job['smtp']!==$smtp || !isset($targets[strtolower($addr)])) { throw new RuntimeException('SMTP oder Empfänger inzwischen geändert. Auftrag prüfen.'); }
                            if ($this->jobCsv($s,$job)!==$job['csv']) { throw new RuntimeException('Gespeicherter CSV stimmt nicht mehr mit den Abrechnungsdaten überein.'); }
                            if ($this->recipientConflict($s,$key,$job,$addr)) { throw new RuntimeException('Überschneidung mit anderer Abrechnung.'); }
                        } catch(OABBillingBlocked $e) { $r['error']=$e->getMessage(); $this->issue($s,'mail:'.$key,$e->getMessage()); continue; }
                        catch(Throwable $e) { $r['status']='paused'; $r['error']=$e->getMessage(); $this->issue($s,'mail:'.$key,$e->getMessage()); continue; }
                        unset($s['issues']['mail:'.$key]);
                        $r['status']='sending'; $r['at']=time(); $r['error']=''; unset($r['manualRetry']);
                        return [$key,$addr,$job,$r['email']];
                    }
                    unset($r);
                }
                unset($job); return null;
            });
            if (!$reservation) { return; }
            [$key,$addr,$job,$email]=$reservation; $error=''; $result=false;
            try {
                if (!$this->ReadPropertyBoolean('MailEnabled')) { throw new RuntimeException('Versandfreigabe inzwischen deaktiviert.'); }
                $body="Guten Tag,\n\nanbei erhalten Sie die monatliche Ladeabrechnung für ".$job['month']." / ".$job['group'].".";
                if (($job['format']??'')==='combined') {
                    $f=fopen('php://temp','w+'); fwrite($f,$job['csv']); rewind($f); $header=fgetcsv($f,0,';','"','');
                    $cols=array_flip($header); $company=0; $home=0; $nc=0; $nh=0; $names=[];
                    while (($r=fgetcsv($f,0,';','"',''))!==false) {
                        $wh=(int)round((float)str_replace(',','.',$r[$cols['Verbrauch kWh']])*1000);
                        $names[$r[$cols['Name']]]=true;
                        if ($r[$cols['Ladeort']]==='Zuhause') {$home+=$wh; $nh++;} else {$company+=$wh; $nc++;}
                    } fclose($f);
                    $fmt=fn($v)=>number_format($v/1000,3,',','.');
                    if (($job['kind']??'group')==='individual') $body.="\nMitarbeiter: ".implode(', ',array_keys($names))."\nRFID: ".$job['tag'];
                    $body.="\n\nLadevorgänge: ".($nc+$nh);
                    if ($nh>0) $body.="\nFirma: ".$nc." Ladevorgänge / ".$fmt($company)." kWh\nZuhause: ".$nh." Ladevorgänge / ".$fmt($home)." kWh";
                    $body.="\nGesamtverbrauch: ".$fmt($company+$home)." kWh";
                }
                $body.="\n\nDie detaillierte Aufstellung befindet sich im CSV-Anhang.";
                $this->sendAttachment($job['smtp'],$email,'Ladeabrechnung '.$job['month'].' – '.$job['group'],$body,$job['filename'],$job['csv']);
                $result=true;
            } catch(Throwable $e) { $error=$e->getMessage().' | Vor erneutem Versand Zustellung prüfen.'; }
            $this->locked(function(array &$s) use($key,$addr,$result,$error) { $r=&$s['jobs'][$key]['recipients'][$addr]; $r['status']=$result?'sent':'error'; $r['at']=time(); $r['error']=$error; });
        } finally { IPS_SemaphoreLeave($mailLock); }
    }
    private function processAlert(): void
    {
        $email=trim($this->ReadPropertyString('AlertRecipient'));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || !$this->ReadPropertyBoolean('MailEnabled') || !$this->ReadPropertyBoolean('AutoMail')) { return; }
        $lock='OAB_mail_'.$this->InstanceID; if (!IPS_SemaphoreEnter($lock,0)) { return; }
        try {
            $smtp=$this->smtpInstance();
            $report=$this->locked(function(array &$s) {
                $lines=[]; $config=$this->autoConfigError(); if ($config!=='') { $lines[]=$config; }
                foreach($s['issues'] as $key=>$i) { if (str_starts_with((string)$key,'mail:')) { $lines[]=$i['text']; } }
                foreach($s['jobs'] as $j) { if (empty($j['automatic'])) { continue; } foreach($j['recipients'] as $r) { if (in_array($r['status'],['error','uncertain','paused'],true)) { $lines[]=$j['month'].' / '.$j['group'].': '.$r['status'].' – '.$r['error']; } } }
                if (!$lines || ($s['alerts']['day']??'')===date('Y-m-d')) { return ''; }
                $s['alerts']=['day'=>date('Y-m-d'),'at'=>time(),'status'=>'attempt']; return implode("\n",array_unique($lines));
            });
            if ($report==='') { return; }
            $status='sent';
            try { $this->sendAttachment($smtp,$email,'Veiser-OCPP-Abrechnung – Versandprüfung',"Automatische Abrechnung benötigt Aufmerksamkeit. Details in der Diagnose.\n\n".$report,'ocpp_hinweis.txt',$report); }
            catch(Throwable $e) { $status='error'; $this->SendDebug('Abrechnungswarnung',$e->getMessage(),0); }
            $this->locked(function(array &$s) use($status) { $s['alerts']['status']=$status; });
        } finally { IPS_SemaphoreLeave($lock); }
    }
    private function legacyManaged(array $s,string $key,array $p): bool
    {
        return $this->ReadPropertyInteger('LiveLegacy')>0 && $this->location($s,$key)['type']==='company' && in_array($this->pointAlias($p['name']),array_map(fn($x)=>$this->pointAlias($x),explode(',',$this->ReadPropertyString('LiveLegacyPoints'))),true);
    }
    private function syncLiveLegacy(array &$s,array $map): void
    {
        $source=$this->ReadPropertyInteger('LiveLegacy'); if (!$source) return;
        try {
            $from=OABEngine::timestamp($this->ReadPropertyString('LiveLegacyFrom'));
            $activeSource=$this->ReadPropertyInteger('LiveLegacyActive'); if (!$activeSource) throw new RuntimeException('Aktivquelle fehlt');
            $activeRows=$this->legacy($activeSource); $s['liveLegacyActive']=[];
            foreach($activeRows as $a) { if (!is_array($a)) throw new RuntimeException('Ungueltige Aktivquelle'); if (!empty($a['aktiv'])) { $this->validateLegacyFields($a,true); $s['liveLegacyActive'][]=$a; } }
            $rows=$this->legacy($source); if (!array_is_list($rows)) throw new RuntimeException('Quelle muss eine Liste abgeschlossener Ladungen sein.');
            $points=[]; foreach($map as $key=>$p) if ($this->legacyManaged($s,$key,$p)) $points[$this->pointAlias($p['name'])][]=$key;
            foreach($rows as $i=>$raw) {
                $issue='livelegacy:'.hash('sha256',OABEngine::encode([$i,$raw]));
                try {
                    if (!is_array($raw)) throw new RuntimeException('Ungueltiger Datensatz');
                    if (OABEngine::timestamp($raw['endzeit']??0)<$from) continue;
                    $this->validateLegacyFields($raw,false);
                    $alias=$this->pointAlias((string)$raw['wallbox']);
                    if (!isset($points[$alias])) continue;
                    if (count($points[$alias])!==1) throw new RuntimeException('Ladepunkt nicht eindeutig');
                    $key=$points[$alias][0]; $tag=OABEngine::rfid($raw['rfid']);
                    $r=OABEngine::record(array_merge($raw,['source'=>'legacy','location'=>'company','point_key'=>$key]),$this->names()[$tag]??'Unbekannt');
                    if (!$this->plausible($r) || !isset($raw['verbrauch']) || abs(OABEngine::number($raw['verbrauch'])-$r['verbrauch'])>0.0009) throw new RuntimeException('RFID oder Verbrauch nicht plausibel');
                    $matches=[];
                    foreach($s['sessions'] as $id=>$other) {
                        if ($this->pointAlias($other['wallbox'])!==$alias) continue;
                        if ($other['startzeit']>$r['endzeit'] || $other['endzeit']<$r['startzeit']) continue;
                        if ($other['rfid']===$tag && abs($other['startzeit']-$r['startzeit'])<=120 && abs($other['endzeit']-$r['endzeit'])<=120 && abs($other['start_kwh']-$r['start_kwh'])<0.0009 && abs($other['end_kwh']-$r['end_kwh'])<0.0009) $matches[]=$id;
                        else if ($other['startzeit']<$r['endzeit'] && $other['endzeit']>$r['startzeit']) throw new RuntimeException('Ueberlappender vorhandener Ladevorgang');
                    }
                    if (count($matches)>1) throw new RuntimeException('Mehrere vorhandene Ladungen passen');
                    if (!$matches) {
                        $original=$r['transaction_id']; $id=$original;
                        if (isset($s['sessions'][$id]) || in_array($id,array_column($s['active'],'transaction_id'),true)) $id='ALT-'.date('my',$r['startzeit']).'-'.substr(hash('sha256',OABEngine::encode([$alias,$tag,$r['startzeit'],$r['start_kwh']])),0,24);
                        if (isset($s['sessions'][$id])) throw new RuntimeException('Import-ID-Konflikt');
                        $r['transaction_id']=$id; $r['legacy_id']=$original; OABEngine::reserveID($s,$original); $s['sessions'][$id]=$r;
                    } else $id=$matches[0];
                    $a=$s['active'][$key]??null;
                    if ($a && $a['rfid']===$tag && abs($a['startzeit']-$r['startzeit'])<=120 && abs($a['start_kwh']-$r['start_kwh'])<0.0009) unset($s['active'][$key]);
                    $pending=$s['pendingStart'][$key]??null;
                    if ($pending && abs($pending['at']-$r['startzeit'])<=120) unset($s['pendingStart'][$key]);
                    foreach($s['issues'] as $ik=>$v) {
                        if (!str_starts_with((string)($v['text']??''),$map[$key]['name'].':')) continue;
                        if (!empty($v['rfid']) && $v['rfid']!==$tag) continue;
                        $t=(int)($v['startzeit']??0); $at=(int)($v['at']??0);
                        if (($t>0 && abs($t-$r['startzeit'])<=120) || (!$t && abs($at-$r['endzeit'])<=120)) $this->archiveIssue($s,(string)$ik,'Originaldatensatz aus Parallelsystem: '.$id);
                    }
                    $this->archiveIssue($s,$issue,'Originaldatensatz uebernommen: '.$id);
                } catch(Throwable $e) { $s['issues'][$issue]=['text'=>'Parallelimport: '.$e->getMessage(),'at'=>time(),'severity'=>'error','startzeit'=>is_array($raw)?(int)($raw['startzeit']??0):0,'rfid'=>'']; }
            }
            $s['liveLegacyLastSync']=time();
            $this->archiveIssue($s,'livelegacy:source','Parallelquelle wieder lesbar.');
        } catch(Throwable $e) { $s['issues']['livelegacy:source']=['text'=>'Parallelquelle: '.$e->getMessage(),'at'=>time(),'severity'=>'error','startzeit'=>0,'rfid'=>'']; }
    }
    private function legacy(int $id): array
    {
        if (!$id) { return []; }
        if (!IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType']!==3) { throw new RuntimeException('Importquelle ist keine String-Variable: '.$id); }
        return OABEngine::decode((string)GetValue($id));
    }
    private function pointAlias(string $name): string
    {
        $name=preg_replace('/MASTER$/i','',strtoupper(trim($name)));
        return preg_replace('/LP0+(\d+)/','LP$1',$name);
    }
    // A billing ID is not proof that two legacy records describe the same charge.
    // Index by original ID and physical start (wallbox/time); compare RFID and meter too.
    private function legacyIdentity(array $r): array
    {
        $original=trim((string)($r['legacy_id']??$r['transaction_id']??''));
        $start=OABEngine::timestamp($r['startzeit']??0);
        $wall=$this->pointAlias((string)($r['wallbox']??''));
        if ($wall==='') { throw new RuntimeException('Wallbox fehlt bei alter Lade-ID.'); }
        return [$original,$wall,OABEngine::rfid($r['rfid']??'')?:'UNBEKANNT',$start,OABEngine::number($r['start_kwh']??null)];
    }
    private function legacySlot(array $identity): string
    {
        return OABEngine::encode([$identity[0],$identity[1],$identity[3]]);
    }
    private function indexLegacy(array &$occupied,array &$slots,array $r): void
    {
        $id=(string)$r['transaction_id']; $identity=$this->legacyIdentity($r);
        $occupied[$id]=$identity;
        $slots[$this->legacySlot($identity)][$id]=true;
    }
    private function legacyID(array $r,array $occupied,array $slots): array
    {
        $identity=$this->legacyIdentity($r); $original=$identity[0];
        $slot=$this->legacySlot($identity); $matches=array_keys($slots[$slot]??[]);
        if (count($matches)>1) { throw new RuntimeException('Mehrdeutige alte Lade-ID: '.$original.' / '.$identity[1].' / '.date('d.m.Y H:i:s',$identity[3])); }
        if ($matches) {
            $id=(string)$matches[0];
            if ($occupied[$id]!==$identity) { throw new RuntimeException('Lade-ID-Konflikt beim Import: '.$original.' / '.$identity[1].' / '.date('d.m.Y H:i:s',$identity[3]).' (RFID oder Startzähler widersprüchlich)'); }
            return [$id,$id!==$original];
        }
        if ($original!=='' && !ctype_digit($original) && !isset($occupied[$original])) { return [$original,false]; }
        // Keep the v0.2 hash format for compatibility with previously imported data.
        $id='ALT-'.date('my',$identity[3]).'-'.substr(hash('sha256',OABEngine::encode($identity)),0,24);
        if (isset($occupied[$id])) { throw new RuntimeException('Import-ID-Kollision: '.$id); }
        return [$id,true];
    }
    private function reviewMonth(mixed $raw,string $kind): string
    {
        if (!in_array($kind,['Ladung','Aktive Ladung'],true) || !is_array($raw) || !is_scalar($raw['startzeit']??null)) { return ''; }
        try { return date('Y-m',OABEngine::timestamp($raw['startzeit']??0)); } catch(Throwable $e) { return ''; }
    }
    private function quarantine(array &$s,array &$counts,array &$messages,string $kind,string $key,mixed $raw,Throwable $e): void
    {
        $original=is_array($raw)&&is_scalar($raw['transaction_id']??null)?(string)$raw['transaction_id']:'';
        $label=$kind.' '.$key.($original!==''?' / ID '.$original:'');
        $hash=hash('sha256',OABEngine::encode([$kind,in_array($kind,['Ladung','Aktive Ladung'],true)?'':$key,$raw]));
        if (!isset($s['legacyReview'][$hash])) {
            $s['legacyReview'][$hash]=['kind'=>$kind,'label'=>$label,'raw'=>$raw,'reason'=>$e->getMessage(),'month'=>$this->reviewMonth($raw,$kind),'at'=>time(),'status'=>'open','resolution'=>''];
            $counts['Neue Prüffälle']++;
        } else { $counts['Bekannte Prüffälle']++; }
        $messages[]=$label.': '.$e->getMessage();
        if ($original!=='') { OABEngine::reserveID($s,$original); }
    }
    private function openLegacyReviews(array $s,string $month): array
    {
        return array_filter($s['legacyReview']??[],fn($r)=>$r['status']==='open' && ($r['month']===''||$r['month']===$month));
    }
    private function validateLegacyFields(array $r,bool $active): void
    {
        foreach(['transaction_id','rfid','wallbox','startzeit','start_kwh','endzeit','end_kwh','verbrauch','name','legacy_id','source'] as $field) {
            if (array_key_exists($field,$r) && $r[$field]!==null && !is_scalar($r[$field])) { throw new RuntimeException('Ungültiger Feldtyp: '.$field); }
        }
        foreach(['wallbox','startzeit','start_kwh','rfid'] as $field) { if (!isset($r[$field]) || $r[$field]==='') { throw new RuntimeException('Pflichtfeld fehlt: '.$field); } }
        if (trim((string)$r['rfid'])==='' || trim((string)$r['wallbox'])==='') { throw new RuntimeException('RFID oder Wallbox fehlt.'); }
        if (!$active) { foreach(['endzeit','end_kwh'] as $field) { if (!isset($r[$field]) || $r[$field]==='') { throw new RuntimeException('Pflichtfeld fehlt: '.$field); } } }
    }
    public function ImportLegacy(bool $commit): string
    {
        try {
            if ($this->ReadPropertyBoolean('Recording') || $this->ReadPropertyBoolean('AutoMail') || $this->ReadPropertyBoolean('MailEnabled')) { throw new RuntimeException('Erfassung und beide Versandfreigaben für Import deaktivieren.'); }
            foreach($this->state()['locations']??[] as $loc) { if ($loc['type']==='home') { throw new RuntimeException('Altdatenimport nur vor Einrichtung von Heimwallboxen; neue Heimladungen über den geprüften Nachtrag erfassen.'); } }
            $names=$this->names(); $map=$this->map();
            $result=$this->locked(function(array &$s) use($commit,$names,$map) {
                $n=$s; $counts=['Ladungen'=>0,'Aktive Ladungen'=>0,'Gruppen'=>0,'Zähler'=>0,'Bereits vorhanden'=>0,'Alte numerische/fehlende IDs ersetzt'=>0,'Mehrfach vergebene Lade-IDs ersetzt'=>0,'Neue Prüffälle'=>0,'Bekannte Prüffälle'=>0];
                $messages=[]; $sources=[]; $sourceErrors=[];
                foreach(['OldSessions','OldGroups','OldCounters','OldActive'] as $property) {
                    try { $sources[$property]=$this->legacy($this->ReadPropertyInteger($property)); }
                    catch(Throwable $e) { $sourceErrors[]=$property.': '.$e->getMessage(); }
                }
                if ($sourceErrors) { throw new RuntimeException("Importquellen nicht lesbar:\n".implode("\n",$sourceErrors)); }
                $occupied=[]; $slots=[]; $physical=[];
                foreach($n['sessions'] as $existing) {
                    $this->indexLegacy($occupied,$slots,$existing);
                    $physical[OABEngine::encode([$this->pointAlias($existing['wallbox']),$existing['startzeit']])][]=$existing['transaction_id'];
                }
                foreach($n['active'] as $existing) {
                    $this->indexLegacy($occupied,$slots,$existing);
                }
                foreach($sources['OldSessions'] as $rowKey=>$raw) {
                    try {
                    $r=$raw;
                    if (!is_array($r)) { throw new RuntimeException('Ungültiger Ladungsdatensatz.'); }
                    $this->validateLegacyFields($r,false);
                    $r['rfid']=$r['rfid']??'';
                    [$id,$replaced]=$this->legacyID($r,$occupied,$slots);
                    $original=$this->legacyIdentity($r)[0]; OABEngine::reserveID($n,$original);
                    if ($replaced) { $r['legacy_id']=$original; $r['transaction_id']=$id; }
                    $r=OABEngine::record($r,$names[OABEngine::rfid($r['rfid']??'')]??'Unbekannt');
                    if (isset($raw['verbrauch']) && abs(OABEngine::number($raw['verbrauch'])-$r['verbrauch'])>0.0009) { throw new RuntimeException('Gespeicherter Verbrauch weicht von Zählerdifferenz ab: '.$original); }
                    $physicalKey=OABEngine::encode([$this->pointAlias($r['wallbox']),$r['startzeit']]);
                    $sameStart=$physical[$physicalKey]??[];
                    if ($sameStart && !in_array($id,$sameStart,true)) {
                        $duplicate=false;
                        foreach($sameStart as $otherID) { $other=$n['sessions'][$otherID]; if ($other['rfid']===$r['rfid'] && $other['endzeit']===$r['endzeit'] && (float)$other['start_kwh']===(float)$r['start_kwh'] && (float)$other['end_kwh']===(float)$r['end_kwh']) { $duplicate=true; break; } }
                        if ($duplicate) { $counts['Bereits vorhanden']++; continue; }
                        throw new RuntimeException('Gleicher Ladepunkt und Start mit abweichenden Daten/IDs: '.$original);
                    }
                    foreach($n['active'] as $existingActive) { if ($existingActive['transaction_id']===$id) { throw new RuntimeException('Lade-ID bereits als aktiver Vorgang vorhanden: '.$id); } }
                    if (isset($n['sessions'][$id])) {
                        $existing=$n['sessions'][$id];
                        foreach(['rfid','transaction_id','wallbox','startzeit','endzeit','start_kwh','end_kwh','verbrauch'] as $f) { if (in_array($f,['start_kwh','end_kwh','verbrauch'],true) ? (float)$existing[$f] !== (float)$r[$f] : ($f==='wallbox' ? $this->pointAlias($existing[$f])!==$this->pointAlias($r[$f]) : $existing[$f] !== $r[$f])) { throw new RuntimeException('Lade-ID-Konflikt beim Import: '.$original.' / '.$r['wallbox'].' / '.date('d.m.Y H:i:s',$r['startzeit']).' (abweichende Enddaten oder Datensatz)'); } }
                        $counts['Bereits vorhanden']++; continue;
                    }
                    $n['sessions'][$id]=$r; $physical[$physicalKey][]=$id; $this->indexLegacy($occupied,$slots,$r); OABEngine::reserveID($n,$id); $counts['Ladungen']++;
                    if ($replaced) { $counts[($original===''||ctype_digit($original))?'Alte numerische/fehlende IDs ersetzt':'Mehrfach vergebene Lade-IDs ersetzt']++; }
                    } catch(Throwable $e) { $this->quarantine($n,$counts,$messages,'Ladung',(string)$rowKey,$raw,$e); }
                }
                foreach($sources['OldGroups'] as $group=>$raw) {
                    try { $g=$raw;
                    if (!trim((string)$group)||!is_array($g)) { throw new RuntimeException('Ungültige Exportgruppe.'); }
                    if (!array_is_list($g)) { foreach(['email','send'] as $field) { if (isset($g[$field])&&!is_scalar($g[$field])) { throw new RuntimeException('Ungültiges Gruppenfeld: '.$field); } } }
                    $tags=array_is_list($g)?$g:($g['rfids']??null);
                    if (!is_array($tags)) { throw new RuntimeException('RFID-Liste fehlt oder ist ungültig.'); }
                    if (!array_is_list($g) && isset($g['send']) && filter_var($g['send'],FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE)===null) { throw new RuntimeException('Ungültige Versand-Einstellung.'); }
                    foreach($tags as $tag) { if (!is_scalar($tag)) { throw new RuntimeException('Ungültiger RFID-Eintrag.'); } }
                    $g=OABEngine::normalizeGroup($g);
                    if (isset($n['groups'][$group]) && !isset($raw['accounting'])) { $g['accounting']=$n['groups'][$group]['accounting']??true; }
                    if (isset($n['groups'][$group]) && OABEngine::normalizeGroup($n['groups'][$group])!==$g) { throw new RuntimeException('Gruppenkonflikt: '.$group); }
                    if (!isset($n['groups'][$group])) { $n['groups'][$group]=$g; $counts['Gruppen']++; foreach($g['rfids'] as $tag) { if (isset($n['individual'][$tag])) { $n['individual'][$tag]['send']=false; } } }
                    } catch(Throwable $e) { $this->quarantine($n,$counts,$messages,'Gruppe',(string)$group,$raw,$e); }
                }
                foreach($sources['OldCounters'] as $month=>$counter) {
                    try {
                    if (!preg_match('/^(0[1-9]|1[0-2])\d{2}$/D',(string)$month)||!is_numeric($counter)||(int)$counter<0||(float)$counter>999999999||(int)$counter!=(float)$counter) { throw new RuntimeException('Ungültiger Monatszähler: '.$month); }
                    $n['counters'][$month]=max((int)($n['counters'][$month]??0),(int)$counter); $counts['Zähler']++;
                    } catch(Throwable $e) { $this->quarantine($n,$counts,$messages,'Zähler',(string)$month,$counter,$e); }
                }
                foreach($sources['OldActive'] as $legacyKey=>$raw) {
                    try { $a=$raw;
                    if (!is_array($a)) { throw new RuntimeException('Ungültiger aktiver Datensatz.'); }
                    if (!array_key_exists('aktiv',$a)||!is_scalar($a['aktiv'])) { throw new RuntimeException('Aktiv-Kennzeichen fehlt oder ungültig.'); }
                    $isActive=filter_var($a['aktiv'],FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
                    if ($isActive===null) { throw new RuntimeException('Aktiv-Kennzeichen ungültig.'); }
                    if (!$isActive) { continue; }
                    $this->validateLegacyFields($a,true);
                    $matches=array_keys(array_filter($map,fn($p)=>$this->pointAlias($p['name'])===$this->pointAlias((string)($a['wallbox']??''))));
                    if (count($matches)!==1) { throw new RuntimeException('Aktive Ladung '.$legacyKey.' nicht eindeutig zuordenbar: '.$a['wallbox']); }
                    $key=$matches[0]; $tag=OABEngine::rfid($a['rfid']??'')?:'UNBEKANNT';
                    [$id,$replaced]=$this->legacyID($a,$occupied,$slots);
                    $original=$this->legacyIdentity($a)[0]; OABEngine::reserveID($n,$original);
                    if (isset($n['sessions'][$id]) || isset($physical[OABEngine::encode([$this->pointAlias((string)$a['wallbox']),OABEngine::timestamp($a['startzeit'])])])) { throw new RuntimeException('Aktiver Start bereits als abgeschlossener Ladevorgang vorhanden: '.$id); }
                    if (isset($n['active'][$key])) { if ($n['active'][$key]['transaction_id']!==$id || $n['active'][$key]['rfid']!==$tag || $n['active'][$key]['startzeit']!==OABEngine::timestamp($a['startzeit']??0) || (float)$n['active'][$key]['start_kwh']!==OABEngine::number($a['start_kwh']??null)) { throw new RuntimeException('Aktiver Ladepunkt bereits belegt: '.$key); } continue; }
                    foreach($n['active'] as $existing) { if ($existing['transaction_id']===$id) { throw new RuntimeException('Doppelte aktive Lade-ID: '.$id); } }
                    $n['active'][$key]=['aktiv'=>true,'rfid'=>$tag,'name'=>$names[$tag]??'Unbekannt','transaction_id'=>$id,'wallbox'=>(string)$a['wallbox'],'startzeit'=>OABEngine::timestamp($a['startzeit']??0),'start_kwh'=>OABEngine::number($a['start_kwh']??null),'ocpp_tx'=>0,'source'=>'legacy','stopAt'=>0];
                    if ($replaced) { $n['active'][$key]['legacy_id']=$original; }
                    $this->indexLegacy($occupied,$slots,$n['active'][$key]); OABEngine::reserveID($n,$id); $counts['Aktive Ladungen']++;
                    if ($replaced) { $counts[($original===''||ctype_digit($original))?'Alte numerische/fehlende IDs ersetzt':'Mehrfach vergebene Lade-IDs ersetzt']++; }
                    } catch(Throwable $e) { $this->quarantine($n,$counts,$messages,'Aktive Ladung',(string)$legacyKey,$raw,$e); }
                }
                foreach($n['active'] as $a) { if (isset($n['sessions'][$a['transaction_id']])) { throw new RuntimeException('Aktive und abgeschlossene Lade-ID überschneiden sich.'); } }
                $over=OABEngine::overlaps($n['groups']);
                $open=count(array_filter($n['legacyReview'],fn($r)=>$r['status']==='open'));
                if ($commit) { $n['last']='Altdaten importiert'; $s=$n; }
                return ($commit?'Import erfolgreich':'Prüfung erfolgreich – keine Änderungen')."\n".implode("\n",array_map(fn($k,$v)=>$k.': '.$v,array_keys($counts),$counts))."\nOffene Import-Prüffälle: ".$open.($messages?"\nNicht abrechenbare Datensätze (erste 20 von ".count($messages)."):\n".implode("\n",array_slice($messages,0,20)): '').($open?"\n".($commit?'Originaldaten der Prüffälle unter Diagnose gespeichert.':'Bei Übernahme werden alle Prüffälle separat gespeichert.')." Versand betroffener Monate gesperrt.":'').($over?"\nWARNUNG: RFID mehrfach zugeordnet: ".implode(', ',array_keys($over)):'');
            },$commit);
            if ($commit) { $this->publish(); } return $result;
        } catch(Throwable $e) { return 'Import abgebrochen (keine Änderungen): '.$e->getMessage(); }
    }
    public function Diagnostics(): string
    {
        $lines=['Symcon '.IPS_GetKernelVersion()];
        try { $lines[]='Zentralinstanz: '.$this->central(); } catch(Throwable $e) { $lines[]=$e->getMessage(); }
        foreach($this->map() as $key=>$p) {
            $lines[]=$key.' '.$p['name'].' / '.$this->location($this->state(),$key)['type'];
            foreach(['status','rfid','tx','start','end','transaction'] as $field) { $id=$p[$field]??0; if ($id && IPS_VariableExists($id)) { $lines[]='  '.$field.': '.$id.' / '.IPS_GetObject($id)['ObjectIdent']; } }
        }
        foreach(OABEngine::decode($this->GetBuffer('DiscoveryNotes')?:'[]') as $n) { $lines[]=$n; }
        foreach($this->state()['legacyReview'] as $r) { $lines[]='Import ['.$r['status'].'] '.$r['label'].': '.$r['reason']; }
        foreach($this->state()['issues'] as $i) { $lines[]='Diagnose: '.$i['text']; }
        $lines[]='Erledigte Hinweise: '.count($this->state()['issueHistory']);
        $alert=$this->state()['alerts']; if ($alert) { $lines[]='Admin-Hinweis: '.($alert['day']??'').' / '.($alert['status']??''); }
        if ($this->GetBuffer('Error')) { $lines[]=$this->GetBuffer('Error'); }
        return implode("\n",$lines);
    }
    private function editWhitelist(array $p,bool $delete): void
    {
        $central=$this->central(); $tag=OABEngine::rfid($p['rfid']??'');
        if ($tag===''||strlen($tag)>64) { throw new RuntimeException('Ungültige RFID.'); }
        $lock='OAB_whitelist_'.$central;
        if (!IPS_SemaphoreEnter($lock,5000)) { throw new RuntimeException('Whitelist beschäftigt.'); }
        try {
            $list=$this->rawWhitelist($central); $index=null;
            if (!empty($this->state()['budgets'][$tag]['held'])) throw new RuntimeException('Budgetgesperrter Chip: Stammdaten erst nach Freigabe bearbeiten.');
            foreach($list as $i=>$w) { if (OABEngine::rfid($w['IdTag']??'')===$tag) { $index=$i; break; } }
            if ($delete) {
                if ($index===null) { throw new RuntimeException('RFID nicht gefunden.'); }
                foreach($this->state()['locations']??[] as $loc) { if ($loc['type']==='home' && $loc['rfid']===$tag) { throw new RuntimeException('RFID ist einer Heimwallbox zugeordnet. Standortzuordnung zuerst ändern.'); } }
                unset($list[$index]);
            } else {
                $first=trim((string)($p['first']??'')); $last=trim((string)($p['last']??'')); $email=trim((string)($p['email']??''));
                if ($first===''&&$last==='') { throw new RuntimeException('Name fehlt.'); }
                if ($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Ungültige E-Mail.'); }
                $w=$index===null?[]:$list[$index];
                $w=array_merge($w,['IdTag'=>$tag,'FirstName'=>$first,'LastName'=>$last,'EMail'=>$email,'Information'=>(string)($p['info']??'')]);
                if ($index===null) { $list[]=$w; } else { $list[$index]=$w; }
            }
            IPS_SetProperty($central,'ValidIdTagList',OABEngine::encode(array_values($list)));
            IPS_ApplyChanges($central);
        } finally { IPS_SemaphoreLeave($lock); }
    }
    public function RequestAction(string $Ident,mixed $Value): void
    {
        try {
            if ($Ident==='Refresh') { $this->Refresh(); return; }
            if ($Ident==='GetData') { $this->publish(true); return; }
            if (!$this->ReadPropertyBoolean('Management')) { throw new RuntimeException('Bearbeitung in der Instanzkonfiguration freigeben.'); }
            $p=OABEngine::decode((string)$Value);
            if ($Ident==='ExportArchive') {
                $token=(string)($p['token']??''); if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$token)) { throw new RuntimeException('Ungültige Exportanfrage.'); }
                $year=(int)($p['year']??0); $archive=$this->ExportArchive($year);
                $this->UpdateVisualizationValue(OABEngine::encode(['archiveExport'=>['token'=>$token,'year'=>$year,'json'=>$archive]])); $this->SetBuffer('ViewHash',''); return;
            }
            if ($Ident==='SaveRFID'||$Ident==='DeleteRFID') {
                $this->editWhitelist($p,$Ident==='DeleteRFID');
                if ($Ident==='DeleteRFID') { $this->locked(function(array &$s) use($p) { unset($s['individual'][OABEngine::rfid($p['rfid']??'')]); }); }
            } else {
                $this->locked(function(array &$s) use($Ident,$p) {
                    switch($Ident) {
                        case 'DisableBudget':
                            $tag=OABEngine::rfid($p['rfid']??'');
                            if (!isset($s['budgets'][$tag])) break;
                            $this->budgetCalculate($s);
                            $s['budgets'][$tag]['disabled']=true;
                            $s['budgets'][$tag]['due']=false;
                            unset($s['budgets'][$tag]['fault']);
                            break;
                        case 'SaveBudget':
                            $tag=OABEngine::rfid($p['rfid']??''); if (!$this->knownTag($tag)) throw new RuntimeException('RFID fehlt.');
                            $limit=(float)($p['limit']??0); $unit=$p['unit']??''; $price=(float)($p['price']??0);
                            if (!is_finite($limit)||$limit<=0||!in_array($unit,['kWh','EUR'],true)||($unit==='EUR'&&(!is_finite($price)||$price<=0))) throw new RuntimeException('Budget oder Preis ungültig.');
                            $b=$s['budgets'][$tag]??['since'=>time(),'unit'=>$unit,'prices'=>[],'central'=>$this->central(),'limit'=>0];
                            if ($b['unit']!==$unit || $limit<$b['limit']) throw new RuntimeException('Bestehendes Budget nur erhöhen; Einheit bleibt erhalten.');
                            unset($b['disabled']); $b['limit']=$limit; $b['prices'][]=['at'=>time(),'price'=>$price]; $s['budgets'][$tag]=$b; $this->budgetCalculate($s); break;
                        case 'SaveLocation':
                            $this->setLocation($s,$p); break;
                        case 'SaveIndividual':
                            $tag=OABEngine::rfid($p['rfid']??''); $g=$this->individualConfig($s,$tag);
                            $send=filter_var($p['send']??false,FILTER_VALIDATE_BOOLEAN); $customer=filter_var($p['customer']??true,FILTER_VALIDATE_BOOLEAN); $accounting=filter_var($p['accounting']??false,FILTER_VALIDATE_BOOLEAN);
                            if ($send && $this->grouped($s,$tag)) { throw new RuntimeException('RFID gehört zu einer Exportgruppe. Automatischer Einzelversand nicht möglich.'); }
                            if ($send) {
                                // Validate the live whitelist address, not the old policy's customer switch.
                                $temp=$s; $temp['individual'][$tag]=['customer'=>$customer,'accounting'=>$accounting];
                                if (!$this->recipients($this->individualConfig($temp,$tag))) { throw new RuntimeException('Für die Automatik mindestens einen gültigen Empfänger einstellen.'); }
                            }
                            $from=$send && !empty($s['individual'][$tag]['send'])?($s['individual'][$tag]['from']??date('Y-m')):date('Y-m');
                            $s['individual'][$tag]=['send'=>$send,'customer'=>$customer,'accounting'=>$accounting,'from'=>$from]; break;
                        case 'SaveGroup':
                            $name=trim((string)($p['name']??'')); if ($name===''||strlen($name)>120) { throw new RuntimeException('Gruppenname fehlt oder zu lang.'); }
                            $p['accounting'] ??= $s['groups'][$name]['accounting']??true;
                            $g=OABEngine::normalizeGroup($p); $s['groups'][$name]=$g;
                            foreach($g['rfids'] as $tag) { if (isset($s['individual'][$tag])) { $s['individual'][$tag]['send']=false; } }
                            $over=OABEngine::overlaps($s['groups']);
                            foreach($over as $tag=>$members) { if (in_array($name,$members,true)) { throw new RuntimeException('RFID '.$tag.' ist bereits einer weiteren Gruppe zugeordnet.'); } }
                            break;
                        case 'DeleteGroup':
                            $name=(string)($p['name']??''); if (!isset($s['groups'][$name])) { throw new RuntimeException('Gruppe nicht gefunden.'); }
                            unset($s['groups'][$name]); break;
                        case 'ManualSession':
                            $t=OABEngine::timestamp($p['startzeit']??0); $tag=OABEngine::rfid($p['rfid']??'');
                            if ($tag==='') { throw new RuntimeException('RFID fehlt.'); }
                            $key=$this->manualPoint($p); $loc=$this->location($s,$key);
                            if (!$this->eligible($s,$key,$tag)) { throw new RuntimeException('RFID für diesen Ladepunkt nicht abrechnungsberechtigt.'); }
                            if ($loc['type']==='home') { $this->individualConfig($s,$tag); }
                            // A true repeated submission must not create a second charge.
                            $r=OABEngine::record(array_merge($p,['transaction_id'=>'TEMP','source'=>'manual','point_key'=>$key,'wallbox'=>$this->map()[$key]['name'],'location'=>$loc['type']]),$this->names()[$tag]??'Unbekannt');
                            foreach($s['sessions'] as $row) { if ($row['rfid']===$r['rfid'] && $row['wallbox']===$r['wallbox'] && $row['startzeit']===$r['startzeit'] && $row['endzeit']===$r['endzeit'] && $row['start_kwh']==$r['start_kwh'] && $row['end_kwh']==$r['end_kwh']) { throw new RuntimeException('Identischer Ladevorgang bereits vorhanden.'); } }
                            $r['transaction_id']=OABEngine::nextID($s,$t); $s['sessions'][$r['transaction_id']]=$r; break;
                        case 'ResolveActive':
                            $key=(string)($p['key']??''); if (!isset($s['active'][$key])) { throw new RuntimeException('Aktiver Vorgang nicht gefunden.'); }
                            if (isset($this->map()[$key])) {
                                $v=$this->snapshot($this->map()[$key]);
                                if (!in_array($v['status']??'',['Available','Finishing'],true) || !empty($v['transaction'])) { throw new RuntimeException('Manueller Abschluss erst nach Transaktionsende bei freiem bzw. Finishing-Ladepunkt.'); }
                            }
                            $s['active'][$key]['source']='manual-completion'; $this->complete($s,$key,OABEngine::number($p['end_kwh']??null),OABEngine::timestamp($p['endzeit']??0)); break;
                        case 'SendMonth':
                            if (!$this->ReadPropertyBoolean('MailEnabled')) { throw new RuntimeException('E-Mail-Versand ist gesperrt (Testbetrieb).'); }
                            $kind=(string)($p['kind']??'group'); $this->enqueue($s,(string)($p['month']??''),(string)($kind==='individual'?($p['tag']??''):($p['group']??'')),false,$kind); break;
                        case 'CancelMail':
                            $key=(string)($p['key']??''); $addr=(string)($p['addr']??'');
                            if (!in_array($s['jobs'][$key]['recipients'][$addr]['status']??'', ['pending','paused'],true)) { throw new RuntimeException('Nur wartende oder pausierte Aufträge können storniert werden.'); }
                            $r=&$s['jobs'][$key]['recipients'][$addr]; $r['status']='canceled'; $r['error']='Manuell storniert'; $r['at']=time(); unset($r['manualRetry']); break;
                        case 'RetryMail':
                            if (!$this->ReadPropertyBoolean('MailEnabled')) { throw new RuntimeException('E-Mail-Versand muss freigegeben sein.'); }
                            $key=(string)($p['key']??''); $addr=(string)($p['addr']??'');
                            if (!in_array($s['jobs'][$key]['recipients'][$addr]['status']??'', ['error','uncertain','paused','canceled'],true)) { throw new RuntimeException('Versand kann nicht freigegeben werden.'); }
                            $job=$s['jobs'][$key]; if ($this->legacyMixed($job)) { throw new RuntimeException('Historischer kombinierter Export: nicht erneut versenden; manuell prüfen.'); } $this->checkPeriod($s,$job['month'],$this->jobConfig($s,$job)['rfids']);
                            if ($this->jobCsv($s,$job)!==$job['csv']) { throw new RuntimeException('Original-CSV stimmt nicht mehr mit den aktuellen Daten überein. Korrektur-CSV separat exportieren.'); }
                            $smtp=$this->smtpInstance(); $targets=$this->recipients($this->jobConfig($s,$job));
                            if ($this->recipientConflict($s,$key,$job,$addr)) { throw new RuntimeException('Überschneidung mit anderer Abrechnung.'); }
                            if ($job['smtp']!==$smtp || !isset($targets[strtolower($addr)])) { throw new RuntimeException('SMTP oder Empfänger inzwischen geändert. Originalauftrag nicht freigeben.'); }
                            $s['jobs'][$key]['recipients'][$addr]['status']='pending'; $s['jobs'][$key]['recipients'][$addr]['error']=''; $s['jobs'][$key]['recipients'][$addr]['manualRetry']=true; break;
                        case 'ResolveLegacyReview':
                            $key=(string)($p['key']??''); $reason=trim((string)($p['reason']??''));
                            if (($s['legacyReview'][$key]['status']??'')!=='open' || $reason==='' || strlen($reason)>2000) { throw new RuntimeException('Offenen Prüffall und Begründung angeben (max. 2000 Zeichen).'); }
                            $s['legacyReview'][$key]['status']='resolved'; $s['legacyReview'][$key]['resolution']=$reason; $s['legacyReview'][$key]['resolvedAt']=time(); break;
                        case 'DismissIssue':
                            $key=(string)($p['key']??''); $i=$s['issues'][$key]??null;
                            if (!$i) { break; }
                            if (isset($s['active'][$key]) || isset($s['pendingStart'][$key])) { throw new RuntimeException('Aktiven Ladevorgang zuerst klären; Quittierung behebt keine Messdaten.'); }
                            $reason=trim((string)($p['reason']??''));
                            if (!str_starts_with($key,'mail:') && !in_array($i['severity']??'',['info','warning'],true) && $reason==='') { throw new RuntimeException('Sachliche Klärung / Nachtrag-ID dokumentieren.'); }
                            $this->archiveIssue($s,$key,$reason?:'Hinweis quittiert'); break;
                        case 'DismissInfo':
                            foreach($s['issues'] as $key=>$i) { if (in_array($i['severity']??'',['info','warning'],true)) { $this->archiveIssue($s,(string)$key,'Sammelquittierung nicht blockierender Hinweise'); } } break;
                        default: throw new RuntimeException('Unbekannte Aktion.');
                    }
                });
            }
            if (in_array($Ident,['SaveBudget','DisableBudget'],true)) {
                $this->budgetSync();
                $b=$this->state()['budgets'][OABEngine::rfid($p['rfid']??'')]??[];
                if ($Ident==='DisableBudget' && !empty($b['held'])) throw new RuntimeException('Budget deaktiviert, zentrale Freigabe nicht bestätigt: '.($b['fault']??'Bitte erneut versuchen.'));
            }
            $this->SetBuffer('Notice',match($Ident){'SendMonth'=>'Versandauftrag erfasst. Noch keine Versandbestätigung.','RetryMail'=>'Empfängerauftrag freigegeben. Noch keine Versandbestätigung.','CancelMail'=>'Empfängerauftrag storniert.',default=>'Gespeichert / Aktion übernommen.'}); $this->SetBuffer('Error',''); $this->publish(true);
        } catch(Throwable $e) { $this->SetBuffer('Notice','Fehler: '.$e->getMessage()); $this->failure($e); $this->publish(true); }
    }
    private function view(): array
    {
        $s=$this->state(); $points=[]; $white=[]; $err=$this->GetBuffer('Error');
        try { $white=$this->whitelist($this->central()); } catch(Throwable $e) { $err=$e->getMessage(); }
        foreach($this->map() as $key=>$p) { $v=$this->snapshot($p); $points[]=['key'=>$key,'name'=>$p['name'],'connector'=>$p['connector'],'status'=>$v['status']??'Unbekannt','canSetLocation'=>$this->canSetLocation($s,$key,$p,$v),'rfid'=>$this->eligible($s,$key,OABEngine::rfid($v['rfid']??''))?($v['rfid']??''):'','location'=>$this->location($s,$key)['type'],'homeRfid'=>$this->location($s,$key)['rfid']]; }
        $archive=OABEngine::archiveSummary($s,$this->firstYear()); $jobs=[];
        foreach($s['jobs'] as $key=>$j) { if ((int)substr($j['month'],0,4)<$this->firstYear()) { continue; } $jobs[]=['key'=>$key,'kind'=>$j['kind']??'group','tag'=>$j['tag']??'','ids'=>$j['ids']??[],'month'=>$j['month'],'group'=>$j['group'],'recipients'=>array_values($j['recipients']),'filename'=>$j['filename'],'csv'=>$j['csv'],'count'=>$j['count'],'automatic'=>(bool)($j['automatic']??false),'format'=>$j['format']??'legacy']; }
        $active=[]; foreach($s['active'] as $key=>$a) { $active[]=array_merge($a,['key'=>$key]); }
        $issues=[]; foreach($s['issues'] as $key=>$issue) {
            $related=str_starts_with((string)$key,'recovery:')?($s['sessions'][substr((string)$key,9)]??[]):($s['active'][$key]??$s['pendingStart'][$key]??[]);
            $issues[]=array_merge(['severity'=>str_starts_with((string)$key,'mail:')?'mail':'error','startzeit'=>$related['startzeit']??$related['at']??$issue['at'],'rfid'=>$related['rfid']??''],$issue,['key'=>$key,'active'=>isset($s['active'][$key])||isset($s['pendingStart'][$key])]);
        }
        $review=[]; foreach($s['legacyReview'] as $key=>$item) { $review[]=array_merge($item,['key'=>$key]); }
        $groups=[]; foreach($s['groups'] as $name=>$g) { $groups[]=array_merge(['accounting'=>true],$g,['name'=>(string)$name]); }
        $rows=array_values(array_filter($s['sessions'],fn($r)=>(int)date('Y',$r['startzeit']) >= $this->firstYear())); usort($rows,fn($a,$b)=>$b['startzeit']<=>$a['startzeit']);
        return ['budgets'=>$s['budgets'],'budgetMonths'=>$s['budgetMonths'],'budgetMail'=>$s['budgetMail'],'firstYear'=>$this->firstYear(),'archive'=>$archive,'individual'=>$s['individual'],'points'=>$points,'whitelist'=>array_values($white),'groups'=>$groups,'sessions'=>$rows,'active'=>$active,'jobs'=>$jobs,'issues'=>$issues,'pendingStart'=>array_values($s['pendingStart']),'issueHistoryCount'=>count($s['issueHistory']),'legacyReview'=>$review,'last'=>$s['last'],'notice'=>$this->GetBuffer('Notice'),'error'=>$err,'notes'=>OABEngine::decode($this->GetBuffer('DiscoveryNotes')?:'[]'),'recording'=>$this->ReadPropertyBoolean('Recording'),'management'=>$this->ReadPropertyBoolean('Management'),'autoMail'=>$this->ReadPropertyBoolean('AutoMail'),'mailEnabled'=>$this->ReadPropertyBoolean('MailEnabled'),'mailConfigError'=>$this->autoConfigError(),'accounting'=>$this->ReadPropertyString('Accounting'),'day'=>$this->ReadPropertyInteger('Day'),'hour'=>$this->ReadPropertyInteger('Hour'),'minute'=>$this->ReadPropertyInteger('Minute'),'autoFrom'=>$s['autoFrom'],'month'=>date('Y-m'),'previous'=>OABEngine::previous(),'timezone'=>date_default_timezone_get()];
    }
    private function publish(bool $force=false): void
    {
        try {
            $v=OABEngine::encode($this->view()); $hash=hash('sha256',$v);
            if ($force||$hash!==$this->GetBuffer('ViewHash')) { $this->UpdateVisualizationValue($v); $this->SetBuffer('ViewHash',$hash); }
        } catch(Throwable $e) { $this->failure($e); }
    }
    public function GetVisualizationTile(): string
    {
        try { $initial=json_encode($this->view(),JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); }
        catch(Throwable $e) { $initial=json_encode(['error'=>$e->getMessage()],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); }
        return str_replace('/*INITIAL*/null',$initial,file_get_contents(__DIR__.'/module.html'));
    }
}
