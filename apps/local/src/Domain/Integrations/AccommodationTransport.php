<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Integrations;

use Sokna\Local\Core\Config;

final class AccommodationTransport
{
    public function __construct(private readonly Config $config,private readonly ?\Closure $override=null,private readonly ?string $configPath=null) {}

    private ?Config $lockedConfig=null;

    /** Hold the shared configuration lock through transfer admission and any remote mutation. */
    public function withEnabled(callable $operation): mixed
    {
        if($this->configPath===null){if(!$this->enabled())throw new IntegrationException('integration_disabled','اتصال اقامتگاه غیرفعال است.',409);return $operation();}
        $h=@fopen($this->configPath.'.write.lock','c+');
        if(!is_resource($h)||!@flock($h,LOCK_SH)){if(is_resource($h))@fclose($h);throw new IntegrationException('config_lock_failed','قفل تنظیمات سامانه در دسترس نیست.',503);}
        try{
            $raw=require $this->configPath;if(!is_array($raw))throw new IntegrationException('config_unavailable','تنظیمات سامانه معتبر نیست.',503);
            $this->lockedConfig=Config::fromArray($raw);
            if(!$this->enabled())throw new IntegrationException('integration_disabled','اتصال اقامتگاه غیرفعال است.',409);
            if($this->lockedConfig->string('integrations.accommodation.base_url','')===''||$this->lockedConfig->string('integrations.accommodation.api_key',$this->lockedConfig->string('integrations.accommodation.secret',''))==='')throw new IntegrationException('accommodation_not_configured','تنظیمات اتصال اقامتگاه کامل نیست.',409);
            return $operation();
        }finally{$this->lockedConfig=null;@flock($h,LOCK_UN);@fclose($h);}
    }

    public function enabled(): bool{return (bool)($this->lockedConfig??$this->config)->get('integrations.accommodation.enabled',false);}

    public function reservation(string $code): array{return $this->request('reservation','GET',['reservation_code'=>$code],7);}
    public function charge(array $payload): array{return $this->request('charge','POST',$payload,10);}
    public function void(array $payload): array{return $this->request('void','POST',$payload,10);}
    public function search(string $query): array{return $this->withEnabled(fn():array=>$this->request('search','GET',['query'=>$query],7));}
    /** The probe must describe the exact saved configuration shown to the operator. */
    public function testConnection(string $expectedBase,string $expectedFingerprint): array
    {
        return $this->withEnabled(function() use ($expectedBase,$expectedFingerprint): array {
            $config=$this->lockedConfig??$this->config;
            $base=$config->string('integrations.accommodation.base_url','');
            $key=$config->string('integrations.accommodation.api_key',$config->string('integrations.accommodation.secret',''));
            $fingerprint=$key!==''?substr(hash('sha256',$key),0,12):'';
            if($base===''||$fingerprint===''||$expectedBase!==$base||!hash_equals($fingerprint,$expectedFingerprint))
                throw new IntegrationException('accommodation_config_changed','تنظیمات اتصال تغییر کرده است؛ ابتدا وضعیت را بازخوانی کنید.',409);
            $result=$this->request('search','GET',['query'=>'__sokna_connection_probe__'],5);
            if(($result['success']??false)!==true)return $result;
            return ['success'=>true,'code'=>'connection_ok','ambiguous'=>false,'retryable'=>false,'message'=>'اتصال اقامتگاه با موفقیت تأیید شد.','checked_at'=>gmdate(DATE_ATOM),'base_url'=>$base,'key_fingerprint'=>$fingerprint];
        });
    }

    private function request(string $action,string $method,array $parameters,int $timeout,bool $requireEnabled=true): array
    {
        if($this->override!==null)return ($this->override)($action,$method,$parameters,$timeout);
        if($requireEnabled&&!$this->enabled())return ['success'=>false,'code'=>'integration_disabled','ambiguous'=>false,'retryable'=>false,'message'=>'اتصال اقامتگاه غیرفعال است.'];
        $config=$this->lockedConfig??$this->config;
        $base=rtrim($config->string('integrations.accommodation.base_url',''),'/');
        $apiKey=$config->string('integrations.accommodation.api_key',$config->string('integrations.accommodation.secret',''));
        if($base===''||$apiKey==='')throw new IntegrationException('accommodation_not_configured','تنظیمات اتصال اقامتگاه کامل نیست.',409);
        $parts=parse_url($base);$host=strtolower((string)($parts['host']??''));$scheme=strtolower((string)($parts['scheme']??''));
        if($scheme!=='https'&&!in_array($host,['localhost','127.0.0.1','::1'],true))throw new IntegrationException('insecure_endpoint','ارتباط اقامتگاه باید HTTPS باشد.',409);
        $url=preg_match('#/api\.php$#i',$base)?$base.'?action='.rawurlencode($action):$base.'/api.php?action='.rawurlencode($action);
        if($method==='GET'&&$parameters)$url.='&'.http_build_query($parameters,'','&',PHP_QUERY_RFC3986);
        $headers="Accept: application/json\r\nAuthorization: Bearer {$apiKey}\r\n";
        $options=['http'=>['method'=>$method,'timeout'=>max(2,min(15,$timeout)),'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>$headers]];
        if($method!=='GET'){$body=json_encode($parameters,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$options['http']['header'].="Content-Type: application/json\r\n";$options['http']['content']=$body;}
        $ctx=stream_context_create($options);$raw=@file_get_contents($url,false,$ctx);$meta=$http_response_header??[];$status=0;
        foreach($meta as $h)if(preg_match('#^HTTP/\S+\s+(\d{3})#i',$h,$m)){$status=(int)$m[1];break;}
        if($raw===false||$status===0)return ['success'=>false,'code'=>'transport_error','ambiguous'=>true,'retryable'=>true,'message'=>'پاسخ قطعی از اقامتگاه دریافت نشد.'];
        if($status>=300&&$status<400)return ['success'=>false,'code'=>'redirect_not_allowed','ambiguous'=>$method!=='GET','retryable'=>false,'message'=>'تغییر مسیر سرویس اقامتگاه مجاز نیست؛ نشانی مستقیم را در تنظیمات وارد کنید.'];
        $data=json_decode($raw,true);if(!is_array($data))return ['success'=>false,'code'=>'invalid_response','ambiguous'=>$method!=='GET'||$status>=500,'retryable'=>$status>=500,'message'=>'پاسخ اقامتگاه معتبر نیست.'];
        $ok=$status>=200&&$status<300&&($data['success']??$data['ok']??false)===true;
        if($ok)return ['success'=>true,'idempotent'=>(bool)($data['idempotent']??false),'transaction_id'=>(string)($data['transaction_id']??$data['data']['transaction_id']??''),'original_transaction_id'=>(string)($data['original_transaction_id']??$data['data']['original_transaction_id']??''),'tracking_id'=>(string)($data['tracking_id']??''),'payload'=>$data];
        $code=strtolower(trim((string)($data['error']??$data['code']??'')))?:($status>=500?'remote_error':'rejected');
        $ambiguous=$status>=500||in_array($code,['timeout','transport_error','unknown_result','internal_error'],true);
        return ['success'=>false,'code'=>$code,'ambiguous'=>$ambiguous,'retryable'=>$ambiguous||$status===429,'message'=>(string)($data['message']??'عملیات اقامتگاه انجام نشد.'),'tracking_id'=>(string)($data['tracking_id']??'')];
    }
}
