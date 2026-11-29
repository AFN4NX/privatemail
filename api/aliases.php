<?php
declare(strict_types=1);
require_once __DIR__.'/../bootstrap.php';
Auth::require();

$domains=MailboxRegistry::activeDomains();

function validLocal(string $local): bool { return (bool)preg_match('/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/i',$local); }
function validDomain(string $domain,array $domains): bool { return in_array(strtolower($domain),$domains,true); }

if($_SERVER['REQUEST_METHOD']==='GET'){
    $sort=(string)($_GET['sort']??'new'); $search=trim((string)($_GET['search']??''));
    if (isset($_GET['metadata'])) Security::json(['ok'=>true,'domains'=>$domains]);
    $limit=isset($_GET['limit'])?max(1,min(100,(int)$_GET['limit'])):null;
    $offset=max(0,(int)($_GET['offset']??0));
    $items=Database::aliases($sort,$search,$limit,$offset);
    $count=Database::matchingAliases($search);
    Security::json(['ok'=>true,'domains'=>$domains,'aliases'=>$items,'count'=>$count,'total'=>Database::aliasCount(),'has_more'=>$offset+count($items)<$count]);
}
if($_SERVER['REQUEST_METHOD']!=='POST')Security::json(['ok'=>false,'error'=>'Method not allowed.'],405);
if(!Security::verifyCsrf($_POST['_csrf']??null)) Security::json(['ok'=>false,'error'=>'Security check failed. Refresh the page and try again.'],419);
$action=(string)($_POST['action']??'');
try{
    if($action==='create'){
        $domain=strtolower(trim((string)($_POST['domain']??'')));
        $local=strtolower(trim((string)($_POST['local_part']??'')));
        if(!validDomain($domain,$domains)) throw new InvalidArgumentException('Please select a valid configured domain.');
        if(!validLocal($local)||str_contains($local,'..')) throw new InvalidArgumentException('Use 1–64 letters, numbers, dots, hyphens or underscores.');
        $email=$local.'@'.$domain;
        if(Database::aliasExists($email)) throw new InvalidArgumentException('That alias already exists. Try another one.');
        $alias=Database::createAlias($email,$local,$domain);
        Security::json(['ok'=>true,'alias'=>$alias]);
    }
    if($action==='create_bulk'){
        $domain=strtolower(trim((string)($_POST['domain']??'')));
        if($domain!=='__random__'&&!validDomain($domain,$domains)) throw new InvalidArgumentException('Please select a valid configured domain.');
        $mode=(string)($_POST['mode']??'random');
        $rawItems=json_decode((string)($_POST['items']??'[]'),true);
        if(!is_array($rawItems)||count($rawItems)<2||count($rawItems)>50) throw new InvalidArgumentException('Enter between 2 and 50 addresses.');
        $items=[];$seen=[];
        if($mode==='custom'){
            $rawNames=json_decode((string)($_POST['local_parts']??'[]'),true);
            if(!is_array($rawNames)||count($rawNames)!==count($rawItems)) throw new InvalidArgumentException('Enter one custom username per address.');
            $names=array_values(array_map(fn($v)=>strtolower(trim((string)$v)),$rawNames));
            if(count(array_unique($names))!==count($names)) throw new InvalidArgumentException('Each custom username must be unique.');
            foreach($names as $i=>$name){
                if(!validLocal($name)||str_contains($name,'..')) throw new InvalidArgumentException('Each username must use 1–64 letters, numbers, dots, hyphens or underscores.');
                $row=$rawItems[$i];if(!is_array($row)) throw new InvalidArgumentException('Invalid address preview.');
                $itemDomain=strtolower(trim((string)($row['domain']??'')));
                if(!validDomain($itemDomain,$domains)||($domain!=='__random__'&&$itemDomain!==$domain)) throw new InvalidArgumentException('Each address must use a configured domain.');
                $items[]=['local'=>$name,'domain'=>$itemDomain];
            }
        }elseif($mode==='random'){
            $count=(int)($_POST['count']??0);
            if($count<2||$count>50) throw new InvalidArgumentException('Choose between 2 and 50 addresses.');
            if($count!==count($rawItems)) throw new InvalidArgumentException('The preview does not match the requested number of addresses.');
            foreach($rawItems as $row){
                if(!is_array($row)) throw new InvalidArgumentException('Invalid address preview.');
                $name=strtolower(trim((string)($row['local_part']??'')));$itemDomain=strtolower(trim((string)($row['domain']??'')));
                if(!validLocal($name)||str_contains($name,'..')) throw new InvalidArgumentException('The preview contains an invalid username.');
                if(!validDomain($itemDomain,$domains)||($domain!=='__random__'&&$itemDomain!==$domain)) throw new InvalidArgumentException('Each address must use a configured domain.');
                $items[]=['local'=>$name,'domain'=>$itemDomain];
            }
        }else throw new InvalidArgumentException('Choose random or custom usernames.');
        $created=Database::insertAliasBatch($items);
        Security::json(['ok'=>true,'aliases'=>$created]);
    }
    if($action==='delete'){
        $id=(int)($_POST['id']??0); if($id<1||!Database::deleteAlias($id)) throw new InvalidArgumentException('Alias not found.');
        Security::json(['ok'=>true]);
    }
    Security::json(['ok'=>false,'error'=>'Unknown action.'],400);
}catch(Throwable $e){ Security::json(['ok'=>false,'error'=>$e instanceof PDOException&&$e->getCode()==='23000'?'That alias already exists.':($e instanceof InvalidArgumentException?$e->getMessage():'Unable to update aliases.')],400); }
