<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/apps/local/bootstrap.php';
final class HistoryFakeStatement extends PDOStatement {
    public function __construct(private array $rows=[], private mixed $column=null) {}
    public function execute(?array $params=null): bool{return true;}
    public function fetchColumn(int $column=0): mixed{return $this->column;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array{return $this->rows;}
}
final class HistoryFakePdo extends PDO {
    public function __construct(private bool $failEligibility) {}
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        if(str_contains($query,'SELECT COUNT(*)'))return new HistoryFakeStatement([],1);
        if(str_contains($query,'GROUP_CONCAT'))return new HistoryFakeStatement([[
            'id'=>17,'public_code'=>'SC-17','consumer_personnel_id'=>4,'recorded_by_user_id'=>2,
            'consumer_name_snapshot'=>'Test Person','recorder_name'=>'Manager','menu_value_amount'=>1000,
            'benefit_amount'=>0,'discount_amount'=>0,'payable_amount'=>1000,'known_cost_amount'=>400,
            'business_date'=>'2026-12-27','business_shift_key'=>'day','created_at'=>'2026-12-27 08:00:00',
            'status'=>'posted','correction_id'=>null,'disposition'=>null,'corrected_payable_amount'=>1000,
            'active_personnel'=>1,'later_dependency'=>0,'items_summary'=>'Tea × 1'
        ]]);
        if(str_contains($query,'valid_order')){
            if($this->failEligibility)throw new RuntimeException('Simulated optional eligibility schema mismatch');
            return new HistoryFakeStatement([[
                'id'=>17,'valid_order'=>1,'preparation_claimed'=>0,
                'preparation_uncertain'=>0,'external_settlement'=>0
            ]]);
        }
        throw new RuntimeException('Unexpected query in test');
    }
}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sokna-history-isolation-'.getmypid();
$make=static fn(string $class)=>(new ReflectionClass($class))->newInstanceWithoutConstructor();
$run=static function(bool $fail,string $dataRoot)use($make):array{
    $service=new Sokna\Local\Domain\StaffConsumption\StaffConsumptionWorkspaceService(
        new HistoryFakePdo($fail),
        $make(Sokna\Local\Core\PdoIdentityRepository::class),
        $make(Sokna\Local\Core\Capabilities::class),
        $make(Sokna\Local\Domain\StaffConsumption\PersonnelRepository::class),
        $make(Sokna\Local\Domain\StaffConsumption\StaffConsumptionFoundationService::class),
        $make(Sokna\Local\Domain\Orders\OrderCatalogService::class),
        $make(Sokna\Local\Domain\StaffConsumption\StaffBenefitCalculationService::class),
        new Sokna\Local\Core\Observability($dataRoot)
    );
    $method=new ReflectionMethod($service,'historyPage');$method->setAccessible(true);
    return $method->invoke($service,null,30);
};
$failed=$run(true,$root.'-failed');$row=$failed['rows'][0]??[];
if(count($failed['rows'])!==1||($failed['pagination']['total']??null)!==1)throw new RuntimeException('History rows/count lost after eligibility failure');
if(($row['void_precheck']??null)!=='eligibility_unavailable'||($row['preparation_state']??null)!=='unknown')throw new RuntimeException('Eligibility failure did not fail closed');
if(($row['correction_review']??null)!==true)throw new RuntimeException('Correction review flag was not preserved');
$log=glob($root.'-failed/logs/sokna-*.jsonl')[0]??null;
if(!$log||!str_contains((string)file_get_contents($log),'staff_consumption.history_eligibility_failed'))throw new RuntimeException('Structured eligibility diagnostic missing');
$passed=$run(false,$root.'-passed');$row=$passed['rows'][0]??[];
if(($row['void_precheck']??null)!=='review_required'||($row['preparation_state']??null)!=='no_dispatch_evidence')throw new RuntimeException('Successful eligibility result changed');
echo "PASS history remains readable on optional eligibility failure; void remains fail-closed; structured diagnostic recorded; normal eligibility path preserved\n";
