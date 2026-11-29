<?php
declare(strict_types=1);
final class MailService {
    public const BRIDGE_SCRIPT = <<<'JS'
(()=>{for(const node of [document.documentElement,document.body]){node.style.setProperty('overflow','hidden','important');node.style.setProperty('height','auto','important');node.style.setProperty('min-height','0','important');}const originals=new Map();function setTheme(mode){document.documentElement.dataset.mailTheme=mode;if(mode==='dark'){for(const node of [document.body,...document.body.querySelectorAll('table,tbody,tr,td,th,div,section,p,span,h1,h2,h3,h4,h5,h6,strong,small,li,a')]){if(!originals.has(node))originals.set(node,node.getAttribute('style'));if(['BODY','TABLE','TBODY','TR','TD','TH','DIV','SECTION'].includes(node.tagName))node.style.setProperty('background-color','#121215','important');node.style.setProperty('color',node.tagName==='A'?'#A3E635':'#FAFAFA','important');}}else{for(const [node,style] of originals){if(style===null)node.removeAttribute('style');else node.setAttribute('style',style);}originals.clear();}}let old=0,queued=false;function measure(){queued=false;const h=Math.min(250000,Math.max(1,Math.ceil(document.body.getBoundingClientRect().height),document.body.scrollHeight));if(h!==old){old=h;parent.postMessage({type:'privatemail:resize',channel:document.currentScript?.nonce||CHANNEL,height:h},'*');}}const CHANNEL=document.currentScript.nonce;const schedule=()=>{if(!queued){queued=true;requestAnimationFrame(measure);}};new ResizeObserver(schedule).observe(document.body);addEventListener('load',schedule);addEventListener('resize',schedule);document.fonts?.ready.then(schedule);addEventListener('message',e=>{if(e.source!==parent||e.data?.channel!==CHANNEL)return;if(e.data.type==='privatemail:measure'){old=0;schedule();}if(e.data.type==='privatemail:theme'&&['dark','light'].includes(e.data.mode)){setTheme(e.data.mode);old=0;schedule();}});schedule();})();
JS;
    public static function bridgeScriptHash(): string { return base64_encode(hash('sha256', self::BRIDGE_SCRIPT, true)); }
    private int $accountId=1;
    private function assertCurrentAccount():void {if(MailboxRegistry::config($this->accountId)!==$this->config)throw new RuntimeException('Mailbox settings changed. Refresh and retry.');}
    private function setting(string $key,mixed $default=null):mixed{return Database::getSetting('account_'.$this->accountId.'_'.$key,$default);}
    private function saveSetting(string $key,string $value):void{Database::setSetting('account_'.$this->accountId.'_'.$key,$value);}
    private string $renderChannel=''; private $imap; private array $config; private bool $readOnly;
    public function __construct(bool $readOnly=true,?int $accountId=null){
        $this->readOnly=$readOnly;
        $this->accountId=$accountId??(MailboxRegistry::selectedIds()[0]??0);
        if(!function_exists('imap_open'))throw new RuntimeException('PHP IMAP extension is not enabled.');
        $this->config=MailboxRegistry::config($this->accountId);$flags=$readOnly?OP_READONLY:0;
        foreach([IMAP_OPENTIMEOUT,IMAP_READTIMEOUT,IMAP_WRITETIMEOUT,IMAP_CLOSETIMEOUT] as $kind) imap_timeout($kind,10);
        SettingsService::requireTls($this->config);
        $this->imap=@imap_open($this->config['mailbox'],$this->config['username'],$this->config['password'],$flags,1,$this->config['options']??[]);
        if (!$this->imap) {
            $diagnostics=implode(' ',imap_errors()?:[]);
            imap_alerts();
            $auth=(bool)preg_match('/authenticat|credentials|login (?:failed|denied)/i',$diagnostics);
            throw new RuntimeException($auth?'Mailbox credentials rejected.':'Mailbox connection unavailable.',$auth?401:503);
        }
    }
    public function close(): void {
        if ($this->imap) {
            imap_close($this->imap);
            $this->imap=null;
        }
        imap_errors();
        imap_alerts();
    }
    public function __destruct() { if ($this->imap) $this->close(); }

    private function state(): object {
        $state=imap_status($this->imap,$this->config['mailbox'],SA_UIDNEXT|SA_UIDVALIDITY|SA_MESSAGES|SA_UNSEEN);
        if (!$state || empty($state->uidvalidity) || empty($state->uidnext) || !isset($state->messages)) {
            throw new RuntimeException('Incomplete mailbox status.');
        }
        return $state;
    }
    private function identity(object $state): string {
        return hash('sha256',$this->config['mailbox']."\n".$this->config['username']."\n".$state->uidvalidity);
    }
    public function pollStatus(): array {
        $this->synchronize();
        return ['latest_id'=>Database::latestSelectedId(),'unread_count'=>(int)$this->state()->unseen];
    }
    public function latestUids(int $limit=50): array {
        $count=(int)$this->state()->messages;
        if (!$count) return [];
        $rows=$this->overviews(max(1,$count-max(1,min(200,$limit))+1),$count);
        return array_reverse(array_map(fn($m)=>(int)$m->uid,$rows));
    }
    // Binary search sequence positions transiently. Only UIDs survive a request.
    private function lowerBound(int $uid,int $count): int {
        $first=1;
        $end=$count+1;
        while ($first<$end) {
            $middle=intdiv($first+$end,2);
            $value=imap_uid($this->imap,$middle);
            if (!$value) throw new RuntimeException('Mailbox changed while listing.');
            if ($value<$uid) $first=$middle+1;
            else $end=$middle;
        }
        return $first;
    }
    private function overviews(int $first,int $last): array {
        if ($first>$last) return [];
        $rows=imap_fetch_overview($this->imap,$first.':'.$last,0);
        if (!is_array($rows) || count($rows)!==$last-$first+1) throw new RuntimeException('Incomplete mailbox window.');
        $previous=0;
        foreach ($rows as $i=>$row) {
            if ((int)($row->msgno??0)!==$first+$i || (int)($row->uid??0)<=$previous) throw new RuntimeException('Inconsistent mailbox window.');
            $previous=(int)$row->uid;
        }
        return $rows;
    }
    public function synchronize(bool $force=false): void {
        $lock=MailboxRegistry::acquire($this->accountId);
        try { $this->syncLocked($force); }
        finally { MailboxRegistry::release($lock); }
    }
    public function syncLocked(bool $force=false): int {
        $this->assertCurrentAccount();
        $state=$this->state();
        $identity=$this->identity($state);
        $db=Database::connection();
        if ($identity!==$this->setting('mailbox_identity','')) {
            $db->beginTransaction();
            try {
                $db->prepare('DELETE FROM messages WHERE account_id=?')->execute([$this->accountId]);
                foreach (['forward_after','history_cursor','history_complete','review_before'] as $key) $this->saveSetting($key,'0');
                $this->saveSetting('mailbox_identity',$identity);
                $db->commit();
            } catch (Throwable $e) { $db->rollBack(); throw $e; }
        }
        $count=(int)$state->messages;
        $next=(int)$state->uidnext;
        $after=(int)$this->setting('forward_after','0');
        $initial=$this->setting('window_version','')!=='1' || ($after===0 && (int)$this->setting('history_cursor','0')===0);
        if ($initial || $after<$next-1) {
            $first=$initial?max(1,$count-MAIL_PAGE_SIZE+1):$this->lowerBound($after+1,$count);
            $last=min($count,$first+MAIL_PAGE_SIZE-1);
            $rows=$this->overviews($first,$last);
            $low=$initial?(int)($rows[0]->uid??$next):$after+1;
            $high=$last===$count?$next-1:(int)end($rows)->uid;
            $settings=['forward_after'=>$high,'window_version'=>1];
            if ($initial) {
                $settings['history_cursor']=$low;
                $settings['history_complete']=$first===1?1:0;
                $settings['review_before']=0;
            }
            $this->applyWindow($state,$rows,$low,$high,$settings);
        }
        // Walk the already indexed range cyclically, including gaps from old versions.
        if ($force || time()-(int)$this->setting('last_review','0')>=30) {
            $q=$db->prepare('SELECT MIN(imap_uid) FROM messages WHERE account_id=?');
            $q->execute([$this->accountId]);
            $floor=(int)$q->fetchColumn();
            if ($floor>0) {
                $before=(int)$this->setting('review_before','0');
                if ($before<=$floor || $before>$next) $before=$next;
                $last=$this->lowerBound($before,$count)-1;
                $first=max(1,$last-MAIL_PAGE_SIZE+1);
                $rows=$this->overviews($first,$last);
                $low=$first===1?$floor:max($floor,(int)$rows[0]->uid);
                $rows=array_values(array_filter($rows,fn($r)=>(int)$r->uid>=$low));
                $this->applyWindow($state,$rows,$low,$before-1,['review_before'=>$low,'last_review'=>time()]);
            }
        }
        $this->saveSetting('last_sync',(string)time());
        return (int)$state->unseen;
    }
    public function backfillOlder(): void {
        $lock=MailboxRegistry::acquire($this->accountId);
        try { $this->backfillLocked(); } finally { MailboxRegistry::release($lock); }
    }
    public function backfillLocked(): void {
            $this->verifyCachedMailbox();
            $state=$this->state();
            $before=(int)$this->setting('history_cursor','0') ?: (int)$state->uidnext;
            $last=$this->lowerBound($before,(int)$state->messages)-1;
            $first=max(1,$last-24);
            $rows=$this->overviews($first,$last);
            $low=$first===1?1:(int)$rows[0]->uid;
            $this->applyWindow($state,$rows,$low,$before-1,['history_cursor'=>$low,'history_complete'=>(int)($first===1)]);
    }
    private function applyWindow(object $state,array $rows,int $low,int $high,array $settings): void {
        $db=Database::connection();
        $q=$db->prepare('SELECT imap_uid,is_read,summary_version FROM messages WHERE account_id=? AND imap_uid BETWEEN ? AND ?');
        $q->execute([$this->accountId,$low,$high]);
        $cached=array_column($q->fetchAll(),null,'imap_uid');
        $summaries=[]; $flags=[];
        foreach ($rows as $row) {
            $uid=(int)$row->uid;
            if (!empty($row->deleted)) continue;
            if (!isset($cached[$uid]) || !(int)$cached[$uid]['summary_version']) {
                $summaries[]=$this->summary($uid,$row);
            } elseif ((int)$cached[$uid]['is_read']!==(int)!empty($row->seen)) {
                $flags[$uid]=(int)!empty($row->seen);
            }
            unset($cached[$uid]);
        }
        // A moving sequence range is never evidence of deletion.
        $end=$this->state();
        if ($state->uidvalidity!==$end->uidvalidity || $state->uidnext!==$end->uidnext || $state->messages!==$end->messages) {
            throw new RuntimeException('Mailbox changed during synchronization. Retry.');
        }
        $db->beginTransaction();
        try {
            foreach ($summaries as $summary) Database::upsert($summary);
            $delete=$db->prepare('DELETE FROM messages WHERE account_id=? AND imap_uid=?');
            foreach (array_keys($cached) as $uid) $delete->execute([$this->accountId,$uid]);
            $update=$db->prepare('UPDATE messages SET is_read=? WHERE account_id=? AND imap_uid=?');
            foreach ($flags as $uid=>$read) $update->execute([$read,$this->accountId,$uid]);
            foreach ($settings as $key=>$value) $this->saveSetting($key,(string)$value);
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
    }
    public function fetchSummary(int $uid): array {
        $row=$this->uidOverview($uid);
        $message=$this->summary($uid,$row);
        $message['id']=Database::upsert($message);
        return $message;
    }
    private function uidOverview(int $uid): object {
        $rows=imap_fetch_overview($this->imap,(string)$uid,FT_UID);
        if (count($rows?:[])!==1 || (int)$rows[0]->uid!==$uid) throw new RuntimeException('Message no longer exists.');
        return $rows[0];
    }
    private function summary(int $uid,object $row): array {
        $from=$this->decode((string)($row->from??''));[$name,$email]=$this->address($from);$body=$this->text($uid);[$alias,$originalTo]=$this->recipientInfo($uid,$body);
        $subject=trim($this->decode((string)($row->subject??'')))?:'(No subject)';$c=MailClassifier::classify($email,$subject,$body);
        $m=['account_id'=>$this->accountId,'imap_uid'=>$uid,'message_id'=>(string)($row->message_id??''),'alias_email'=>$alias,'original_to'=>$originalTo,'sender_name'=>$name,'sender_email'=>$email,'subject'=>$subject,'preview'=>$this->preview($body),'category'=>$c['category'],'subcategory'=>$c['subcategory'],'code'=>$c['code'],'received_at'=>$this->receivedDate($row),'is_read'=>!empty($row->seen)?1:0];
        return $m;
    }
    public function markRead(int $uid): bool {
        $this->setRead($uid,true);
        return true;
    }
    private function verifyCachedMailbox():void {
        $this->assertCurrentAccount();
        $status=imap_status($this->imap,$this->config['mailbox'],SA_UIDVALIDITY);
        if(!$status)throw new RuntimeException('Unable to verify mailbox.');
        $identity=hash('sha256',$this->config['mailbox']."\n".$this->config['username']."\n".$status->uidvalidity);
        if(!hash_equals((string)$this->setting('mailbox_identity',''),$identity))throw new RuntimeException('Mailbox changed. Refresh the inbox before retrying.');
    }
    public function rawSource(int $uid):string {
        $this->verifyCachedMailbox();
        $overview=imap_fetch_overview($this->imap,(string)$uid,FT_UID);
        if(!$overview)throw new RuntimeException('Message not found.');
        if((int)($overview[0]->size??0)>10485760)throw new RuntimeException('Source preview is limited to 10 MiB.');
        $header=imap_fetchheader($this->imap,$uid,FT_UID);
        $body=imap_body($this->imap,$uid,FT_UID|FT_PEEK);
        if($header===false||$body===false)throw new RuntimeException('Unable to read the message source.');
        return $header."\r\n".$body;
    }
    private function storeFlags(array $uids,bool $read): void {
        $this->verifyCachedMailbox();
        $sequence=implode(',',$uids);
        if ($read) imap_setflag_full($this->imap,$sequence,'\\Seen',ST_UID);
        else imap_clearflag_full($this->imap,$sequence,'\\Seen',ST_UID);
    }
    private function confirmFlags(array $uids,bool $read): void {
        // A separately selected connection cannot answer from the writer's flag cache.
        $check=new self(true,$this->accountId);
        try {
            $check->verifyCachedMailbox();
            $wanted=array_fill_keys($uids,true);
            $rows=imap_fetch_overview($check->imap,implode(',',$uids),FT_UID);
            foreach ($rows?:[] as $row) {
                if (isset($wanted[(int)$row->uid]) && !empty($row->seen)===$read) unset($wanted[(int)$row->uid]);
            }
            $check->verifyCachedMailbox();
            if ($wanted) throw new RuntimeException('Mailbox did not confirm the requested flags.');
        } finally { $check->close(); }
    }
    public function markAllRead(): void {
        $this->verifyCachedMailbox();
        imap_errors();
        $uids=imap_search($this->imap,'UNSEEN UNDELETED',SE_UID);
        $errors=imap_errors();
        if ($uids===false && $errors) throw new RuntimeException('Unable to list unread messages.');
        foreach (array_chunk($uids?:[],250) as $group) {
            $this->storeFlags($group,true);
            $this->confirmFlags($group,true);
            $params=implode(',',array_fill(0,count($group),'?'));
            Database::connection()->prepare("UPDATE messages SET is_read=1 WHERE is_read=0 AND account_id=? AND imap_uid IN ($params)")
                ->execute(array_merge([$this->accountId],$group));
        }
    }
    public function setRead(int $uid,bool $read): void {
        if ($this->readOnly) {
            $this->verifyCachedMailbox();
            $writer=new self(false,$this->accountId);
            try { $writer->setRead($uid,$read); }
            finally { $writer->close(); }
            return;
        }
        $this->uidOverview($uid);
        $this->storeFlags([$uid],$read);
        $this->confirmFlags([$uid],$read);
    }
    public function moveToTrash(int $uid):void {
        $this->verifyCachedMailbox();
        if ($this->readOnly) {
            $writer=new self(false,$this->accountId);
            try { $writer->moveToTrash($uid); } finally { $writer->close(); }
            return;
        }
        $overview=imap_fetch_overview($this->imap,(string)$uid,FT_UID);
        if(!$overview)throw new RuntimeException('Message no longer exists.');
        if(!empty($overview[0]->deleted))throw new RuntimeException('Message is already flagged for deletion. Refresh before retrying.');
        $end=strpos($this->config['mailbox'],'}');
        if($end===false)throw new RuntimeException('Invalid mailbox configuration.');
        $server=substr($this->config['mailbox'],0,$end+1);
        $current=substr($this->config['mailbox'],$end+1);
        $configured=trim((string)($this->config['trash_mailbox']??''));
        if ($configured!=='' && strcasecmp($configured,$current)!==0) {
            if (!imap_mail_move($this->imap,(string)$uid,$configured,CP_UID)) throw new RuntimeException('Unable to confirm move. Refresh the source and Trash before retrying.');
            return;
        }
        $boxes=imap_getmailboxes($this->imap,$server,'*')?:[];$available=[];
        foreach($boxes as $box)$available[substr($box->name,strlen($server))]=true;
        $configured=(string)($this->config['trash_mailbox']??'');
        $candidates=$configured!==''?[$configured]:['Trash','INBOX.Trash','Deleted Items','Deleted Messages'];
        $trash=null;
        foreach($candidates as $candidate)if(isset($available[$candidate])&&strcasecmp($candidate,$current)!==0){$trash=$candidate;break;}
        if($trash===null)throw new RuntimeException('Trash folder not found. Choose a Trash folder in mailbox settings.');
        if(!imap_mail_move($this->imap,(string)$uid,$trash,CP_UID))throw new RuntimeException('Unable to move the message to Trash.');
        // No EXPUNGE: never permanently remove other messages marked deleted by another client.
    }
    public function fetchFullMessage(int $uid):array{
        $this->verifyCachedMailbox();
        $o=@imap_fetch_overview($this->imap,(string)$uid,FT_UID);if(!$o||!isset($o[0]))throw new RuntimeException('Message not found.');
        $parts=$this->bodies($uid,false);
        $plain=$parts['PLAIN']??'';
        $rawHtml=$parts['HTML']??'';
        $html=$rawHtml!==''?$this->sanitizeHtml($rawHtml):'';
        $from=$this->decode((string)($o[0]->from??''));[$sn,$se]=$this->address($from);[$alias,$originalTo]=$this->recipientInfo($uid,$plain!==''?$plain:strip_tags($rawHtml));
        return ['uid'=>$uid,'message_id'=>(string)($o[0]->message_id??''),'subject'=>trim($this->decode((string)($o[0]->subject??'')))?:'(No subject)','sender_name'=>$sn,'sender_email'=>$se,'to'=>$this->decode((string)($o[0]->to??'')),'cc'=>$this->decode((string)($o[0]->cc??'')),'alias_email'=>$alias,'original_to'=>$originalTo,'date'=>$this->normalizeDate((string)($o[0]->date??'')),'html'=>$html,'text'=>$plain,'frame_token'=>$this->renderChannel,'code'=>MailClassifier::code((string)($o[0]->subject??'')."\n".$plain."\n".$html)];
    }
    private function recipientInfo(int $uid,string $body):array{
        $h=@imap_fetchheader($this->imap,$uid,FT_UID);
        if(!$h)throw new RuntimeException('Message headers unavailable.');
        $h=preg_replace("/\r?\n[ \t]+/",' ',$h)??$h;

        // The IMAP mailbox is only the transport destination. We want the
        // address the message was actually sent/forwarded to.
        $transport=[];
        foreach (['username','mailbox'] as $field) {
            foreach ($this->extractEmails((string)($this->config[$field]??'')) as $email) $transport[$email]=true;
        }

        // 1) Other-hosting/domain forwarders explicitly tell us the owner
        // address in this header, e.g. "owner mehedi@... -> netflix@...".
        if(preg_match('/^X-Get-Message-Sender-Via:\s*.*?owner\s+([^\s]+@[^\s]+)\s*->/im',$h,$m)){
            $e=strtolower(trim($m[1]));
            if(filter_var($e,FILTER_VALIDATE_EMAIL))return['',$e];
        }

        // 2) Gmail forwarding keeps the original sender/forwarding address
        // in X-Forwarded-For and the inner Delivered-To header.
        if(preg_match_all('/^X-Forwarded-For:\s*(.+)$/im',$h,$ms)){
            foreach($ms[1] as $v){
                foreach($this->extractEmails($v) as $e){
                    if(!isset($transport[strtolower($e)]))return['',$e];
                }
            }
        }

        // 3) Catch-all delivery: Envelope-To / X-To / To contain the address
        // that the sender actually targeted. Delivered-To is also useful for
        // forwarded mail, as long as it is not our transport mailbox.
        foreach(['Envelope-To','X-Envelope-To','X-Original-To','Original-To','Delivered-To','X-To','To'] as $key){
            if(preg_match_all('/^'.preg_quote($key,'/').':\s*(.+)$/im',$h,$ms)){
                foreach($ms[1] as $v)foreach($this->extractEmails($v) as $e){
                    $le=strtolower($e);
                    if(isset($transport[$le]))continue;
                    return['',$e];
                }
            }
        }

        // Last fallback for providers that only expose the original address
        // inside the message body/footer (e.g. "This message was emailed to").
        if(preg_match('/(?:emailed|mailed|sent)\s+to\s+[<\[]?([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i',$body,$m)){
            $e=strtolower($m[1]);
            if(!isset($transport[$e])&&filter_var($e,FILTER_VALIDATE_EMAIL))return['',$e];
        }
        return['',''];
    }
    private function extractEmails(string $v):array{$out=[];if(preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',$v,$m))foreach($m[0] as $e){$e=strtolower(trim($e," \t<>\"'"));if(filter_var($e,FILTER_VALIDATE_EMAIL))$out[]=$e;}return array_values(array_unique($out));}
    private function bodyParts(object $part,string $prefix,int &$visited): array {
        if (++$visited>512 || substr_count($prefix,'.')>20) throw new LengthException('MIME nesting or part count exceeds the reader limit.');
        if (strtoupper($part->disposition??'')==='ATTACHMENT' || (int)$part->type===2) return [];
        foreach (array_merge($part->parameters??[],$part->dparameters??[]) as $param) {
            if (in_array(strtolower($param->attribute),['filename','name'],true)) return [];
        }
        $sub=strtoupper($part->subtype??'');
        if ((int)$part->type===0 && in_array($sub,['PLAIN','HTML'],true)) {
            return [$sub=>[$prefix?:'1',$part]];
        }
        if ((int)$part->type!==1 || empty($part->parts)) return [];
        $result=[];
        $rootId='';
        if ($sub==='RELATED') foreach ($part->parameters??[] as $param) {
            if (strtolower($param->attribute)==='start') $rootId=trim($param->value,'<>');
        }
        foreach ($part->parts as $i=>$child) {
            if ($sub==='RELATED' && ($rootId!=='' ? trim($child->id??'','<>')!==$rootId : $i!==0)) continue;
            $section=($prefix===''?'':$prefix.'.').($i+1);
            $parts=$this->bodyParts($child,$section,$visited);
            if (!$parts) continue;
            if ($sub!=='ALTERNATIVE') return $parts;
            $result=array_replace($result,$parts);
        }
        return $result;
    }
    private function bodies(int $uid,bool $summary): array {
        $structure=imap_fetchstructure($this->imap,$uid,FT_UID);
        if (!$structure) throw new RuntimeException('Message structure unavailable.');
        $visited=0;
        try { $parts=$this->bodyParts($structure,'',$visited); }
        catch (LengthException $e) { return ['PLAIN'=>'[Message exceeds MIME complexity limit.]']; }
        $result=[];
        foreach (['PLAIN','HTML'] as $kind) {
            if (!isset($parts[$kind])) continue;
            [$section,$part]=$parts[$kind];
            if (!isset($part->bytes) || (int)$part->bytes>2097152) continue;
            $data=imap_fetchbody($this->imap,$uid,$section,FT_UID|FT_PEEK);
            if ($data===false || ($data==='' && $part->bytes>0)) throw new RuntimeException('Message part unavailable.');
            $body=$this->toUtf8($this->decodeBody($data,(int)$part->encoding),$this->partCharset($part));
            if (strlen($body)>2097152) continue;
            $result[$kind]=$body;
            if ($summary && $body!=='') break;
        }
        if (!$result && $parts) $result['PLAIN']='[Text exceeds the preview limit or has no declared size.]';
        return $result;
    }
    private function text(int $uid): string {
        $parts=$this->bodies($uid,true);
        return ($parts['PLAIN']??'')!==''?$parts['PLAIN']:trim(html_entity_decode(strip_tags($parts['HTML']??''),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    }
    private function decodeBody(string $data,int $encoding): string {
        if ($encoding===3) {
            $decoded=base64_decode($data,true);
            return $decoded===false?'[Invalid Base64 message part.]':$decoded;
        }
        return $encoding===4?quoted_printable_decode($data):$data;
    }
    private function partCharset(object $p):string{foreach(['parameters','dparameters'] as $prop)foreach(($p->{$prop}??[]) as $x)if(strtolower((string)($x->attribute??''))==='charset')return(string)($x->value??'UTF-8');return'UTF-8';}
    private function toUtf8(string $text,string $charset): string {
        $charset=trim($charset," \t\r\n\"'");
        try { return mb_convert_encoding($text,'UTF-8',$charset?:'UTF-8'); }
        catch (ValueError $e) { return mb_scrub($text,'UTF-8'); }
    }
    private function convertCharset(string $text,string $charset): string { return $this->toUtf8($text,$charset); }
    private function receivedDate(object $row): string {
        return !empty($row->udate)?gmdate('Y-m-d\TH:i:s\Z',(int)$row->udate):$this->normalizeDate((string)($row->date??''));
    }
    private function sanitizeInlineStyle(string $style):string {
        $allowedProps=['color','background-color','font','font-family','font-size','font-weight','font-style','line-height','text-align','text-decoration','margin','margin-top','margin-right','margin-bottom','margin-left','padding','padding-top','padding-right','padding-bottom','padding-left','border','border-top','border-right','border-bottom','border-left','border-color','border-width','border-style','border-radius','border-collapse','width','max-width','min-width','height','max-height','display','vertical-align','white-space','word-break','overflow-wrap','letter-spacing','list-style','list-style-type'];
        $clean=[];
        foreach(explode(';',$style) as $decl){
            $parts=explode(':',$decl,2);
            if(count($parts)!==2)continue;
            $prop=strtolower(trim($parts[0]));
            $val=trim($parts[1]);
            if($prop===''||$val===''||!in_array($prop,$allowedProps,true))continue;
            if(preg_match('/(?:url\s*\(|expression\s*\(|@import|javascript:|vbscript:|behavior\s*:|-moz-binding|\\\\)/i',$val))continue;
            $clean[]=$prop.':'.$val;
        }
        return implode(';',$clean);
    }
    private function sanitizeHtml(string $html):string {
        $this->renderChannel=bin2hex(random_bytes(24));
        if(class_exists('DOMDocument')){
            $previous=libxml_use_internal_errors(true);
            $doc=new DOMDocument('1.0','UTF-8');
            $doc->loadHTML('<?xml encoding="UTF-8"><!doctype html><html><body>'.$html.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            libxml_clear_errors();libxml_use_internal_errors($previous);
            $allowed=['div','span','p','br','hr','a','img','table','thead','tbody','tfoot','tr','td','th','col','colgroup','h1','h2','h3','h4','h5','h6','strong','b','em','i','u','s','small','font','center','blockquote','pre','code','ul','ol','li','dl','dt','dd','sup','sub'];
            $structural=['html','head','body'];
            $attributes=['style','class','title','alt','width','height','align','valign','bgcolor','color','face','size','border','cellpadding','cellspacing','colspan','rowspan','dir','lang','role'];
            foreach(iterator_to_array($doc->getElementsByTagName('*')) as $element){
                $tag=strtolower($element->tagName);
                if(in_array($tag,$structural,true))continue;
                if(!in_array($tag,$allowed,true)){$element->parentNode?->removeChild($element);continue;}
                foreach(iterator_to_array($element->attributes) as $attribute){
                    $name=strtolower($attribute->name);
                    if(!in_array($name,$attributes,true)&&!($tag==='a'&&$name==='href')&&!($tag==='img'&&$name==='src')){$element->removeAttributeNode($attribute);continue;}
                    if($name==='style'){
                        $safeStyle=$this->sanitizeInlineStyle($attribute->value);
                        if($safeStyle==='')$element->removeAttributeNode($attribute);
                        else $element->setAttribute('style',$safeStyle);
                    }
                }
                if($tag==='a'){
                    $url=trim($element->getAttribute('href'));
                    $scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));
                    $valid=in_array($scheme,['http','https'],true)&&filter_var($url,FILTER_VALIDATE_URL)&&!preg_match('/[\x00-\x20\x7f]/',$url);
                    if($valid){$element->setAttribute('target','_blank');$element->setAttribute('rel','noopener noreferrer');}
                    else $element->removeAttribute('href');
                }
                if($tag==='img'&&!preg_match('~^data:image/(?:png|jpeg|gif|webp);base64,[a-z0-9+/=\s]+$~i',$element->getAttribute('src'))){
                    $label=$doc->createElement('span');$label->setAttribute('style','font:12px sans-serif;color:#64748b;');
                    $label->appendChild($doc->createTextNode($element->getAttribute('alt')));$element->parentNode?->replaceChild($label,$element);
                }
            }
            $content='';
            $body=$doc->getElementsByTagName('body')->item(0);
            if($body)foreach($body->childNodes as $node)$content.=$doc->saveHTML($node);
        }else{
            // Fail closed when DOM is unavailable. Never trust raw email HTML.
            $content='<pre style="white-space:pre-wrap">'.htmlspecialchars(strip_tags($html),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</pre>';
        }
        $nonce=$this->renderChannel;
        $policy="default-src 'none'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none';";
        $bridge=self::BRIDGE_SCRIPT;
        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="'.htmlspecialchars($policy,ENT_QUOTES,'UTF-8').'"><meta name="referrer" content="no-referrer"><style>html,body{margin:0!important;padding:0!important;height:auto!important;min-height:0!important;overflow:hidden!important}body{display:flow-root;overflow-wrap:anywhere}img,table{max-width:100%}img{height:auto}html[data-mail-theme=dark],html[data-mail-theme=dark] body,html[data-mail-theme=dark] :is(table,tbody,tr,td,th,div,section){background-color:#121215!important;color:#FAFAFA!important;border-color:#27272A!important}html[data-mail-theme=dark] :is(p,span,h1,h2,h3,h4,h5,h6,strong,small,li){color:#FAFAFA!important}html[data-mail-theme=dark] a{color:#A3E635!important}html[data-mail-theme=light],html[data-mail-theme=light] body{background-color:#FFFFFF!important;color:#0F172A}</style></head><body>'.$content.'<script nonce="'.$nonce.'">'.$bridge.'</script></body></html>';
    }
    private function decode(string $v):string{if($v==='')return'';$p=@imap_mime_header_decode($v);if(!$p)return mb_scrub($v,'UTF-8');$o='';foreach($p as $x){$t=(string)$x->text;$c=strtoupper((string)($x->charset??'DEFAULT'));if($c!=='DEFAULT'&&$c!=='UTF-8'&&function_exists('mb_convert_encoding')){$y=$this->convertCharset($t,$c);if($y!==false)$t=$y;}$o.=$t;}return mb_scrub(trim($o),'UTF-8');}
    private function address(string $value): array {
        foreach (imap_rfc822_parse_adrlist($value,'')?:[] as $address) {
            $email=($address->mailbox??'').'@'.($address->host??'');
            if (filter_var($email,FILTER_VALIDATE_EMAIL)) return [(string)($address->personal??''),$email];
        }
        return ['',trim($value)];
    }
    private function preview(string $v):string{$v=preg_replace('/\s+/',' ',trim($v))??'';return function_exists('mb_substr')?mb_substr($v,0,220):substr($v,0,220);}
    private function normalizeDate(string $raw):string{try{return(new DateTimeImmutable($raw))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');}catch(Throwable $e){return gmdate('Y-m-d\TH:i:s\Z');}}
}
