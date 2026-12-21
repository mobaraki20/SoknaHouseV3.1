<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\StaffConsumption;

use PDO;

final class StaffBenefitRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function dailyUsage(int $personnelId,string $businessDate): array
    {
        // Posting already owns the personnel row lock. A locking read avoids an
        // earlier repeatable-read snapshot after a concurrent posting commits.
        $q=$this->pdo->prepare("SELECT calculation_snapshot_json FROM staff_consumptions WHERE consumer_personnel_id=? AND business_date=? AND status='posted' ORDER BY id".($this->pdo->inTransaction()?' FOR UPDATE':''));
        $q->execute([$personnelId,$businessDate]);$usage=[];
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){
            $snapshot=json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
            if(!is_array($snapshot['lines']??null))throw new StaffConsumptionException('benefit_history_invalid','سابقه مصرف برای محاسبه سهمیه معتبر نیست.',500);
            foreach($snapshot['lines'] as $line){
                $alloc=$line['daily_allocations']??[['quantity'=>$line['quantity']??0,'benefit_amount'=>$line['benefit_amount']??0,'resolution'=>$line['benefit_resolution']??[]]];
                foreach($alloc as $a){$r=$a['resolution']??[];$id=(int)($r['source_id']??0);$qty=(int)($a['quantity']??0);if(($r['source']??'')!=='policy_rule'||$id<1)continue;
                    if($qty<1)throw new StaffConsumptionException('benefit_history_invalid','سابقه تعداد سهمیه معتبر نیست.',500);
                    $usage[$id]['units']=($usage[$id]['units']??0)+$qty;$usage[$id]['benefited_units']=($usage[$id]['benefited_units']??0)+((int)($a['benefit_amount']??0)>0?$qty:0);
                }
            }
        }
        return $usage;
    }

    public function policyById(int $policyId): ?array
    {
        if ($policyId < 1) return null;
        $stmt = $this->pdo->prepare('SELECT * FROM staff_benefit_policies WHERE id=? LIMIT 1');
        $stmt->execute([$policyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function profileForPersonnel(int $personnelId): ?array
    {
        if ($personnelId < 1) return null;
        $stmt = $this->pdo->prepare('SELECT * FROM staff_benefit_profiles WHERE personnel_id=? LIMIT 1');
        $stmt->execute([$personnelId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function activeProfileForPersonnelAt(int $personnelId, string $date): ?array
    {
        if ($personnelId < 1) return null;
        $stmt=$this->pdo->prepare("SELECT * FROM staff_benefit_profiles WHERE personnel_id=? AND active=1 AND (valid_from IS NULL OR valid_from<=?) AND (valid_until IS NULL OR valid_until>=?) LIMIT 1");
        $stmt->execute([$personnelId,$date,$date]);
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    public function defaultActivePolicy(): ?array
    {
        $row=$this->pdo->query('SELECT * FROM staff_benefit_policies WHERE active=1 AND is_default=1 ORDER BY priority,id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    /** @return list<array> */
    public function activeRulesForPolicy(int $policyId): array
    {
        if($policyId<1)return [];
        $stmt=$this->pdo->prepare('SELECT * FROM staff_benefit_policy_rules WHERE policy_id=? AND active=1 ORDER BY priority,id');
        $stmt->execute([$policyId]);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC),'is_array'));
    }

    /** @return list<array> */
    public function activeOverridesForPersonnelAt(int $personnelId,string $dateTime): array
    {
        if($personnelId<1)return [];
        $stmt=$this->pdo->prepare("SELECT * FROM staff_benefit_overrides WHERE personnel_id=? AND active=1 AND (valid_from IS NULL OR valid_from<=?) AND (valid_until IS NULL OR valid_until>=?) ORDER BY valid_from DESC,id DESC");
        $stmt->execute([$personnelId,$dateTime,$dateTime]);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC),'is_array'));
    }
}
