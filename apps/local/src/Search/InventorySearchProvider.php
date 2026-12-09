<?php
declare(strict_types=1);

namespace Sokna\Local\Search;

use Sokna\Local\UI\MoneyDisplay;
use PDO;
use Sokna\Local\Core\Auth;

final class InventorySearchProvider implements SearchProvider
{
    private const CAPS=['inventory_view','inventory_cost_view','inventory_operations','inventory_finalize','inventory_manage','preparation','shift_supervision'];
    public function __construct(private readonly PDO $pdo,private readonly Auth $auth){}
    public function search(string $query,array $user,int $limit): array
    {
        if(!$this->allowed($user))return [];$limit=max(1,min(8,$limit));$terms=SearchNormalizer::terms($query);if($terms===[])return [];
        $where=implode(' AND ',array_fill(0,count($terms),'('.SearchNormalizer::sqlText('i.name').' LIKE ? OR '.SearchNormalizer::sqlText('i.item_code').' LIKE ? OR EXISTS(SELECT 1 FROM inventory_item_aliases ia WHERE ia.inventory_item_id=i.id AND ia.active=1 AND '.SearchNormalizer::sqlText('ia.alias').' LIKE ?))'));$params=[];
        foreach($terms as $term){$like=SearchNormalizer::likeContains($term);$params[]=$like;$params[]=$like;$params[]=$like;}
        $st=$this->pdo->prepare("SELECT i.id,i.name,i.item_code,i.base_unit,i.review_status,COALESCE(b.quantity_base,0) quantity_base,CASE WHEN (SELECT setting_value FROM settings WHERE setting_key='inventory_initialized')='1' OR EXISTS(SELECT 1 FROM inventory_opening_activations a WHERE a.inventory_item_id=i.id) THEN 1 ELSE 0 END opening_counted FROM inventory_items i LEFT JOIN inventory_balances b ON b.inventory_item_id=i.id WHERE i.active=1 AND {$where} ORDER BY CASE WHEN i.name=? THEN 0 WHEN i.name LIKE ? THEN 1 ELSE 2 END,i.name LIMIT {$limit}");$st->execute([...$params,$query,SearchNormalizer::likePrefix($query)]);$out=[];
        $canBuy=(string)($user['role']??'')==='admin'||$this->auth->hasCapability('inventory_operations',$user)||$this->auth->hasCapability('inventory_manage',$user)||$this->auth->hasCapability('inventory_finalize',$user);$modules=$this->pdo->query("SELECT setting_key,setting_value FROM settings WHERE setting_key IN ('module.inventory.enabled','module.supply.enabled')")->fetchAll(PDO::FETCH_KEY_PAIR);$canBuy=$canBuy&&($modules['module.inventory.enabled']??'1')==='1'&&($modules['module.supply.enabled']??'1')==='1';
        foreach($st->fetchAll(PDO::FETCH_ASSOC) as $row){
            $id=(int)$row['id'];$actions=[['label'=>'انبار','href'=>'/operations/?tab=inventory&inventory_item='.$id]];
            if($canBuy)$actions[]=['label'=>'تأمین / خرید','href'=>'/operations/?tab=inventory&workflow=purchase&inventory_item='.$id];
            $balance=(int)$row['opening_counted']===1?'موجودی '.MoneyDisplay::number((float)$row['quantity_base'],((float)$row['quantity_base']===(float)(int)$row['quantity_base']?0:2)).' '.(match((string)$row['base_unit']){'g'=>'گرم','ml'=>'میلی‌لیتر','count'=>'عدد',default=>(string)$row['base_unit']}):'موجودی هنوز تعیین نشده است';
            $out[]=['id'=>'inventory:item:'.$id,'type'=>'inventory_item','title'=>(string)$row['name'],'subtitle'=>$balance.((string)$row['review_status']==='ready'?'':' · نیازمند بررسی'),'context'=>'انبار','actions'=>$actions,'score'=>$this->score((string)$row['name'],$query,102)];
        }
        return $out;
    }
    private function score(string $title,string $query,int $base): int{$title=SearchNormalizer::normalize($title);$query=SearchNormalizer::normalize($query);return $title===$query?$base+22:(str_starts_with($title,$query)?$base+12:$base);}
    private function allowed(array $user): bool{if((string)($user['role']??'')==='admin')return true;foreach(self::CAPS as $cap)if($this->auth->hasCapability($cap,$user))return true;return false;}
}
