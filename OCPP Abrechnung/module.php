<?php
require_once __DIR__.'/engine.php';

class OCPPAbrechnung extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('Central',0);
        $this->RegisterPropertyInteger('SMTP',0);
        $this->RegisterPropertyBoolean('Recording',false);
        $this->RegisterPropertyBoolean('Management',false);
        $this->RegisterPropertyBoolean('AutoMail',false);
        $this->RegisterPropertyString('AutoFrom','');
        $this->RegisterPropertyString('Accounting','');
        $this->RegisterPropertyInteger('Day',3);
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
        $this->SetTimerInterval('Tick',5000);
    }
    public function MessageSink(int $TimeStamp,int $SenderID,int $Message,array $Data): void
    {
        if ($Message===IPS_KERNELSTARTED) { $this->Refresh(); return; }
        if ($Message!==VM_UPDATE || !($Data[1]??false)) { return; }
        try {
            $map=$this->map();
            foreach($map as $key=>$p) {
                if ($p['status']!==$SenderID) { continue; }
                if ($this->ReadPropertyBoolean('Recording')) {
                    $this->locked(function(array &$s) use($key,$p,$Data,$TimeStamp) { $this->observe($s,$key,$p,(string)$Data[0],$TimeStamp,false); });
                }
                $this->publish(); return;
            }
        } catch(Throwable $e) { $this->failure($e); }
    }
    private function state(): array
    {
        $s=OABEngine::decode($this->ReadAttributeString('Data'));
        if (($s['schema']??0)!==1) { throw new RuntimeException('Unbekanntes Datenformat; keine Daten überschrieben.'); }
        return $s;
    }
    private function locked(callable $fn): mixed
    {
        $lock='OAB_'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock,10000)) { throw new RuntimeException('Abrechnung beschäftigt.'); }
        try {
            $s=$this->state(); $old=OABEngine::encode($s); $ret=$fn($s); $new=OABEngine::encode($s);
            if ($old!==$new) { $this->WriteAttributeString('Data',$new); }
            return $ret;
        } finally { IPS_SemaphoreLeave($lock); }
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
    private function whitelist(int $central): array
    {
        if (!IPS_InstanceExists($central)) { throw new RuntimeException('OCPP-Zentralinstanz fehlt.'); }
        $c=OABEngine::decode(IPS_GetConfiguration($central));
        if (!isset($c['ValidIdTagList']) || !is_string($c['ValidIdTagList'])) { throw new RuntimeException('Keine zentrale ValidIdTagList gefunden.'); }
        return OABEngine::decode($c['ValidIdTagList']);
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
            if (!$fields && stripos((string)(IPS_GetInstance($id)['ModuleInfo']['ModuleName']??''),'Charging Point')!==false) { $notes[$id.':none']=IPS_GetName($id).': keine Anschlussvariablen erkannt.'; }
            foreach($fields as $connector=>$p) {
                $p+=['instance'=>$id,'connector'=>$connector,'name'=>IPS_GetName($id).($connector>1?' / '.$connector:''),'tx'=>0,'transaction'=>0];
                try { if (!empty($p['ambiguous'])) { throw new RuntimeException('Mehrdeutige Variablen.'); } $this->validatePoint($p); $map[$id.':'.$connector]=$p; }
                catch(Throwable $e) { $notes[$id.':'.$connector]=$p['name'].': '.$e->getMessage(); }
            }
        }
        foreach(OABEngine::decode($this->ReadPropertyString('ManualMap')) as $p) {
            if (!is_array($p)) { throw new RuntimeException('Manuelle Zuordnung ist ungültig.'); }
            foreach(['instance','connector','status','rfid','tx','start','end','transaction'] as $f) { $p[$f]=(int)($p[$f]??0); }
            if (!$this->ancestor($p['instance'],$central)) { throw new RuntimeException('Manueller Ladepunkt gehört nicht zur Zentralinstanz.'); }
            $p['name']=trim((string)($p['name']??''))?:IPS_GetName($p['instance']).($p['connector']>1?' / '.$p['connector']:'');
            $this->validatePoint($p); $map[$p['instance'].':'.$p['connector']]=$p; unset($notes[$p['instance'].':'.$p['connector']],$notes[$p['instance'].':none']);
        }
        $seen=[]; foreach($map as $p) { if (isset($seen[$p['status']])) { throw new RuntimeException('Statusvariable mehrfach zugeordnet.'); } $seen[$p['status']]=true; }
        uasort($map,fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
        $this->SetBuffer('DiscoveryNotes',OABEngine::encode(array_values($notes)));
        return $map;
    }
    private function map(): array { return OABEngine::decode($this->GetBuffer('Map')?:'[]'); }
    public function Refresh(): void
    {
        try {
            $new=$this->discover(); $old=$this->map();
            $newIDs=array_column($new,'status');
            foreach($old as $p) { if (!in_array($p['status'],$newIDs,true)) { $this->UnregisterMessage($p['status'],VM_UPDATE); } }
            $this->SetBuffer('Map',OABEngine::encode($new));
            foreach($new as $p) { $this->RegisterMessage($p['status'],VM_UPDATE); }
            $this->SetBuffer('LastScan',(string)time()); $this->SetBuffer('Error','');
            $this->SetStatus(count($new)>0?102:104);
            $this->publish();
        } catch(Throwable $e) {
            foreach($this->map() as $p) { $this->UnregisterMessage($p['status'],VM_UPDATE); }
            $this->SetBuffer('Map','[]'); $this->SetBuffer('LastScan',(string)time()); $this->SetStatus(104); $this->failure($e); $this->publish();
        }
    }
    private function snapshot(array $p): array
    {
        $v=[];
        foreach(['status','rfid','tx','start','end','transaction'] as $field) {
            $id=$p[$field]??0;
            if ($id && IPS_VariableExists($id)) { $v[$field]=GetValue($id); $v[$field.'At']=IPS_GetVariable($id)['VariableUpdated']; }
        }
        return $v;
    }
    private function issue(array &$s,string $key,string $message): void
    {
        if (($s['issues'][$key]['text']??'')!==$message) { $s['issues'][$key]=['text'=>$message,'at'=>time()]; }
    }
    private function observe(array &$s,string $key,array $p,string $status,int $at,bool $recovery): void
    {
        $v=$this->snapshot($p); $at=max(1,min(time(),$at));
        $a=$s['active'][$key]??null;
        if ($status==='Charging') {
            if ($a!==null) {
                if (!empty($a['stopAt']) || (!empty($a['ocpp_tx']) && !empty($v['tx']) && $a['ocpp_tx']!=(int)$v['tx'])) { $this->issue($s,$key,$p['name'].': neuer Start bei ungeklärtem Altvorgang. Bitte prüfen und abschließen.'); }
                return;
            }
            if (!isset($v['start'],$v['rfid']) || ($v['startAt']??0)<1) { $this->issue($s,$key,$p['name'].': Startwerte fehlen.'); return; }
            // An old queued Charging message must never capture a later session's values.
            if (($v['startAt']??0)>$at+2) { $this->issue($s,$key,$p['name'].': Startdaten nicht eindeutig.'); return; }
            if (isset($v['transaction']) && !$v['transaction'] && ($v['status']??'')==='Charging') { $this->issue($s,$key,$p['name'].': Charging ohne aktive OCPP-Transaktion.'); return; }
            $rfid=OABEngine::rfid($v['rfid'])?:'UNBEKANNT';
            $name=$this->names()[$rfid]??'Unbekannt';
            $s['active'][$key]=['aktiv'=>true,'rfid'=>$rfid,'name'=>$name,'transaction_id'=>OABEngine::nextID($s,$at),'wallbox'=>$p['name'],'startzeit'=>$at,'start_kwh'=>OABEngine::number((float)$v['start']/1000),'ocpp_tx'=>(int)($v['tx']??0),'source'=>$recovery?'recovered':'automatic','stopAt'=>0];
            unset($s['issues'][$key]);
            if ($recovery) { $this->issue($s,'recovery:'.$s['active'][$key]['transaction_id'],$p['name'].': Start nachträglich aus Status erkannt; Startzeit prüfen.'); }
            $s['last']='Start '.$p['name'].' / '.$s['active'][$key]['transaction_id'];
            return;
        }
        if ($status==='Available' && $a!==null) {
            if ($at<$a['startzeit']) { $this->issue($s,$key,$p['name'].': Statuszeit liegt vor Ladestart.'); return; }
            if (empty($a['stopAt'])) { $s['active'][$key]['stopAt']=$at; }
            $this->finishObserved($s,$key,$p,$v);
        }
        // All other status values, including SuspendedEV/EVSE, keep the session open.
    }
    private function finishObserved(array &$s,string $key,array $p,array $v): void
    {
        $a=$s['active'][$key];
        if (empty($a['stopAt'])) { return; }
        // End register must have been updated during this session, not inherited from a prior one.
        if (($v['status']??'')!=='Available' || !isset($v['end']) || ($v['endAt']??0)<$a['startzeit'] || (!empty($v['tx']) && !empty($a['ocpp_tx']) && (int)$v['tx']!==$a['ocpp_tx']) || !empty($v['transaction'])) {
            $this->issue($s,$key,$p['name'].': Ende gemeldet, aber Endzähler/Transaktion noch nicht eindeutig.'); return;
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
        $a=$s['active'][$key]; $r=OABEngine::record(array_merge($a,['end_kwh'=>$end,'endzeit'=>$at]));
        if (isset($s['sessions'][$r['transaction_id']])) { throw new RuntimeException('Lade-ID existiert bereits: '.$r['transaction_id']); }
        $s['sessions'][$r['transaction_id']]=$r; unset($s['active'][$key],$s['issues'][$key]);
        $s['last']='Ende '.$r['wallbox'].' / '.$r['transaction_id'];
    }
    public function Tick(): void
    {
        if (IPS_GetKernelRunlevel()!==KR_READY) { return; }
        try {
            if (time()-(int)$this->GetBuffer('LastScan')>=60) { $this->Refresh(); }
            $map=$this->map();
            $this->locked(function(array &$s) use($map) {
                if ($this->ReadPropertyBoolean('Recording')) {
                    foreach($map as $key=>$p) {
                        $v=$this->snapshot($p); $status=$v['status']??'';
                        if (!empty($s['active'][$key]['stopAt'])) { $this->finishObserved($s,$key,$p,$v); }
                        if (!empty($s['active'][$key]['stopAt']) && $status==='Charging') { continue; }
                        if ($status==='Charging'||$status==='Available') {
                            $t=(int)(IPS_GetVariable($p['status'])['VariableChanged']??time());
                            // Imported active data can be older than the current status; never invent a stop time.
                            if ($status==='Available' && isset($s['active'][$key]) && $t<$s['active'][$key]['startzeit']) { $this->issue($s,$key,$p['name'].': Endzeit nicht sicher rekonstruierbar.'); continue; }
                            $this->observe($s,$key,$p,$status,$t,true);
                        }
                    }
                    foreach($s['active'] as $key=>$a) { if (!isset($map[$key])) { $this->issue($s,$key,$a['wallbox'].': aktiver Ladepunkt nicht erkannt.'); } }
                }
                $this->schedule($s);
            });
            $this->processMail(); $this->publish();
        } catch(Throwable $e) { $this->failure($e); $this->publish(); }
    }
    private function mailConfig(): array
    {
        $account=trim($this->ReadPropertyString('Accounting')); $smtp=$this->ReadPropertyInteger('SMTP');
        if (!filter_var($account,FILTER_VALIDATE_EMAIL) || !$smtp || !IPS_InstanceExists($smtp)) { throw new RuntimeException('SMTP und gültige Buchhaltungsadresse konfigurieren.'); }
        return [$account,$smtp];
    }
    private function checkPeriod(array $s,string $month): void
    {
        if ($month>=date('Y-m')) { throw new RuntimeException('Versand nur für abgeschlossene Kalendermonate.'); }
        [$start,$end]=OABEngine::period($month);
        foreach($s['active'] as $a) { if ($a['startzeit']<$end && $a['startzeit']>=$start) { throw new RuntimeException('Offene Ladevorgänge im Abrechnungsmonat.'); } }
        foreach($s['issues'] as $key=>$issue) { if (str_starts_with((string)$key,'recovery:')) { $r=$s['sessions'][substr((string)$key,9)]??null; if ($r && $r['startzeit']>=$start && $r['startzeit']<$end) { throw new RuntimeException('Nachträglich erkannter Ladestart noch nicht geprüft.'); } } elseif (!str_starts_with((string)$key,'mail:') && $issue['at']>=$start && $issue['at']<$end) { throw new RuntimeException('Offene Prüfhinweise im Abrechnungsmonat.'); } }
        if (OABEngine::overlaps($s['groups'])) { throw new RuntimeException('RFID ist mehreren Exportgruppen zugeordnet. Bitte korrigieren.'); }
    }
    private function enqueue(array &$s,string $month,string $group,bool $automatic=false): void
    {
        $this->checkPeriod($s,$month); [$account,$smtp]=$this->mailConfig();
        if (!isset($s['groups'][$group])) { throw new RuntimeException('Exportgruppe fehlt.'); }
        $rows=OABEngine::records($s,$month,$group);
        if (!$rows) { throw new RuntimeException('Keine Ladevorgänge für diese Gruppe im Monat.'); }
        $key=hash('sha256',$month."\n".$group); $csv=OABEngine::csv($group,$rows);
        if (isset($s['jobs'][$key])) {
            if (!$automatic && !empty($s['jobs'][$key]['automatic']) && !$this->ReadPropertyBoolean('AutoMail')) { throw new RuntimeException('Automatischer Versandauftrag pausiert. Monatsversand aktivieren oder fehlgeschlagenen Empfänger gezielt wiederholen.'); }
            if ($s['jobs'][$key]['csv']!==$csv) { throw new RuntimeException('Abrechnung wurde bereits erstellt; geänderte Daten nur als manuellen Korrektur-CSV exportieren.'); }
            return;
        }
        foreach($s['jobs'] as $old) { if ($old['month']===$month && array_intersect($old['ids']??[],array_column($rows,'transaction_id'))) { throw new RuntimeException('Ladevorgänge sind bereits in einer anderen Abrechnung enthalten.'); } }
        $recipients=[]; foreach(array_unique(array_filter([$account,$s['groups'][$group]['email']])) as $email) { $recipients[strtolower($email)]=['email'=>$email,'status'=>'pending','at'=>0,'error'=>'']; }
        $s['jobs'][$key]=['month'=>$month,'group'=>$group,'smtp'=>$smtp,'recipients'=>$recipients,'csv'=>$csv,'filename'=>OABEngine::filename($month,$group),'count'=>count($rows),'created'=>time(),'automatic'=>$automatic,'ids'=>array_column($rows,'transaction_id')];
    }
    private function schedule(array &$s): void
    {
        if (!$this->ReadPropertyBoolean('AutoMail') || !$this->ReadPropertyBoolean('Recording')) { return; }
        if (!$s['autoFrom']) { $s['autoFrom']=date('Y-m'); }
        $configured=trim($this->ReadPropertyString('AutoFrom'));
        if ($configured!=='') { OABEngine::period($configured); $s['autoFrom']=$configured; }
        $month=$s['autoFrom'];
        for($i=0;$i<120 && $month<date('Y-m');$i++) {
            $due=OABEngine::due($month,$this->ReadPropertyInteger('Day'),$this->ReadPropertyInteger('Hour'),$this->ReadPropertyInteger('Minute'));
            if (time()<$due) { break; }
            if (!isset($s['periods'][$month])) {
                try {
                    if (!$this->map() || OABEngine::decode($this->GetBuffer('DiscoveryNotes')?:'[]')) { throw new RuntimeException('Ladepunkterkennung unvollständig; Diagnose prüfen.'); }
                    $this->checkPeriod($s,$month); $this->mailConfig();
                    $unassigned=[]; $tags=array_merge([], ...array_column($s['groups'],'rfids'));
                    foreach(OABEngine::records($s,$month) as $r) { if (!in_array($r['rfid'],$tags,true)) { $unassigned[$r['rfid']]=true; } }
                    if ($unassigned) { throw new RuntimeException('Nicht zugeordnete RFID: '.implode(', ',array_keys($unassigned)).'. Bitte Gruppen zuordnen.'); }
                    $new=$s;
                    foreach($s['groups'] as $group=>$g) { if ($g['send'] && OABEngine::records($s,$month,(string)$group)) { $this->enqueue($new,$month,(string)$group,true); } }
                    $new['periods'][$month]=['at'=>time()]; unset($new['issues']['mail:'.$month]); $s=$new;
                } catch(Throwable $e) { $this->issue($s,'mail:'.$month,'Monatsversand '.$month.': '.$e->getMessage()); }
            }
            $month=date('Y-m',strtotime($month.'-01 +1 month'));
        }
    }
    private function processMail(): void
    {
        // The persisted sending reservation makes interrupted SMTP calls ambiguous, never automatically retried.
        if (!$this->ReadPropertyBoolean('Recording')) { return; }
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
                        if (!empty($job['automatic']) && !$this->ReadPropertyBoolean('AutoMail') && empty($r['manualRetry'])) { continue; }
                        if ($r['status']!=='pending') { continue; }
                        $r['status']='sending'; $r['at']=time(); unset($r['manualRetry']);
                        return [$key,$addr,$job,$r['email']];
                    }
                    unset($r);
                }
                unset($job); return null;
            });
            if (!$reservation) { return; }
            [$key,$addr,$job,$email]=$reservation; $dir=null; $path=null; $error=''; $result=false;
            try {
                $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'oab_'.bin2hex(random_bytes(12));
                if (!mkdir($dir,0700)) { throw new RuntimeException('Temporäres Verzeichnis nicht anlegbar.'); }
                $path=$dir.DIRECTORY_SEPARATOR.$job['filename'];
                if (file_put_contents($path,$job['csv'],LOCK_EX)!==strlen($job['csv'])) { throw new RuntimeException('CSV konnte nicht geschrieben werden.'); }
                $result=SMTP_SendMailAttachmentEx($job['smtp'],$email,'Ladeabrechnung '.$job['month'].' – '.$job['group'],"Anbei die Ladeabrechnung für ".$job['month']." / ".$job['group'].".",$path);
                if (!$result) { $error='SMTP meldet Fehler; Zustellung vor erneutem Versand prüfen.'; }
            } catch(Throwable $e) { $error=$e->getMessage(); }
            finally { if ($path && is_file($path)) { @unlink($path); } if ($dir && is_dir($dir)) { @rmdir($dir); } }
            $this->locked(function(array &$s) use($key,$addr,$result,$error) { $r=&$s['jobs'][$key]['recipients'][$addr]; $r['status']=$result?'sent':'error'; $r['at']=time(); $r['error']=$error; });
        } finally { IPS_SemaphoreLeave($mailLock); }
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
    public function ImportLegacy(bool $commit): string
    {
        try {
            if ($this->ReadPropertyBoolean('Recording') || $this->ReadPropertyBoolean('AutoMail')) { throw new RuntimeException('Erfassung und Monatsversand für Import deaktivieren.'); }
            $names=$this->names(); $map=$this->map();
            $result=$this->locked(function(array &$s) use($commit,$names,$map) {
                $n=$s; $counts=['Ladungen'=>0,'Aktive Ladungen'=>0,'Gruppen'=>0,'Zähler'=>0,'Bereits vorhanden'=>0,'Alte numerische/fehlende IDs ersetzt'=>0,'Mehrfach vergebene Lade-IDs ersetzt'=>0];
                $occupied=[]; $slots=[];
                foreach($n['sessions'] as $existing) {
                    if (ctype_digit((string)$existing['transaction_id'])) { throw new RuntimeException('Bereits importierte numerische Lade-ID vorhanden. Bitte Datenbestand vor erneutem Import prüfen.'); }
                    $this->indexLegacy($occupied,$slots,$existing);
                }
                foreach($n['active'] as $existing) {
                    if (ctype_digit((string)$existing['transaction_id'])) { throw new RuntimeException('Bereits importierte numerische aktive Lade-ID vorhanden. Bitte Datenbestand prüfen.'); }
                    $this->indexLegacy($occupied,$slots,$existing);
                }
                foreach($this->legacy($this->ReadPropertyInteger('OldSessions')) as $r) {
                    if (!is_array($r)) { throw new RuntimeException('Ungültiger Ladungsdatensatz.'); }
                    [$id,$replaced]=$this->legacyID($r,$occupied,$slots);
                    $original=$this->legacyIdentity($r)[0]; OABEngine::reserveID($n,$original);
                    if ($replaced) { $r['legacy_id']=$original; $r['transaction_id']=$id; $counts[($original===''||ctype_digit($original))?'Alte numerische/fehlende IDs ersetzt':'Mehrfach vergebene Lade-IDs ersetzt']++; }
                    $r=OABEngine::record($r,$names[OABEngine::rfid($r['rfid']??'')]??'Unbekannt');
                    if (isset($n['sessions'][$id])) {
                        $existing=$n['sessions'][$id];
                        foreach(['rfid','transaction_id','wallbox','startzeit','endzeit','start_kwh','end_kwh','verbrauch'] as $f) { if (in_array($f,['start_kwh','end_kwh','verbrauch'],true) ? (float)$existing[$f] !== (float)$r[$f] : $existing[$f] !== $r[$f]) { throw new RuntimeException('Lade-ID-Konflikt beim Import: '.$original.' / '.$r['wallbox'].' / '.date('d.m.Y H:i:s',$r['startzeit']).' (abweichende Enddaten oder Datensatz)'); } }
                        $counts['Bereits vorhanden']++; continue;
                    }
                    $n['sessions'][$id]=$r; $this->indexLegacy($occupied,$slots,$r); OABEngine::reserveID($n,$id); $counts['Ladungen']++;
                }
                foreach($this->legacy($this->ReadPropertyInteger('OldGroups')) as $group=>$g) {
                    if (!trim((string)$group)||!is_array($g)) { throw new RuntimeException('Ungültige Exportgruppe.'); }
                    $g=OABEngine::normalizeGroup($g);
                    if (isset($n['groups'][$group]) && $n['groups'][$group]!==$g) { throw new RuntimeException('Gruppenkonflikt: '.$group); }
                    if (!isset($n['groups'][$group])) { $n['groups'][$group]=$g; $counts['Gruppen']++; }
                }
                foreach($this->legacy($this->ReadPropertyInteger('OldCounters')) as $month=>$counter) {
                    if (!preg_match('/^(0[1-9]|1[0-2])\d{2}$/D',(string)$month)||!is_numeric($counter)||(int)$counter<0||(int)$counter!=(float)$counter) { throw new RuntimeException('Ungültiger Monatszähler: '.$month); }
                    $n['counters'][$month]=max((int)($n['counters'][$month]??0),(int)$counter); $counts['Zähler']++;
                }
                foreach($this->legacy($this->ReadPropertyInteger('OldActive')) as $legacyKey=>$a) {
                    if (!is_array($a)) { throw new RuntimeException('Ungültiger aktiver Datensatz.'); }
                    if (empty($a['aktiv'])) { continue; }
                    $matches=array_keys(array_filter($map,fn($p)=>$this->pointAlias($p['name'])===$this->pointAlias((string)($a['wallbox']??''))));
                    if (count($matches)!==1) { throw new RuntimeException('Aktive Ladung '.$legacyKey.' nicht eindeutig zuordenbar: '.$a['wallbox']); }
                    $key=$matches[0]; $tag=OABEngine::rfid($a['rfid']??'')?:'UNBEKANNT';
                    [$id,$replaced]=$this->legacyID($a,$occupied,$slots);
                    $original=$this->legacyIdentity($a)[0]; OABEngine::reserveID($n,$original);
                    if ($replaced) { $counts[($original===''||ctype_digit($original))?'Alte numerische/fehlende IDs ersetzt':'Mehrfach vergebene Lade-IDs ersetzt']++; }
                    if (isset($n['sessions'][$id])) { throw new RuntimeException('Aktive Lade-ID bereits abgeschlossen: '.$id); }
                    if (isset($n['active'][$key])) { if ($n['active'][$key]['transaction_id']!==$id || $n['active'][$key]['rfid']!==$tag || $n['active'][$key]['startzeit']!==OABEngine::timestamp($a['startzeit']??0) || (float)$n['active'][$key]['start_kwh']!==OABEngine::number($a['start_kwh']??null)) { throw new RuntimeException('Aktiver Ladepunkt bereits belegt: '.$key); } continue; }
                    foreach($n['active'] as $existing) { if ($existing['transaction_id']===$id) { throw new RuntimeException('Doppelte aktive Lade-ID: '.$id); } }
                    $n['active'][$key]=['aktiv'=>true,'rfid'=>$tag,'name'=>$names[$tag]??'Unbekannt','transaction_id'=>$id,'wallbox'=>(string)$a['wallbox'],'startzeit'=>OABEngine::timestamp($a['startzeit']??0),'start_kwh'=>OABEngine::number($a['start_kwh']??null),'ocpp_tx'=>0,'source'=>'legacy','stopAt'=>0];
                    if ($replaced) { $n['active'][$key]['legacy_id']=$original; }
                    $this->indexLegacy($occupied,$slots,$n['active'][$key]); OABEngine::reserveID($n,$id); $counts['Aktive Ladungen']++;
                }
                foreach($n['active'] as $a) { if (isset($n['sessions'][$a['transaction_id']])) { throw new RuntimeException('Aktive und abgeschlossene Lade-ID überschneiden sich.'); } }
                $over=OABEngine::overlaps($n['groups']);
                if ($commit) { $n['last']='Altdaten importiert'; $s=$n; }
                return ($commit?'Import erfolgreich':'Prüfung erfolgreich – keine Änderungen')."\n".implode("\n",array_map(fn($k,$v)=>$k.': '.$v,array_keys($counts),$counts)).($over?"\nWARNUNG: RFID mehrfach zugeordnet: ".implode(', ',array_keys($over)):'');
            });
            if ($commit) { $this->publish(); } return $result;
        } catch(Throwable $e) { return 'Import abgebrochen (keine Änderungen): '.$e->getMessage(); }
    }
    public function Diagnostics(): string
    {
        $lines=['Symcon '.IPS_GetKernelVersion()];
        try { $lines[]='Zentralinstanz: '.$this->central(); } catch(Throwable $e) { $lines[]=$e->getMessage(); }
        foreach($this->map() as $key=>$p) {
            $lines[]=$key.' '.$p['name'];
            foreach(['status','rfid','tx','start','end','transaction'] as $field) { $id=$p[$field]??0; if ($id && IPS_VariableExists($id)) { $lines[]='  '.$field.': '.$id.' / '.IPS_GetObject($id)['ObjectIdent']; } }
        }
        foreach(OABEngine::decode($this->GetBuffer('DiscoveryNotes')?:'[]') as $n) { $lines[]=$n; }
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
            $list=$this->whitelist($central); $index=null;
            foreach($list as $i=>$w) { if (OABEngine::rfid($w['IdTag']??'')===$tag) { $index=$i; break; } }
            if ($delete) {
                if ($index===null) { throw new RuntimeException('RFID nicht gefunden.'); }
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
            if ($Ident==='SaveRFID'||$Ident==='DeleteRFID') {
                $this->editWhitelist($p,$Ident==='DeleteRFID');
            } else {
                $this->locked(function(array &$s) use($Ident,$p) {
                    switch($Ident) {
                        case 'SaveGroup':
                            $name=trim((string)($p['name']??'')); if ($name===''||strlen($name)>120) { throw new RuntimeException('Gruppenname fehlt oder zu lang.'); }
                            $g=OABEngine::normalizeGroup($p); $s['groups'][$name]=$g;
                            $over=OABEngine::overlaps($s['groups']);
                            foreach($over as $tag=>$members) { if (in_array($name,$members,true)) { throw new RuntimeException('RFID '.$tag.' ist bereits einer weiteren Gruppe zugeordnet.'); } }
                            break;
                        case 'DeleteGroup':
                            $name=(string)($p['name']??''); if (!isset($s['groups'][$name])) { throw new RuntimeException('Gruppe nicht gefunden.'); }
                            unset($s['groups'][$name]); break;
                        case 'ManualSession':
                            $t=OABEngine::timestamp($p['startzeit']??0); $tag=OABEngine::rfid($p['rfid']??'');
                            if ($tag==='') { throw new RuntimeException('RFID fehlt.'); }
                            // A true repeated submission must not create a second charge.
                            $r=OABEngine::record(array_merge($p,['transaction_id'=>'TEMP','source'=>'manual']),$this->names()[$tag]??'Unbekannt');
                            foreach($s['sessions'] as $row) { if ($row['rfid']===$r['rfid'] && $row['wallbox']===$r['wallbox'] && $row['startzeit']===$r['startzeit'] && $row['endzeit']===$r['endzeit'] && $row['start_kwh']==$r['start_kwh'] && $row['end_kwh']==$r['end_kwh']) { throw new RuntimeException('Identischer Ladevorgang bereits vorhanden.'); } }
                            $r['transaction_id']=OABEngine::nextID($s,$t); $s['sessions'][$r['transaction_id']]=$r; break;
                        case 'ResolveActive':
                            $key=(string)($p['key']??''); if (!isset($s['active'][$key])) { throw new RuntimeException('Aktiver Vorgang nicht gefunden.'); }
                            if (isset($this->map()[$key]) && ($this->snapshot($this->map()[$key])['status']??'')!=='Available') { throw new RuntimeException('Manueller Abschluss erst bei Available oder nicht mehr vorhandenem Ladepunkt.'); }
                            $s['active'][$key]['source']='manual-completion'; $this->complete($s,$key,OABEngine::number($p['end_kwh']??null),OABEngine::timestamp($p['endzeit']??0)); break;
                        case 'SendMonth':
                            if (!$this->ReadPropertyBoolean('Recording')) { throw new RuntimeException('Versand erst nach Aktivierung der Erfassung möglich.'); }
                            $this->enqueue($s,(string)($p['month']??''),(string)($p['group']??'')); break;
                        case 'RetryMail':
                            $key=(string)($p['key']??''); $addr=(string)($p['addr']??'');
                            if (!in_array($s['jobs'][$key]['recipients'][$addr]['status']??'', ['error','uncertain'],true)) { throw new RuntimeException('Versand kann nicht wiederholt werden.'); }
                            $s['jobs'][$key]['recipients'][$addr]['status']='pending'; $s['jobs'][$key]['recipients'][$addr]['error']=''; $s['jobs'][$key]['recipients'][$addr]['manualRetry']=true; break;
                        case 'DismissIssue':
                            $key=(string)($p['key']??''); unset($s['issues'][$key]); break;
                        default: throw new RuntimeException('Unbekannte Aktion.');
                    }
                });
            }
            $this->SetBuffer('Notice','Gespeichert / Aktion übernommen.'); $this->SetBuffer('Error',''); $this->publish(true);
        } catch(Throwable $e) { $this->SetBuffer('Notice','Fehler: '.$e->getMessage()); $this->failure($e); $this->publish(true); }
    }
    private function view(): array
    {
        $s=$this->state(); $points=[]; $white=[]; $err=$this->GetBuffer('Error');
        try { $white=$this->whitelist($this->central()); } catch(Throwable $e) { $err=$e->getMessage(); }
        foreach($this->map() as $key=>$p) { $v=$this->snapshot($p); $points[]=['key'=>$key,'name'=>$p['name'],'connector'=>$p['connector'],'status'=>$v['status']??'Unbekannt','rfid'=>$v['rfid']??'']; }
        $jobs=[];
        foreach($s['jobs'] as $key=>$j) { $jobs[]=['key'=>$key,'month'=>$j['month'],'group'=>$j['group'],'recipients'=>array_values($j['recipients']),'filename'=>$j['filename'],'csv'=>$j['csv'],'count'=>$j['count']]; }
        $active=[]; foreach($s['active'] as $key=>$a) { $active[]=array_merge($a,['key'=>$key]); }
        $issues=[]; foreach($s['issues'] as $key=>$issue) { $issues[]=array_merge($issue,['key'=>$key]); }
        $groups=[]; foreach($s['groups'] as $name=>$g) { $groups[]=array_merge($g,['name'=>(string)$name]); }
        $rows=array_values($s['sessions']); usort($rows,fn($a,$b)=>$b['startzeit']<=>$a['startzeit']);
        return ['points'=>$points,'whitelist'=>array_values($white),'groups'=>$groups,'sessions'=>$rows,'active'=>$active,'jobs'=>$jobs,'issues'=>$issues,'last'=>$s['last'],'notice'=>$this->GetBuffer('Notice'),'error'=>$err,'notes'=>OABEngine::decode($this->GetBuffer('DiscoveryNotes')?:'[]'),'recording'=>$this->ReadPropertyBoolean('Recording'),'management'=>$this->ReadPropertyBoolean('Management'),'autoMail'=>$this->ReadPropertyBoolean('AutoMail'),'accounting'=>$this->ReadPropertyString('Accounting'),'day'=>$this->ReadPropertyInteger('Day'),'hour'=>$this->ReadPropertyInteger('Hour'),'minute'=>$this->ReadPropertyInteger('Minute'),'autoFrom'=>$s['autoFrom'],'month'=>date('Y-m'),'previous'=>OABEngine::previous(),'timezone'=>date_default_timezone_get()];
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
