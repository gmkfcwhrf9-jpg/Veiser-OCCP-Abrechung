<?php
/** Pure data helpers; no Symcon API calls. */
final class OABEngine
{
    public static function decode(string $json): array
    {
        $v = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($v)) { throw new RuntimeException('JSON muss eine Liste oder ein Objekt sein.'); }
        return $v;
    }
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
    public static function blank(): array
    {
        return ['schema'=>1,'sessions'=>[], 'active'=>[], 'counters'=>[], 'groups'=>[], 'jobs'=>[], 'periods'=>[], 'autoFrom'=>'', 'issues'=>[], 'legacyReview'=>[], 'last'=>''];
    }
    public static function rfid(mixed $v): string { return strtoupper(trim((string)$v)); }
    public static function number(mixed $v): float
    {
        if (is_string($v)) { $v = str_replace(',', '.', trim($v)); }
        if (!is_numeric($v) || !is_finite((float)$v) || (float)$v < 0) { throw new RuntimeException('Ungültiger Zählerstand.'); }
        return round((float)$v, 3);
    }
    public static function timestamp(mixed $v): int
    {
        if (!is_int($v) && !is_string($v)) { throw new RuntimeException('Ungültiger Zeitpunkt.'); }
        if (is_int($v) || (is_string($v) && ctype_digit($v))) { $t = (int)$v; }
        else { if (!preg_match('/^(?:\d{4}-\d{2}-\d{2}|\d{1,2}\.\d{1,2}\.\d{4})(?:[ T]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?)?$/D',trim($v))) { throw new RuntimeException('Ungültiger Zeitpunkt.'); } $t = strtotime($v); $errors=date_parse($v); if ($errors && ($errors['warning_count']||$errors['error_count'])) { throw new RuntimeException('Ungültiges Kalenderdatum.'); } }
        if (!$t || $t < 1 || $t > time()+60) { throw new RuntimeException('Ungültiger oder zukünftiger Zeitpunkt.'); }
        return $t;
    }
    public static function nextID(array &$s, int $t): string
    {
        $key = date('my', $t);
        $s['counters'][$key] = (int)($s['counters'][$key] ?? 0)+1;
        return $key.'-'.str_pad((string)$s['counters'][$key], 4, '0', STR_PAD_LEFT);
    }
    public static function reserveID(array &$s, string $id): void
    {
        if (preg_match('/^((?:0[1-9]|1[0-2])\d{2})-(\d{1,9})$/D', $id, $m)) { $s['counters'][$m[1]]=max((int)($s['counters'][$m[1]]??0),(int)$m[2]); }
    }
    public static function period(string $month): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month)) { throw new RuntimeException('Ungültiger Monat.'); }
        $d = new DateTimeImmutable($month.'-01 00:00:00');
        return [$d->getTimestamp(),$d->modify('+1 month')->getTimestamp()];
    }
    public static function due(string $month, int $day, int $hour, int $minute): int
    {
        [, $end]=self::period($month); $d=(new DateTimeImmutable())->setTimestamp($end);
        return $d->setDate((int)$d->format('Y'),(int)$d->format('m'),min(max(1,$day),(int)$d->format('t')))->setTime(min(23,max(0,$hour)),min(59,max(0,$minute)))->getTimestamp();
    }
    public static function previous(): string { return date('Y-m',strtotime('first day of last month')); }
    public static function records(array $s, string $month, ?string $group=null): array
    {
        [$start,$end]=self::period($month);
        $tags=$group===null?null:($s['groups'][$group]['rfids']??[]);
        $rows=array_values(array_filter($s['sessions'],fn($r)=>$r['startzeit'] >= $start && $r['startzeit'] < $end && ($tags===null || in_array($r['rfid'],$tags,true))));
        usort($rows,fn($a,$b)=>$a['startzeit']<=>$b['startzeit'] ?: strcmp($a['transaction_id'],$b['transaction_id']));
        return $rows;
    }
    public static function tagRecords(array $s,string $month,string $tag): array
    { return array_values(array_filter(self::records($s,$month),fn($r)=>$r['rfid']===self::rfid($tag))); }
    public static function firstYear(int $years,?int $current=null): int
    { return $years===0?1970:($current??(int)date('Y'))-max(2,min(100,$years))+1; }
    public static function unpackArchive(array $s): array
    {
        foreach($s['archive']??[] as $a) {
            foreach(['sessions','jobs'] as $k) {
                foreach($a[$k]??[] as $id=>$r) {
                    if (isset($s[$k][$id]) && $s[$k][$id]!==$r) { throw new RuntimeException('Archivkonflikt: '.$id); }
                    $s[$k][$id]=$r;
                }
            }
        }
        unset($s['archive']); return $s;
    }
    public static function packArchive(array $s,int $first): array
    {
        // Expanding the visible window must not silently restart old automatic billing.
        $s['autoFloor']=max((string)($s['autoFloor']??''),sprintf('%04d-01',$first));
        $s['archive']=[];
        foreach(['sessions','jobs'] as $k) {
            foreach($s[$k] as $id=>$r) {
                $year=$k==='sessions'?(int)date('Y',$r['startzeit']):(int)substr($r['month'],0,4);
                if ($year >= $first) { continue; }
                if ($k==='jobs') { foreach($r['recipients'] as &$recipient) { if ($recipient['status']==='pending') { $recipient['status']='paused'; $recipient['error']='Archivierter Monat; vor erneutem Versand ausdrücklich prüfen.'; } } unset($recipient); }
                $s['archive'][$year][$k][$id]=$r; unset($s[$k][$id]);
            }
        }
        ksort($s['archive']); return $s;
    }
    public static function archiveYear(array $s,int $year): array
    {
        $sessions=array_filter($s['sessions'],fn($r)=>(int)date('Y',$r['startzeit'])===$year);
        $jobs=array_filter($s['jobs'],fn($j)=>(int)substr($j['month'],0,4)===$year);
        $reviews=array_filter($s['legacyReview']??[],fn($r)=>(int)substr($r['month']??'',0,4)===$year);
        return ['sessions'=>$sessions,'jobs'=>$jobs,'legacyReview'=>$reviews,'periods'=>array_filter($s['periods'],fn($k)=>(int)substr($k,0,4)===$year,ARRAY_FILTER_USE_KEY)];
    }
    public static function archiveSummary(array $s,int $first): array
    {
        $out=[];
        foreach($s['sessions'] as $r) { $y=(int)date('Y',$r['startzeit']); if ($y<$first) { $out[$y]??=['year'=>$y,'sessions'=>0,'jobs'=>0,'open'=>0]; $out[$y]['sessions']++; } }
        foreach($s['jobs'] as $j) { $y=(int)substr($j['month'],0,4); if ($y<$first) { $out[$y]??=['year'=>$y,'sessions'=>0,'jobs'=>0,'open'=>0]; $out[$y]['jobs']++; foreach($j['recipients'] as $r) { if (!in_array($r['status'],['sent','canceled'],true)) { $out[$y]['open']++; } } } }
        krsort($out); return array_values($out);
    }
    public static function normalizeGroup(array $g): array
    {
        if (array_is_list($g)) { $g=['rfids'=>$g]; }
        if (!is_array($g['rfids']??null)) { throw new RuntimeException('RFID-Liste fehlt.'); }
        $email=trim((string)($g['email']??''));
        if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Ungültige E-Mail: '.$email); }
        return ['email'=>$email,'accounting'=>filter_var($g['accounting']??true,FILTER_VALIDATE_BOOLEAN),'send'=>filter_var($g['send']??false,FILTER_VALIDATE_BOOLEAN),'rfids'=>array_values(array_unique(array_filter(array_map([self::class,'rfid'],$g['rfids']),fn($t)=>$t!=='')))];
    }
    public static function overlaps(array $groups): array
    {
        $map=[]; foreach($groups as $name=>$g) { foreach($g['rfids'] as $tag) { $map[$tag][]=(string)$name; } }
        return array_filter($map,fn($names)=>count($names)>1);
    }
    public static function record(array $r, string $name='Unbekannt'): array
    {
        foreach(['transaction_id','wallbox','startzeit','endzeit','start_kwh','end_kwh','rfid'] as $k) { if (!array_key_exists($k,$r)) { throw new RuntimeException('Datensatz unvollständig: '.$k); } }
        $id=trim((string)$r['transaction_id']); $wall=trim((string)$r['wallbox']);
        if ($id===''||$wall==='') { throw new RuntimeException('Lade-ID oder Wallbox fehlt.'); }
        $start=self::timestamp($r['startzeit']); $end=self::timestamp($r['endzeit']);
        $m0=self::number($r['start_kwh']); $m1=self::number($r['end_kwh']);
        if ($end<$start) { throw new RuntimeException('Endzeit liegt vor Startzeit: '.$id); }
        if ($m1<$m0) { throw new RuntimeException('Zähler rückläufig: '.$id.' ('.$m0.' → '.$m1.' kWh)'); }
        $record=['rfid'=>self::rfid($r['rfid'])?:'UNBEKANNT','transaction_id'=>$id,'wallbox'=>$wall,'startzeit'=>$start,'endzeit'=>$end,'start_kwh'=>$m0,'end_kwh'=>$m1,'verbrauch'=>round($m1-$m0,3),'name'=>(string)($r['name']??$name),'source'=>(string)($r['source']??'legacy')];
        if (isset($r['location'])) { if (!in_array($r['location'],['company','home'],true)) { throw new RuntimeException('Ungültiger Ladeort.'); } $record['location']=$r['location']; }
        if (isset($r['point_key'])) { $record['point_key']=(string)$r['point_key']; }
        if (isset($r['ocpp_tx'])) { $record['ocpp_tx']=(int)$r['ocpp_tx']; }
        if (array_key_exists('legacy_id',$r)) { $record['legacy_id']=(string)$r['legacy_id']; }
        return $record;
    }
    public static function homeRecords(array $rows): array
    { return array_values(array_filter($rows,fn($r)=>($r['location']??'company')==='home')); }
    public static function companyRecords(array $rows): array
    { return array_values(array_filter($rows,fn($r)=>($r['location']??'company')==='company')); }
    public static function homeCsv(string $month,array $rows): string
    {
        self::period($month); $totals=[];
        // Stable historical names: first recorded name per RFID in the sorted month.
        foreach(self::homeRecords($rows) as $r) {
            $tag=$r['rfid']; $totals[$tag]??=['name'=>$r['name'],'tag'=>$tag,'wh'=>0];
            $totals[$tag]['wh']+=(int)round($r['verbrauch']*1000);
        }
        // Sort by RFID, independent of server locale and name changes.
        ksort($totals,SORT_STRING);
        $f=fopen('php://temp','w+');
        fputcsv($f,['Monat','Name','RFID','Erstattungsfaehige Heimladung kWh'],';','"','');
        $safe=static function($v):string { $v=str_replace(["\r","\n"],' ',(string)$v); return preg_match('/^[\s]*[=+\-@]/u',$v)?"'".$v:$v; };
        foreach($totals as $r) { fputcsv($f,[$month,$safe($r['name']),$safe($r['tag']),number_format($r['wh']/1000,3,',','')],';','"',''); }
        rewind($f); $csv=stream_get_contents($f); fclose($f); return "\xEF\xBB\xBF".$csv;
    }
    public static function homeKwh(array $rows): float
    { return round(array_sum(array_column(self::homeRecords($rows),'verbrauch')),3); }
    public static function csv(string $group,array $rows, ?bool $forceExtended=null): string
    {
        $f=fopen('php://temp','w+');
        $extended=$forceExtended??(bool)self::homeRecords($rows);
        $header=['Export','Name','RFID','Wallbox','Lade-ID','Start','Ende','Zaehler Start kWh','Zaehler Ende kWh','Verbrauch kWh'];
        if ($extended) { $header[]='Ladeort'; $header[]='Erstattungsfaehige Heimladung kWh'; }
        fputcsv($f,$header,';','"','');
        $safe=static function($v):string { $v=str_replace(["\r","\n"],' ',(string)$v); return preg_match('/^[\s]*[=+\-@]/u',$v)?"'".$v:$v; };
        foreach($rows as $r) {
            $line=[$safe($group),$safe($r['name']),$safe($r['rfid']),$safe($r['wallbox']),$safe($r['transaction_id']),date('d.m.Y H:i',$r['startzeit']),date('d.m.Y H:i',$r['endzeit']),number_format($r['start_kwh'],3,',',''),number_format($r['end_kwh'],3,',',''),number_format($r['verbrauch'],3,',','')];
            if ($extended) { $home=($r['location']??'company')==='home'; $line[]=$home?'Zuhause':'Firma'; $line[]=number_format($home?$r['verbrauch']:0,3,',',''); }
            fputcsv($f,$line,';','"','');
        }
        rewind($f); $csv=stream_get_contents($f); fclose($f); return "\xEF\xBB\xBF".$csv;
    }
    public static function filename(string $month,string $group): string
    { return 'ladeabrechnung_'.$month.'_'.(preg_replace('/[^a-zA-Z0-9_-]+/','_', $group)?:'gruppe').'.csv'; }
}
