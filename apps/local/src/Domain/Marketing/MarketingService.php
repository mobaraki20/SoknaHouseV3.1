<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\Marketing;
use PDO;
use Throwable;
final class MarketingService
{
    public function __construct(private readonly PDO $pdo){}
    private function listSpec(string $kind): array
    {
        if($kind==='campaign')return ['marketing_campaigns','id,campaign_key,name,headline,body,target_url,status,public_visible,starts_at,ends_at,updated_at','updated_at DESC,id DESC',"CONCAT_WS(' ',name,headline,body)"];
        if($kind==='event')return ['marketing_events','id,event_key,title,description,status,public_visible,starts_at,ends_at,capacity,location_label,updated_at','starts_at DESC,id DESC',"CONCAT_WS(' ',title,description,location_label)"];
        throw new \LogicException('Unknown marketing list');
    }
    private function selectFields(string $kind): string
    {
        [$table,$fields]=$this->listSpec($kind);
        return $fields.",(SELECT a.media_key FROM guest_media_references r JOIN guest_media_assets a ON a.id=r.media_id AND a.active=1 WHERE r.owner_type='".$kind."' AND r.owner_id=CAST(".$table.".id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AND r.slot_key='cover' LIMIT 1) cover_media_key";
    }
    private function editToken(array $row): string
    {
        return hash('sha256',json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }
    private function listPage(string $kind,array $filters): array
    {
        [$table,,$order,$search]=$this->listSpec($kind);$where=[];$args=[];
        $q=trim((string)($filters[$kind.'_q']??''));
        if($q!==''){$q=$this->optional($q,200);$where[]="LOCATE(?, {$search})>0";$args[]=$q;}
        $state=(string)($filters[$kind.'_status']??'');
        if($state!==''){$where[]='status=?';$args[]=$this->choice($state,$kind==='campaign'?['draft','scheduled','active','paused','completed','archived']:['draft','scheduled','active','completed','cancelled','archived']);}
        $visible=(string)($filters[$kind.'_visible']??'');
        if($visible!==''){$where[]='public_visible=?';$args[]=$this->choice($visible,['0','1']);}
        $clause=$where?' WHERE '.implode(' AND ',$where):'';
        $count=$this->pdo->prepare("SELECT COUNT(*) FROM {$table}{$clause}");$count->execute($args);$total=(int)$count->fetchColumn();
        $size=25;$pages=max(1,(int)ceil($total/$size));$page=min($pages,max(1,(int)($filters[$kind.'_page']??1)));$offset=($page-1)*$size;
        $stmt=$this->pdo->prepare('SELECT '.$this->selectFields($kind)." FROM {$table}{$clause} ORDER BY {$order} LIMIT {$size} OFFSET {$offset}");$stmt->execute($args);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC)?:[];
        $now=(string)$this->pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        foreach($rows as &$row){$row['edit_token']=$this->editToken($row);$row['window_state']=$row['ends_at']!==null&&$row['ends_at']<=$now?'ended':($row['starts_at']!==null&&$row['starts_at']>$now?'future':'current');}unset($row);
        return ['rows'=>$rows,'page'=>['page'=>$page,'pages'=>$pages,'total'=>$total,'size'=>$size]];
    }
    public function mediaPage(array $filters=[]): array
    {
        $where=['active=1'];$args=[];
        $raw=$filters['media_q']??'';if(!is_string($raw))throw new MarketingException('invalid_text','جست‌وجوی تصویر معتبر نیست.',422);
        $query=$this->optional($raw,200)??'';
        foreach(\Sokna\Local\Search\SearchNormalizer::terms($query) as $term){
            $columns=array_map(static fn(string $column):string=>"COALESCE(".\Sokna\Local\Search\SearchNormalizer::sqlText($column).",'')",['original_name','alt_text','media_key']);
            $where[]="LOCATE(?,LOWER(CONCAT_WS(' ',".implode(',',$columns).")))>0";$args[]=$term;
        }
        $clause=' WHERE '.implode(' AND ',$where);
        $fields='media_key,original_name,alt_text,width_px,height_px,focal_x,focal_y,created_at';
        $count=$this->pdo->prepare('SELECT COUNT(*) FROM guest_media_assets'.$clause);$count->execute($args);$total=(int)$count->fetchColumn();
        $size=24;$pages=max(1,(int)ceil($total/$size));$rawPage=$filters['media_page']??1;$page=min($pages,max(1,is_scalar($rawPage)?(int)$rawPage:1));$offset=($page-1)*$size;
        $q=$this->pdo->prepare('SELECT '.$fields.' FROM guest_media_assets'.$clause." ORDER BY id DESC LIMIT {$size} OFFSET {$offset}");$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
        $selected=null;$key=is_string($filters['media_selected']??null)?trim($filters['media_selected']):'';
        if(preg_match('/^[A-Za-z0-9_-]{3,80}$/D',$key)===1){$q=$this->pdo->prepare('SELECT '.$fields.' FROM guest_media_assets WHERE active=1 AND media_key=? LIMIT 1');$q->execute([$key]);$selected=$q->fetch(PDO::FETCH_ASSOC)?:null;}
        return ['rows'=>$rows,'page'=>['page'=>$page,'pages'=>$pages,'total'=>$total,'size'=>$size],'selected'=>$selected];
    }
    public function snapshot(array $filters=[]): array
    {
        $campaigns=$this->listPage('campaign',$filters);$events=$this->listPage('event',$filters);
        return [
            'campaigns'=>$campaigns['rows'],'campaign_page'=>$campaigns['page'],
            'events'=>$events['rows'],'event_page'=>$events['page'],
            'media'=>($filters['media_mode']??'')==='lazy'?[]:($this->pdo->query("SELECT media_key,original_name,alt_text,width_px,height_px,focal_x,focal_y,created_at FROM guest_media_assets WHERE active=1 ORDER BY id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC)?:[]),
            'media_total'=>(int)$this->pdo->query('SELECT COUNT(*) FROM guest_media_assets WHERE active=1')->fetchColumn(),
        ];
    }
    private function guardEdit(string $kind,int $id,array $input): void
    {
        [$table]=$this->listSpec($kind);
        $q=$this->pdo->prepare('SELECT '.$this->selectFields($kind)." FROM {$table} WHERE id=? FOR UPDATE");$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new MarketingException('not_found','رکورد پیدا نشد.',404);
        $expected=(string)($input['edit_token']??'');
        if($expected===''||!hash_equals($this->editToken($row),$expected))throw new MarketingException('marketing_edit_conflict','اطلاعات این رکورد تغییر کرده است؛ فهرست را تازه کنید و تغییرات را دوباره بررسی کنید.',409);
    }
    public function saveCampaign(array $input,array $actor): array
    {
        $this->admin($actor);$id=max(0,(int)($input['id']??0));$name=$this->text($input['name']??'',160,'نام کمپین');$headline=$this->text($input['headline']??'',200,'عنوان کمپین');$body=$this->optional($input['body']??'',5000);$targetUrl=$this->targetUrl($input['target_url']??'');$status=$this->choice((string)($input['status']??'draft'),['draft','scheduled','active','paused','completed','archived']);$visible=!empty($input['public_visible'])?1:0;$starts=$this->date($input['starts_at']??null);$ends=$this->date($input['ends_at']??null);if($status==='scheduled'&&$starts===null)throw new MarketingException('missing_start','زمان شروع کمپین زمان‌بندی‌شده لازم است.',422);if($starts!==null&&$ends!==null&&$ends<=$starts)throw new MarketingException('invalid_window','پایان کمپین باید بعد از شروع باشد.',422);$mediaKey=$this->mediaKey($input['cover_media_key']??'');$uid=(int)$actor['id'];
        $this->pdo->beginTransaction();
        try{
            $action='marketing.campaign.save';$receipt=\Sokna\Local\Core\ManualMutationReceipt::begin($this->pdo,$uid,$action,$input,[$id,(string)($input['edit_token']??''),$name,$headline,$body,$targetUrl,$status,$visible,$starts,$ends,$mediaKey]);
            if(($receipt['result']??null)!==null){$this->pdo->commit();return $receipt['result'];}
            if($id>0){$this->guardEdit('campaign',$id,$input);$q=$this->pdo->prepare('UPDATE marketing_campaigns SET name=?,headline=?,body=?,target_url=?,status=?,public_visible=?,starts_at=?,ends_at=?,updated_by_user_id=? WHERE id=?');$q->execute([$name,$headline,$body,$targetUrl,$status,$visible,$starts,$ends,$uid,$id]);if($q->rowCount()===0&&!$this->exists('marketing_campaigns',$id))throw new MarketingException('not_found','کمپین پیدا نشد.',404);}
            else{$key='cmp_'.bin2hex(random_bytes(10));$q=$this->pdo->prepare('INSERT INTO marketing_campaigns(campaign_key,name,headline,body,target_url,status,public_visible,starts_at,ends_at,created_by_user_id,updated_by_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$key,$name,$headline,$body,$targetUrl,$status,$visible,$starts,$ends,$uid,$uid]);$id=(int)$this->pdo->lastInsertId();}
            $this->syncCoverReference('campaign',$id,$mediaKey);
            $this->audit($uid,'marketing.campaign.save','campaign',(string)$id,['status'=>$status,'public_visible'=>$visible,'cover_media_key'=>$mediaKey,'target_url'=>$targetUrl]);
            $result=['id'=>$id,'cover_media_key'=>$mediaKey,'target_url'=>$targetUrl];\Sokna\Local\Core\ManualMutationReceipt::store($this->pdo,$uid,$action,$receipt,$result);$this->pdo->commit();return $result;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function saveEvent(array $input,array $actor): array
    {
        $this->admin($actor);$id=max(0,(int)($input['id']??0));$title=$this->text($input['title']??'',180,'عنوان رویداد');$description=$this->optional($input['description']??'',5000);$status=$this->choice((string)($input['status']??'draft'),['draft','scheduled','active','completed','cancelled','archived']);$visible=!empty($input['public_visible'])?1:0;$starts=$this->date($input['starts_at']??null);if($starts===null)throw new MarketingException('missing_start','زمان شروع رویداد لازم است.',422);$ends=$this->date($input['ends_at']??null);if($ends!==null&&$ends<=$starts)throw new MarketingException('invalid_window','پایان رویداد باید بعد از شروع باشد.',422);$capacity=$this->optionalCapacity($input['capacity']??'');$location=$this->optional($input['location_label']??'',180);$mediaKey=$this->mediaKey($input['cover_media_key']??'');$uid=(int)$actor['id'];
        $this->pdo->beginTransaction();
        try{
            $action='marketing.event.save';$receipt=\Sokna\Local\Core\ManualMutationReceipt::begin($this->pdo,$uid,$action,$input,[$id,(string)($input['edit_token']??''),$title,$description,$status,$visible,$starts,$ends,$capacity,$location,$mediaKey]);
            if(($receipt['result']??null)!==null){$this->pdo->commit();return $receipt['result'];}
            if($id>0){$this->guardEdit('event',$id,$input);$q=$this->pdo->prepare('UPDATE marketing_events SET title=?,description=?,status=?,public_visible=?,starts_at=?,ends_at=?,capacity=?,location_label=?,updated_by_user_id=? WHERE id=?');$q->execute([$title,$description,$status,$visible,$starts,$ends,$capacity,$location,$uid,$id]);if($q->rowCount()===0&&!$this->exists('marketing_events',$id))throw new MarketingException('not_found','رویداد پیدا نشد.',404);}
            else{$key='evt_'.bin2hex(random_bytes(10));$q=$this->pdo->prepare('INSERT INTO marketing_events(event_key,title,description,status,public_visible,starts_at,ends_at,capacity,location_label,created_by_user_id,updated_by_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$key,$title,$description,$status,$visible,$starts,$ends,$capacity,$location,$uid,$uid]);$id=(int)$this->pdo->lastInsertId();}
            $this->syncCoverReference('event',$id,$mediaKey);
            $this->audit($uid,'marketing.event.save','event',(string)$id,['status'=>$status,'public_visible'=>$visible,'capacity'=>$capacity,'cover_media_key'=>$mediaKey]);
            $result=['id'=>$id,'cover_media_key'=>$mediaKey];\Sokna\Local\Core\ManualMutationReceipt::store($this->pdo,$uid,$action,$receipt,$result);$this->pdo->commit();return $result;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function publicFeed(): array
    {
        $campaigns=$this->pdo->query("SELECT c.campaign_key,c.headline AS name,c.headline,c.body,c.target_url,c.starts_at,c.ends_at,(SELECT a.media_key FROM guest_media_references r JOIN guest_media_assets a ON a.id=r.media_id AND a.active=1 WHERE r.owner_type='campaign' AND r.owner_id=CAST(c.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AND r.slot_key='cover' LIMIT 1) cover_media_key FROM marketing_campaigns c WHERE c.public_visible=1 AND c.status IN ('scheduled','active') AND ((c.status='active' AND c.starts_at IS NULL) OR c.starts_at<=UTC_TIMESTAMP()) AND (c.ends_at IS NULL OR c.ends_at>UTC_TIMESTAMP()) ORDER BY COALESCE(c.starts_at,'1970-01-01') DESC,c.id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC)?:[];
        $events=$this->pdo->query("SELECT e.event_key,e.title,e.description,e.starts_at,e.ends_at,e.capacity,e.location_label,(SELECT a.media_key FROM guest_media_references r JOIN guest_media_assets a ON a.id=r.media_id AND a.active=1 WHERE r.owner_type='event' AND r.owner_id=CAST(e.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AND r.slot_key='cover' LIMIT 1) cover_media_key FROM marketing_events e WHERE e.public_visible=1 AND e.status IN ('scheduled','active') AND (e.starts_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) OR e.ends_at>UTC_TIMESTAMP() OR (e.status='active' AND e.ends_at IS NULL)) AND (e.ends_at IS NULL OR e.ends_at>UTC_TIMESTAMP()) ORDER BY e.starts_at ASC,e.id ASC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC)?:[];
        foreach($campaigns as &$row){$key=trim((string)($row['cover_media_key']??''));$row['cover_image_path']=$key!==''?'media:'.$key:'';unset($row['cover_media_key']);}unset($row);
        foreach($events as &$row){$key=trim((string)($row['cover_media_key']??''));$row['cover_image_path']=$key!==''?'media:'.$key:'';unset($row['cover_media_key']);}unset($row);
        return ['campaigns'=>$campaigns,'events'=>$events];
    }
    private function syncCoverReference(string $ownerType,int $ownerId,string $mediaKey): void
    {
        if(!in_array($ownerType,['campaign','event'],true))throw new MarketingException('invalid_media_owner','نوع محتوای تصویری معتبر نیست.',422);
        $owner=(string)$ownerId;$del=$this->pdo->prepare("DELETE FROM guest_media_references WHERE owner_type=? AND owner_id=? AND slot_key='cover'");$del->execute([$ownerType,$owner]);
        if($mediaKey==='')return;
        $q=$this->pdo->prepare('SELECT id FROM guest_media_assets WHERE media_key=? AND active=1 FOR UPDATE');$q->execute([$mediaKey]);$mediaId=(int)($q->fetchColumn()?:0);if($mediaId<1)throw new MarketingException('media_not_found','تصویر انتخاب‌شده در آلبوم فعال نیست.',422);
        $ins=$this->pdo->prepare("INSERT INTO guest_media_references(media_id,owner_type,owner_id,slot_key) VALUES(?,?,?,'cover')");$ins->execute([$mediaId,$ownerType,$owner]);
    }
    private function optionalCapacity(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) && !is_int($value)) throw new MarketingException('invalid_capacity','ظرفیت رویداد باید یک عدد صحیح مثبت باشد.',422);
        $text=trim((string)$value);
        if (!preg_match('/^[0-9]{1,10}$/D',$text)) throw new MarketingException('invalid_capacity','ظرفیت رویداد باید یک عدد صحیح مثبت باشد.',422);
        $capacity=(int)$text;
        if ($capacity < 1 || $capacity > 2147483647) throw new MarketingException('invalid_capacity','ظرفیت رویداد باید یک عدد صحیح مثبت باشد.',422);
        return $capacity;
    }
    private function targetUrl(mixed $value): ?string
    {
        $value=trim((string)$value);if($value==='')return null;
        if(strlen($value)>500||preg_match('/[\\x00-\\x20\\x7f]/',$value))throw new MarketingException('invalid_target_url','پیوند کمپین معتبر نیست.',422);
        if(preg_match('/^#[A-Za-z][A-Za-z0-9._:-]{0,100}$/D',$value))return $value;
        if(str_starts_with($value,'/')&&!str_starts_with($value,'//')&&!str_contains($value,'\\'))return $value;
        $parts=parse_url($value);
        if(!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass']))throw new MarketingException('invalid_target_url','پیوند باید مسیر داخلی امن یا نشانی HTTPS باشد.',422);
        return $value;
    }
    private function mediaKey(mixed $v): string{$v=trim((string)$v);if($v==='')return '';if(preg_match('/^[A-Za-z0-9_-]{3,80}$/D',$v)!==1)throw new MarketingException('invalid_media_key','شناسه تصویر معتبر نیست.',422);return $v;}
    private function admin(array $u): void{if((string)($u['role']??'')!=='admin')throw new MarketingException('forbidden','این عملیات فقط برای مدیر فعال است.',403);}
    private function text(mixed $v,int $max,string $label): string{$v=trim((string)$v);if($v===''||!preg_match('//u',$v)||preg_match_all('/./us',$v)>$max)throw new MarketingException('invalid_text',$label.' معتبر نیست.',422);return $v;}
    private function optional(mixed $v,int $max): ?string{$v=trim((string)$v);if($v==='')return null;if(!preg_match('//u',$v)||preg_match_all('/./us',$v)>$max)throw new MarketingException('invalid_text','متن بیش از حد طولانی است.',422);return $v;}
    private function choice(string $v,array $allowed): string{if(!in_array($v,$allowed,true))throw new MarketingException('invalid_status','وضعیت معتبر نیست.',422);return $v;}
    private function date(mixed $v): ?string{$v=trim((string)$v);if($v==='')return null;try{return \Sokna\Shared\IranTime::utcDb($v);}catch(\Throwable){throw new MarketingException('invalid_date','زمان معتبر نیست.',422);}}
    private function exists(string $table,int $id): bool{$q=$this->pdo->prepare("SELECT 1 FROM {$table} WHERE id=?");$q->execute([$id]);return $q->fetchColumn()!==false;}
    private function audit(int $uid,string $action,string $type,string $id,array $details): void{$q=$this->pdo->prepare('INSERT INTO audit_log(actor_user_id,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?)');$q->execute([$uid,$action,$type,$id,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);}
}
