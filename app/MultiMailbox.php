<?php
declare(strict_types=1);
final class MultiMailbox {
    private static function probe(int $id,bool $force,int $interval): bool {
        $key='account_'.$id.'_';
        if ((int)Database::getSetting($key.'retry_at','0')>time()) return false;
        if (!$force && time()-(int)Database::getSetting($key.'last_sync','0')<$interval) return true;
        try { $lock=MailboxRegistry::acquire($id); }
        catch (RuntimeException $e) { return (int)Database::getSetting($key.'last_sync','0')>0; }
        try {
            if ((int)Database::getSetting($key.'retry_at','0')>time()) return false;
            if (!$force && time()-(int)Database::getSetting($key.'last_sync','0')<$interval) return true;
            $service=new MailService(true,$id);
            $unseen=$service->syncLocked($force);
            Database::setSetting($key.'server_unseen',(string)$unseen);
            Database::setSetting($key.'retry_at','0');
            Database::setSetting($key.'failures','0');
            return true;
        } catch (Throwable $e) {
            $failures=min(6,(int)Database::getSetting($key.'failures','0')+1);
            $delay=$e->getCode()===401?300:min(300,5*(2**$failures));
            Database::setSetting($key.'failures',(string)$failures);
            Database::setSetting($key.'retry_at',(string)(time()+$delay+random_int(0,5)));
            error_log('PrivateMail: sync deferred for account '.$id);
            return false;
        } finally {
            if (isset($service)) $service->close();
            MailboxRegistry::release($lock);
        }
    }
    private static function probeSelected(bool $force): bool {
        $ids=MailboxRegistry::selectedIds();
        if (!$ids) return true;
        $last=(int)Database::getSetting('probe_account_turn','0');
        $ordered=array_merge(array_filter($ids,fn($id)=>$id>$last),array_filter($ids,fn($id)=>$id<=$last));
        $interval=(int)Database::getSetting('refresh_interval','0')?:SYNC_INTERVAL_SECONDS;
        $start=microtime(true);
        $fresh=true;
        foreach ($ordered as $id) {
            if (microtime(true)-$start>=8) return false;
            $fresh=self::probe($id,$force,max(10,$interval)) && $fresh;
            if (count($ids)>1) Database::setSetting('probe_account_turn',(string)$id);
        }
        return $fresh;
    }
    public static function synchronize(bool $force=false): void {
        if (!self::probeSelected($force)) throw new RuntimeException('Some mailboxes are pending or unavailable. Showing cached mail.');
    }
    public static function status(): array {
        $fresh=self::probeSelected(false);
        $serverUnread=0;
        foreach (MailboxRegistry::selectedIds() as $id) {
            $cached=Database::getSetting('account_'.$id.'_server_unseen',null);
            if ($cached===null) {
                $q=Database::connection()->prepare('SELECT COUNT(*) FROM messages WHERE account_id=? AND is_read=0');
                $q->execute([$id]);
                $cached=$q->fetchColumn();
            }
            $serverUnread+=(int)$cached;
        }
        return ['latest_id'=>Database::latestSelectedId(),'unread_count'=>$serverUnread,'cached_unread_count'=>Database::unreadSelected(),'revision'=>Database::mailRevision(),'stale'=>!$fresh];
    }
    public static function historyComplete():bool {
        foreach (MailboxRegistry::selectedIds() as $id) if (Database::getSetting('account_'.$id.'_history_complete','0')!=='1') return false;
        return true;
    }
    public static function backfillOlder():void {
        $ids=array_values(array_filter(MailboxRegistry::selectedIds(),fn($id)=>Database::getSetting('account_'.$id.'_history_complete','0')!=='1'));
        if (!$ids) return;
        $after=(int)Database::getSetting('history_account_turn','0');
        $id=$ids[0];
        foreach ($ids as $candidate) if ($candidate>$after) { $id=$candidate; break; }
        Database::setSetting('history_account_turn',(string)$id);
        if ((int)Database::getSetting('account_'.$id.'_retry_at','0')>time()) throw new RuntimeException('Mailbox retry pending.');
        $lock=MailboxRegistry::acquire($id);
        try {
            $service=new MailService(true,$id);
            $service->backfillLocked();
        } finally {
            if (isset($service)) $service->close();
            MailboxRegistry::release($lock);
        }
    }
}
