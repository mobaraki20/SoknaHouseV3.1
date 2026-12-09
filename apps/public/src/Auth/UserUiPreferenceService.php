<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Auth;
use PDO;
final class UserUiPreferenceService
{
    private const GROUPS=['daily','operations','guest','management'];
    public function __construct(private readonly PDO $pdo){}
    public function forUserContext(array $user): array{return $this->forIdentity((string)($user['installation_id']??''),(string)($user['projection_id']??''));}
    public function forIdentity(string $installationId,string $projectionId): array
    {
        $installationId=trim($installationId);$projectionId=trim($projectionId);if($installationId===''||$projectionId==='')return [];
        $q=$this->pdo->prepare('SELECT preferences_json FROM public_user_ui_preferences WHERE installation_id=? AND projection_id=? LIMIT 1');$q->execute([$installationId,$projectionId]);$raw=$q->fetchColumn();
        if($raw===false)return [];$decoded=json_decode((string)$raw,true);return is_array($decoded)?$this->normalize($decoded):[];
    }
    public function forInstallation(string $installationId,array $projectionIds): array
    {
        $projectionIds=array_values(array_unique(array_filter(array_map('strval',$projectionIds),static fn(string $v):bool=>trim($v)!=='')));if(trim($installationId)===''||$projectionIds===[])return [];
        $marks=implode(',',array_fill(0,count($projectionIds),'?'));$q=$this->pdo->prepare('SELECT projection_id,preferences_json FROM public_user_ui_preferences WHERE installation_id=? AND projection_id IN ('.$marks.')');$q->execute(array_merge([$installationId],$projectionIds));$out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$d=json_decode((string)($row['preferences_json']??''),true);$out[(string)$row['projection_id']]=is_array($d)?$this->normalize($d):[];}return $out;
    }
    public function savePatch(string $installationId,string $projectionId,array $patch): array
    {
        $installationId=trim($installationId);$projectionId=trim($projectionId);if($installationId===''||$projectionId==='')throw new \InvalidArgumentException('identity_required');
        $valid=$this->normalize($patch);if($valid===[])return $this->forIdentity($installationId,$projectionId);
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $this->pdo->prepare('INSERT INTO public_user_ui_preferences(installation_id,projection_id,preferences_json) VALUES(?,?,?) ON DUPLICATE KEY UPDATE projection_id=projection_id')->execute([$installationId,$projectionId,'{}']);
            $q=$this->pdo->prepare('SELECT preferences_json FROM public_user_ui_preferences WHERE installation_id=? AND projection_id=? FOR UPDATE');$q->execute([$installationId,$projectionId]);
            $raw=$q->fetchColumn();if($raw===false)throw new \RuntimeException('preference_row_missing');
            $decoded=json_decode((string)$raw,true);$current=is_array($decoded)?$this->normalize($decoded):[];
            foreach($valid as $key=>$value)$current[$key]=$value;
            $json=json_encode($current,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $this->pdo->prepare('UPDATE public_user_ui_preferences SET preferences_json=?,updated_at=CURRENT_TIMESTAMP WHERE installation_id=? AND projection_id=?')->execute([$json,$installationId,$projectionId]);
            if($ownsTransaction)$this->pdo->commit();return $current;
        }catch(\Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private function normalize(array $input): array
    {
        $out=[];$theme=(string)($input['theme']??'');if(in_array($theme,['light','dark','system'],true))$out['theme']=$theme;
        if(array_key_exists('nav_compact',$input)){$compact=filter_var($input['nav_compact'],FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);if($compact!==null)$out['nav_compact']=$compact;}
        if(is_array($input['nav_groups']??null)){$groups=[];foreach($input['nav_groups'] as $g){$g=(string)$g;if(in_array($g,self::GROUPS,true)&&!in_array($g,$groups,true))$groups[]=$g;}$out['nav_groups']=$groups;}
        $sort=(string)($input['hall_sort']??'');if(in_array($sort,['number','time'],true))$out['hall_sort']=$sort;
        $density=(string)($input['hall_density']??'');if(in_array($density,['normal','compact','overview'],true))$out['hall_density']=$density;

        // Named report views belong to this authenticated user / projection on the server.
        // No report data, access rights or monetary figures are saved in a view.
        if(array_key_exists('report_views',$input) && is_array($input['report_views'])){
            $views=[];$names=[];
            foreach($input['report_views'] as $row){
                if(!is_array($row))continue;
                if(!is_string($row['name']??null))continue;
                $name=preg_replace('/\s+/u',' ',trim($row['name']));
                if(!is_string($name)||preg_match('/^.{1,48}$/us',$name)!==1)continue;
                $section=is_string($row['section']??null)?$row['section']:'';
                if(!in_array($section,['overview','operations','inventory','margin','financial','activity','tenders','trends','item-sales','invoices'],true))continue;
                $from=is_string($row['from']??null)?$row['from']:'';$to=is_string($row['to']??null)?$row['to']:'';
                $validDate=static function(string $v):bool{
                    if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)!==1)return false;
                    $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);
                    return $d instanceof \DateTimeImmutable && $d->format('Y-m-d')===$v;
                };
                if(!$validDate($from)||!$validDate($to)||$from>$to)continue;
                if((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>3660)continue;
                if(isset($names[$name]))continue;
                $names[$name]=true;
                $selected=[];
                if(is_array($row['items']??null))foreach($row['items'] as $item){
                    if(!is_array($item))continue;
                    $id=filter_var($item['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    $label=preg_replace('/\s+/u',' ',trim((string)($item['name']??'')));
                    if($id===false||!is_string($label)||preg_match('/^.{1,80}$/us',$label)!==1||isset($selected[$id]))continue;
                    $selected[$id]=['id'=>(int)$id,'name'=>$label];
                    if(count($selected)>=30)break;
                }
                $filters=[];$rawFilters=is_array($row['filters']??null)?$row['filters']:[];
                foreach(['category_id','family_id','activity_actor_id'] as $key){
                    $val=filter_var($rawFilters[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if($val!==false)$filters[$key]=(int)$val;
                }
                foreach(['keyword'=>60,'activity_family'=>36,'activity_q'=>120] as $key=>$max){
                    $raw=$rawFilters[$key]??null;if(!is_string($raw))continue;
                    $val=$key==='keyword'?trim($raw):preg_replace('/\s+/u',' ',trim($raw));
                    if(is_string($val)&&$val!==''&&preg_match('/^.{1,'.$max.'}$/us',$val)===1)$filters[$key]=$val;
                }
                $mode=$rawFilters['item_sales_mode']??null;
                if(is_string($mode)&&in_array($mode,['none','individual','category','family','keyword'],true))$filters['item_sales_mode']=$mode;
                $views[]=['name'=>$name,'from'=>$from,'to'=>$to,'section'=>$section,'items'=>array_values($selected),'filters'=>$filters];
                if(count($views)>=12)break;
            }
            $out['report_views']=$views;
        }

        // User-defined analytical groups are not menu categories or report cache.
        // Only immutable product IDs are authoritative when later requesting sales.
        if(array_key_exists('analytic_groups',$input) && is_array($input['analytic_groups'])){
            $defined=[];$names=[];
            foreach($input['analytic_groups'] as $group){
                if(!is_array($group)||!is_string($group['name']??null)||!is_array($group['items']??null))continue;
                $name=preg_replace('/\s+/u',' ',trim($group['name']));
                if(!is_string($name)||preg_match('/^.{1,48}$/us',$name)!==1||isset($names[$name]))continue;
                $items=[];
                foreach($group['items'] as $item){
                    if(!is_array($item))continue;
                    $id=filter_var($item['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    $label=$item['name']??null;
                    if($id===false||!is_string($label)||preg_match('/^.{1,80}$/us',trim($label))!==1||isset($items[(int)$id]))continue;
                    $items[(int)$id]=['id'=>(int)$id,'name'=>trim($label)];
                    if(count($items)>=30)break;
                }
                if(!$items)continue;
                $names[$name]=true;
                $defined[]=['name'=>$name,'items'=>array_values($items)];
                if(count($defined)>=12)break;
            }
            $out['analytic_groups']=$defined;
        }
        return $out;
    }
}
