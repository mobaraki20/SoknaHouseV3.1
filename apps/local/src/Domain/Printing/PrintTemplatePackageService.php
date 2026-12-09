<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Printing;

use PDO;

final class PrintTemplatePackageService
{
    public const FORMAT='sokna-print-template-package-v1';
    private const KINDS=['preparation','customer'];
    private const TOP_KEYS=['format','template_key','name','version','document_kind','description','template'];
    private const TEMPLATE_KEYS=['base_font_size','title_font_size','table_font_size','notes_font_size','footer_font_size','totals_font_size','settlement_font_size','meta_font_size','line_spacing','margin','show_actor','show_time','show_order_number','show_section_titles','show_prices','show_settlement_label','header_title','header_subtitle','header_subtitle_font_size','footer','merchant_card_number','design'];
    private const DESIGN_KEYS=['density','header_alignment','separator_style','item_layout','preparation_station_order','section_order','labels'];
    private const LABEL_KEYS=['adjustment','discount','note','reprint','settlement','subtotal','takeaway','tax','taxable','ticket_title','total','order','actor','description','quantity','unit_price','amount','previous','new','payment_card','pre_invoice'];
    private const PREP_SECTIONS=['status','meta','items','notes','footer'];
    private const CUSTOMER_SECTIONS=['brand','meta','items','summary','settlement','footer'];

    public function __construct(private readonly PDO $pdo){}

    public function snapshot(): array
    {
        $rows=$this->pdo->query(
            "SELECT p.id,p.template_key,p.display_name,p.version,p.document_kind,p.content_sha256,p.description,p.created_at,u.display_name created_by_name,\n".
            "       IF(a.package_id=p.id,1,0) active,a.activated_at\n".
            "FROM print_template_packages p LEFT JOIN print_template_activations a ON a.package_id=p.id AND a.document_kind=p.document_kind\n".
            "LEFT JOIN users u ON u.id=p.created_by_user_id ORDER BY p.document_kind,p.created_at DESC,p.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC)?:[];
        $active=[];foreach($rows as $row)if((int)$row['active']===1)$active[(string)$row['document_kind']]=$row;
        return ['format'=>self::FORMAT,'packages'=>$rows,'active'=>$active,'contract'=>$this->contract()];
    }

    public function import(string $raw,array $actor): array
    {
        $uid=$this->admin($actor);
        if(strlen($raw)<2||strlen($raw)>65536)throw new PrintException('print_template_package_size','بسته چاپ باید کمتر از ۶۴ کیلوبایت باشد.',413);
        try{$decoded=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new PrintException('print_template_package_json','فایل .soknaprint JSON معتبر نیست.',422);}
        if(!is_array($decoded)||array_is_list($decoded))throw new PrintException('print_template_package_shape','ساختار بسته چاپ معتبر نیست.',422);
        $package=$this->canonicalPackage($decoded);$canonical=self::json($package);$sha=hash('sha256',$canonical);
        $existing=$this->pdo->prepare('SELECT id,content_sha256 FROM print_template_packages WHERE template_key=? AND version=? LIMIT 1');
        $existing->execute([$package['template_key'],$package['version']]);$row=$existing->fetch(PDO::FETCH_ASSOC);
        if(is_array($row)){
            if(!hash_equals((string)$row['content_sha256'],$sha))throw new PrintException('print_template_version_conflict','این نسخه قبلاً با محتوای دیگری ثبت شده است.',409);
            return ['package_id'=>(int)$row['id'],'content_sha256'=>$sha,'deduplicated'=>true];
        }
        $same=$this->pdo->prepare('SELECT id FROM print_template_packages WHERE content_sha256=? LIMIT 1');$same->execute([$sha]);$sameId=$same->fetchColumn();
        if($sameId!==false)return ['package_id'=>(int)$sameId,'content_sha256'=>$sha,'deduplicated'=>true];
        $q=$this->pdo->prepare('INSERT INTO print_template_packages(template_key,display_name,version,document_kind,package_format,package_json,template_json,content_sha256,description,created_by_user_id) VALUES(?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$package['template_key'],$package['name'],$package['version'],$package['document_kind'],self::FORMAT,$canonical,self::json($package['template']),$sha,$package['description']!==''?$package['description']:null,$uid]);
        $id=(int)$this->pdo->lastInsertId();$this->audit($uid,'printing.template_imported','print_template_package',(string)$id,['template_key'=>$package['template_key'],'version'=>$package['version'],'document_kind'=>$package['document_kind'],'sha256'=>$sha]);
        return ['package_id'=>$id,'content_sha256'=>$sha,'deduplicated'=>false];
    }

    public function details(int $packageId,array $actor): array
    {
        $this->admin($actor);$row=$this->packageRow($packageId);$package=$this->decodePackage((string)$row['package_json']);
        return [
            'package_id'=>$packageId,
            'package'=>$package,
            'template'=>$package['template'],
            'suggested_version'=>$this->nextVersion((string)$row['template_key']),
            'active'=>$this->activePackageId((string)$row['document_kind'])===$packageId,
            'contract'=>$this->contract(),
        ];
    }

    public function saveVersion(int $basePackageId,array $input,array $actor): array
    {
        $uid=$this->admin($actor);$base=$this->packageRow($basePackageId);
        $package=$this->canonicalPackage([
            'format'=>self::FORMAT,
            'template_key'=>(string)$base['template_key'],
            'name'=>$input['name']??$base['display_name'],
            'version'=>$input['version']??'',
            'document_kind'=>(string)$base['document_kind'],
            'description'=>$input['description']??($base['description']??''),
            'template'=>$input['template']??null,
        ]);
        $result=$this->persistPackage($package,$uid,'printing.template_version_created',[
            'base_package_id'=>$basePackageId,'base_version'=>(string)$base['version'],
        ]);
        return $result+['base_package_id'=>$basePackageId,'suggested_next_version'=>$this->nextVersion((string)$base['template_key'])];
    }

    public function installStandard(string $kind,array $actor): array
    {
        $uid=$this->admin($actor);if(!in_array($kind,self::KINDS,true))throw new PrintException('print_template_kind','نوع قالب استاندارد معتبر نیست.',422);
        $package=$this->standardPackage($kind);
        $result=$this->persistPackage($package,$uid,'printing.template_standard_installed',['standard'=>true]);
        return $result+['document_kind'=>$kind,'standard'=>true];
    }

    public function rollback(int $packageId,array $actor): array
    {
        $uid=$this->admin($actor);$target=$this->packageRow($packageId);$kind=(string)$target['document_kind'];$activeId=$this->activePackageId($kind);
        if($activeId===$packageId)return ['package_id'=>$packageId,'document_kind'=>$kind,'version'=>(string)$target['version'],'already_active'=>true];
        $active=$activeId>0?$this->packageRow($activeId):null;
        if(is_array($active)&&(string)$active['template_key']!==(string)$target['template_key'])throw new PrintException('print_template_rollback_family','بازگردانی فقط بین نسخه‌های یک خانواده قالب انجام می‌شود.',422);
        $this->setActive($packageId,$uid,'printing.template_rolled_back',[
            'from_package_id'=>$activeId?:null,'from_version'=>is_array($active)?(string)$active['version']:null,
        ]);
        return ['package_id'=>$packageId,'document_kind'=>$kind,'version'=>(string)$target['version'],'rolled_back_from'=>$activeId?:null];
    }

    public function activate(int $packageId,array $actor): array
    {
        $uid=$this->admin($actor);$row=$this->packageRow($packageId);$this->setActive($packageId,$uid,'printing.template_activated');
        return ['package_id'=>$packageId,'document_kind'=>(string)$row['document_kind'],'version'=>(string)$row['version']];
    }

    /** Permanently remove only a non-active template version. No print history is modified. */
    public function delete(int $packageId,array $actor): array
    {
        $uid=$this->admin($actor);
        if($packageId<1)throw new PrintException('print_template_not_found','قالب چاپ پیدا نشد.',404);
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT id,template_key,display_name,version,document_kind,content_sha256 FROM print_template_packages WHERE id=? FOR UPDATE');
            $q->execute([$packageId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row))throw new PrintException('print_template_not_found','قالب چاپ پیدا نشد.',404);
            $active=$this->pdo->prepare('SELECT document_kind FROM print_template_activations WHERE package_id=? LIMIT 1 FOR UPDATE');
            $active->execute([$packageId]);
            if($active->fetchColumn()!==false)throw new PrintException('print_template_delete_active','قالب فعال را نمی‌توان حذف کرد. ابتدا قالب دیگری را فعال کنید.',409);
            $del=$this->pdo->prepare('DELETE FROM print_template_packages WHERE id=?');
            $del->execute([$packageId]);
            if($del->rowCount()!==1)throw new PrintException('print_template_delete_conflict','حذف قالب انجام نشد؛ وضعیت آن را دوباره بررسی کنید.',409);
            $this->audit($uid,'printing.template_deleted','print_template_package',(string)$packageId,[
                'template_key'=>(string)$row['template_key'],'version'=>(string)$row['version'],
                'document_kind'=>(string)$row['document_kind'],'sha256'=>(string)$row['content_sha256'],
            ]);
            $this->pdo->commit();
            return ['package_id'=>$packageId,'deleted'=>true,'document_kind'=>(string)$row['document_kind']];
        }catch(\Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($e instanceof \PDOException && (string)$e->getCode()==='23000')
                throw new PrintException('print_template_delete_referenced','این قالب هنوز در بخش دیگری استفاده می‌شود و قابل حذف نیست.',409);
            throw $e;
        }
    }

    /** The document title belongs to the installed cafe, not the Sokna demo data.
     * Keep a document's explicit historical title, and let header_title in a
     * selected print template override the renderer's fallback as before.
     */
    private function withVenueTitle(array $payload): array
    {
        if(trim((string)($payload['title']??''))!=='')return $payload;
        $query=$this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=? LIMIT 1');
        $query->execute(['cafe.name']);
        $name=trim((string)($query->fetchColumn()?:''));
        $payload['title']=$name!==''?(function_exists('mb_substr')?mb_substr($name,0,120,'UTF-8'):substr($name,0,120)):'مجموعه';
        return $payload;
    }

    public function applyActive(array $payload): array
    {
        $payload=$this->withVenueTitle($payload);
        $kind=$this->payloadKind($payload);$template=$this->activeTemplate($kind);if($template===null)return $payload;$payload['schema']='sokna-print-document-v2';$payload['template']=$template;return $payload;
    }

    public function applyPackage(array $payload,int $packageId): array
    {
        $row=$this->packageRow($packageId);$kind=$this->payloadKind($payload);if((string)$row['document_kind']!==$kind)throw new PrintException('print_template_kind_mismatch','این قالب برای نوع سند انتخاب‌شده نیست.',422);
        $payload=$this->withVenueTitle($payload);
        $payload['schema']='sokna-print-document-v2';$payload['template']=$this->decodeTemplate((string)$row['template_json']);return $payload;
    }

    public function preview(int $packageId,string $destinationKey,array $actor,string $outputFormat='pdf'): array
    {
        $this->admin($actor);$row=$this->packageRow($packageId);$kind=(string)$row['document_kind'];
        $format=strtolower(trim($outputFormat));if(!in_array($format,['pdf','png'],true))throw new PrintException('print_preview_format','فرمت پیش‌نمایش معتبر نیست.',422);
        $destination=null;$agentId=0;$paperWidth=80.0;$printableWidth=72.0;$profileLabel='پروفایل استاندارد ۸۰ میلی‌متر';
        if(trim($destinationKey)!==''){
            $destination=$this->destination($destinationKey);
            if($this->destinationKind((string)$destination['destination_type'])!==$kind)throw new PrintException('print_template_kind_mismatch','قالب و مقصد چاپ هم‌نوع نیستند.',422);
            $agentId=(int)($destination['agent_id']??0);$paperWidth=(float)$destination['paper_width_mm'];$printableWidth=(float)$destination['printable_width_mm'];$profileLabel=(string)($destination['label']??$destinationKey);
        }
        $payload=$this->applyPackage($this->fixture($kind),$packageId);
        $agent=$this->previewAgent($agentId);
        return [
            'package_id'=>$packageId,'destination_key'=>$destination!==null?$destinationKey:null,'profile_label'=>$profileLabel,
            'bridge'=>['agent_id'=>(int)$agent['id'],'agent_name'=>(string)$agent['name'],'protocol_version'=>1,'port'=>(int)$agent['bridge_port'],'pairing_id'=>(string)$agent['bridge_pairing_id'],'origin'=>(string)($agent['bridge_origin']??'')],
            'preview'=>['type'=>'print.preview','protocol_version'=>1,'revision'=>1,'session_id'=>'tpl-'.bin2hex(random_bytes(8)),'payload_json'=>self::json($payload),'paper_width_mm'=>$paperWidth,'printable_width_mm'=>$printableWidth,'dpi'=>203,'output_format'=>$format],
        ];
    }

    /** Authenticated, CSRF-gated, no-write preview of a validated draft against the actual Print Agent. */
    public function previewDraft(int $basePackageId,array $input,string $destinationKey,array $actor,string $outputFormat='pdf'): array
    {
        $this->admin($actor);
        if(strlen(self::json($input))>65536)throw new PrintException('print_template_package_size','پیش‌نویس قالب بزرگ‌تر از حد مجاز است.',413);
        $base=$this->packageRow($basePackageId);
        $draft=$this->canonicalPackage([
            'format'=>self::FORMAT,
            'template_key'=>(string)$base['template_key'],
            'name'=>$input['name']??$base['display_name'],
            'version'=>$input['version']??(string)$base['version'],
            'document_kind'=>(string)$base['document_kind'],
            'description'=>$input['description']??'',
            'template'=>$input['template']??null,
        ]);
        // preview() enforces agent pairing, destination kind and output format; it makes no write.
        $result=$this->preview($basePackageId,$destinationKey,$actor,$outputFormat);
        $fixture=json_decode($result['preview']['payload_json'],true,32,JSON_THROW_ON_ERROR);
        $fixture['template']=$draft['template'];
        $result['preview']['payload_json']=self::json($fixture);
        $result['preview']['session_id']='draft-'.bin2hex(random_bytes(8));
        $result['draft']=true;
        return $result;
    }

    private function previewAgent(int $preferredAgentId=0): array
    {
        $where='active=1 AND retired_at IS NULL AND bridge_protocol_version=1 AND bridge_port>0 AND bridge_pairing_id IS NOT NULL AND bridge_pairing_id<>\'\'';
        if($preferredAgentId>0){$q=$this->pdo->prepare('SELECT id,name,bridge_protocol_version,bridge_port,bridge_pairing_id,bridge_origin,last_heartbeat_at FROM print_agents WHERE id=? AND '.$where.' LIMIT 1');$q->execute([$preferredAgentId]);$agent=$q->fetch(PDO::FETCH_ASSOC);if(is_array($agent))return $agent;}
        $q=$this->pdo->query('SELECT id,name,bridge_protocol_version,bridge_port,bridge_pairing_id,bridge_origin,last_heartbeat_at FROM print_agents WHERE '.$where.' ORDER BY last_heartbeat_at DESC,id DESC LIMIT 1');$agent=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($agent))throw new PrintException('print_preview_bridge_unavailable','برای پیش‌نمایش، Windows Print Agent متصل و Local Preview Bridge لازم است؛ پرینتر فیزیکی لازم نیست.',409);
        return $agent;
    }

    public function packageKind(int $packageId): string{return (string)$this->packageRow($packageId)['document_kind'];}
    public function templateById(int $packageId): array{return $this->decodeTemplate((string)$this->packageRow($packageId)['template_json']);}

    public function contract(): array
    {
        return [
            'document_kinds'=>self::KINDS,
            'max_package_bytes'=>65536,
            'template_fields'=>self::TEMPLATE_KEYS,
            'design_fields'=>self::DESIGN_KEYS,
            'label_fields'=>self::LABEL_KEYS,
            'sections'=>['preparation'=>self::PREP_SECTIONS,'customer'=>self::CUSTOMER_SECTIONS],
            'ranges'=>['base_font_size'=>[18,42],'title_font_size'=>[22,60],'table_font_size'=>[24,72],'notes_font_size'=>[14,72],'header_subtitle_font_size'=>[12,60],'footer_font_size'=>[14,72],'totals_font_size'=>[14,72],'settlement_font_size'=>[14,72],'meta_font_size'=>[14,72],'line_spacing'=>[2,20],'margin'=>[2,30]],
            'choices'=>['density'=>['compact','comfortable'],'header_alignment'=>['center','right'],'separator_style'=>['solid','dashed','minimal'],'item_layout'=>['single-line','columnar','columnar-compact','columnar-notes','two-line','responsive-receipt'],'preparation_station_order'=>['default','as_ordered','bar_first','kitchen_first']],
            'standards'=>['preparation'=>['template_key'=>'sokna-standard-preparation','version'=>'1.1.0'],'customer'=>['template_key'=>'sokna-standard-customer','version'=>'1.0.0']],
            'executable_content'=>false,
            'versioning'=>'immutable',
        ];
    }

    private function persistPackage(array $package,int $uid,string $auditAction,array $auditExtra=[]): array
    {
        $canonical=self::json($package);$sha=hash('sha256',$canonical);
        $existing=$this->pdo->prepare('SELECT id,content_sha256 FROM print_template_packages WHERE template_key=? AND version=? LIMIT 1');
        $existing->execute([$package['template_key'],$package['version']]);$row=$existing->fetch(PDO::FETCH_ASSOC);
        if(is_array($row)){
            if(!hash_equals((string)$row['content_sha256'],$sha))throw new PrintException('print_template_version_conflict','این نسخه قبلاً با محتوای دیگری ثبت شده است.',409);
            return ['package_id'=>(int)$row['id'],'content_sha256'=>$sha,'deduplicated'=>true];
        }
        $same=$this->pdo->prepare('SELECT id FROM print_template_packages WHERE content_sha256=? LIMIT 1');$same->execute([$sha]);$sameId=$same->fetchColumn();
        if($sameId!==false)return ['package_id'=>(int)$sameId,'content_sha256'=>$sha,'deduplicated'=>true];
        $q=$this->pdo->prepare('INSERT INTO print_template_packages(template_key,display_name,version,document_kind,package_format,package_json,template_json,content_sha256,description,created_by_user_id) VALUES(?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$package['template_key'],$package['name'],$package['version'],$package['document_kind'],self::FORMAT,$canonical,self::json($package['template']),$sha,$package['description']!==''?$package['description']:null,$uid]);
        $id=(int)$this->pdo->lastInsertId();$this->audit($uid,$auditAction,'print_template_package',(string)$id,$auditExtra+['template_key'=>$package['template_key'],'version'=>$package['version'],'document_kind'=>$package['document_kind'],'sha256'=>$sha]);
        return ['package_id'=>$id,'content_sha256'=>$sha,'deduplicated'=>false];
    }

    private function setActive(int $packageId,int $uid,string $auditAction,array $extra=[]): void
    {
        $row=$this->packageRow($packageId);$kind=(string)$row['document_kind'];
        $q=$this->pdo->prepare('INSERT INTO print_template_activations(document_kind,package_id,activated_by_user_id,activated_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE package_id=VALUES(package_id),activated_by_user_id=VALUES(activated_by_user_id),activated_at=NOW()');
        $q->execute([$kind,$packageId,$uid]);$this->audit($uid,$auditAction,'print_template_package',(string)$packageId,$extra+['document_kind'=>$kind,'version'=>$row['version'],'sha256'=>$row['content_sha256']]);
    }

    private function activePackageId(string $kind): int
    {
        $q=$this->pdo->prepare('SELECT package_id FROM print_template_activations WHERE document_kind=? LIMIT 1');$q->execute([$kind]);$id=$q->fetchColumn();return $id===false?0:(int)$id;
    }

    private function nextVersion(string $templateKey): string
    {
        $q=$this->pdo->prepare('SELECT version FROM print_template_packages WHERE template_key=?');$q->execute([$templateKey]);$best='0.0.0';
        foreach($q->fetchAll(PDO::FETCH_COLUMN)?:[] as $version){if(!preg_match('/^(\d+)\.(\d+)\.(\d+)/',(string)$version,$m))continue;$stable=$m[1].'.'.$m[2].'.'.$m[3];if(version_compare($stable,$best,'>'))$best=$stable;}
        $parts=array_map('intval',explode('.',$best));$parts[2]++;return implode('.',$parts);
    }

    private function standardPackage(string $kind): array
    {
        if($kind==='preparation')return $this->canonicalPackage([
            'format'=>self::FORMAT,'template_key'=>'sokna-standard-preparation','name'=>'استاندارد سکنا — آماده‌سازی ستونی','version'=>'1.1.0','document_kind'=>'preparation','description'=>'قالب رسمی و خوانای سکنا برای فیش آماده‌سازی.',
            'template'=>['base_font_size'=>24,'title_font_size'=>32,'table_font_size'=>28,'line_spacing'=>5,'margin'=>8,'show_actor'=>true,'show_time'=>true,'show_order_number'=>true,'show_section_titles'=>true,'show_prices'=>false,'footer'=>'','design'=>['density'=>'compact','header_alignment'=>'right','separator_style'=>'solid','item_layout'=>'columnar','section_order'=>self::PREP_SECTIONS,'labels'=>['ticket_title'=>'فیش آماده‌سازی','note'=>'یادداشت','takeaway'=>'بیرون‌بر','reprint'=>'چاپ مجدد']]],
        ]);
        return $this->canonicalPackage([
            'format'=>self::FORMAT,'template_key'=>'sokna-standard-customer','name'=>'استاندارد سکنا — فیش مشتری','version'=>'1.0.0','document_kind'=>'customer','description'=>'قالب رسمی سکنا برای فیش مشتری با جمع‌ها و روش تسویه.',
            'template'=>['base_font_size'=>23,'title_font_size'=>30,'table_font_size'=>28,'line_spacing'=>5,'margin'=>9,'show_actor'=>false,'show_time'=>true,'show_order_number'=>true,'show_section_titles'=>false,'show_prices'=>true,'footer'=>'سپاس از همراهی شما','design'=>['density'=>'compact','header_alignment'=>'right','separator_style'=>'solid','item_layout'=>'columnar','section_order'=>self::CUSTOMER_SECTIONS,'labels'=>['subtotal'=>'جمع جزء','discount'=>'تخفیف','tax'=>'مالیات','total'=>'مبلغ نهایی','settlement'=>'روش تسویه','reprint'=>'چاپ مجدد']]],
        ]);
    }

    private function activeTemplate(string $kind): ?array
    {
        $q=$this->pdo->prepare('SELECT p.template_json FROM print_template_activations a JOIN print_template_packages p ON p.id=a.package_id WHERE a.document_kind=? LIMIT 1');$q->execute([$kind]);$json=$q->fetchColumn();return is_string($json)?$this->decodeTemplate($json):null;
    }
    private function canonicalPackage(array $in): array
    {
        $this->keys($in,self::TOP_KEYS,'package');
        if((string)($in['format']??'')!==self::FORMAT)throw new PrintException('print_template_format','فرمت بسته چاپ پشتیبانی نمی‌شود.',422);
        $key=trim((string)($in['template_key']??''));if(!preg_match('/^[a-z][a-z0-9_-]{1,63}$/D',$key))throw new PrintException('print_template_key','کلید قالب معتبر نیست.',422);
        $name=$this->text($in['name']??'',120,'نام قالب');$version=trim((string)($in['version']??''));if(!preg_match('/^\d+\.\d+\.\d+(?:-[a-z0-9.-]+)?$/D',$version))throw new PrintException('print_template_version','نسخه قالب معتبر نیست.',422);
        $kind=(string)($in['document_kind']??'');if(!in_array($kind,self::KINDS,true))throw new PrintException('print_template_kind','نوع سند قالب معتبر نیست.',422);
        $description=$this->optional($in['description']??'',500);$template=$this->validateTemplate($in['template']??null,$kind);
        return ['format'=>self::FORMAT,'template_key'=>$key,'name'=>$name,'version'=>$version,'document_kind'=>$kind,'description'=>$description,'template'=>$template];
    }
    private function validateTemplate(mixed $value,string $kind): array
    {
        if(!is_array($value)||array_is_list($value))throw new PrintException('print_template_shape','بدنه قالب معتبر نیست.',422);$this->keys($value,self::TEMPLATE_KEYS,'template');$out=[];
        foreach(['base_font_size'=>[18,42],'title_font_size'=>[22,60],'table_font_size'=>[24,72],'notes_font_size'=>[14,72],'header_subtitle_font_size'=>[12,60],'footer_font_size'=>[14,72],'totals_font_size'=>[14,72],'settlement_font_size'=>[14,72],'meta_font_size'=>[14,72],'line_spacing'=>[2,20],'margin'=>[2,30]] as $key=>$range)if(array_key_exists($key,$value)){$n=filter_var($value[$key],FILTER_VALIDATE_INT);if($n===false||$n<$range[0]||$n>$range[1])throw new PrintException('print_template_range','مقدار '.$key.' خارج از محدوده امن است.',422);$out[$key]=(int)$n;}
        foreach(['show_actor','show_time','show_order_number','show_section_titles','show_prices','show_settlement_label'] as $key)if(array_key_exists($key,$value)){if(!is_bool($value[$key]))throw new PrintException('print_template_boolean','مقدار '.$key.' باید true/false باشد.',422);$out[$key]=$value[$key];}
        foreach(['header_title'=>120,'header_subtitle'=>160] as $k=>$max)if(array_key_exists($k,$value))$out[$k]=$this->optional($value[$k],$max);
        if(array_key_exists('footer',$value))$out['footer']=$this->optional($value['footer'],300);
        if(array_key_exists('merchant_card_number',$value)){
            if($kind!=='customer')throw new PrintException('print_template_card_kind','شماره کارت فقط برای فیش مشتری قابل تنظیم است.',422);
            if(!is_string($value['merchant_card_number']))throw new PrintException('print_template_merchant_card','شماره کارت باید متن معتبر باشد.',422);
            $card=trim($value['merchant_card_number']);
            $card=strtr($card,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
            $card=preg_replace('/[ \t\r\n-]/u','',$card);
            if($card!==''&&!preg_match('/^[0-9]{16}$/D',$card))throw new PrintException('print_template_merchant_card','شماره کارت مجموعه باید دقیقاً ۱۶ رقم باشد.',422);
            $out['merchant_card_number']=$card;
        }
        if(array_key_exists('design',$value))$out['design']=$this->validateDesign($value['design'],$kind);
        if($out===[])throw new PrintException('print_template_empty','قالب چاپ خالی است.',422);return $out;
    }
    private function validateDesign(mixed $value,string $kind): array
    {
        if(!is_array($value)||array_is_list($value))throw new PrintException('print_design_shape','تنظیمات طراحی معتبر نیست.',422);$this->keys($value,self::DESIGN_KEYS,'design');$out=[];
        $choices=['density'=>['compact','comfortable'],'header_alignment'=>['center','right'],'separator_style'=>['solid','dashed','minimal'],'item_layout'=>['single-line','columnar','columnar-compact','columnar-notes','two-line','responsive-receipt'],'preparation_station_order'=>['default','as_ordered','bar_first','kitchen_first']];
        foreach($choices as $key=>$allowed)if(array_key_exists($key,$value)){if(!is_string($value[$key])||!in_array($value[$key],$allowed,true))throw new PrintException('print_design_choice','مقدار '.$key.' معتبر نیست.',422);$out[$key]=$value[$key];}
        if(array_key_exists('section_order',$value)){
            if(!is_array($value['section_order'])||!array_is_list($value['section_order']))throw new PrintException('print_section_order','ترتیب بخش‌ها معتبر نیست.',422);$allowed=$kind==='preparation'?self::PREP_SECTIONS:self::CUSTOMER_SECTIONS;$sections=[];
            foreach($value['section_order'] as $section){if(!is_string($section)||!in_array($section,$allowed,true)||in_array($section,$sections,true))throw new PrintException('print_section_order','ترتیب بخش‌ها شامل مقدار نامعتبر یا تکراری است.',422);$sections[]=$section;}if($sections===[])throw new PrintException('print_section_order','حداقل یک بخش لازم است.',422);$out['section_order']=$sections;
        }
        if(array_key_exists('labels',$value)){
            if(!is_array($value['labels'])||array_is_list($value['labels']))throw new PrintException('print_labels','برچسب‌های قالب معتبر نیستند.',422);$this->keys($value['labels'],self::LABEL_KEYS,'labels');$labels=[];foreach($value['labels'] as $key=>$label)$labels[(string)$key]=$this->text($label,80,'برچسب');$out['labels']=$labels;
        }
        return $out;
    }
    /**
     * Renderer-grade fixtures, not decorative mock rows.  The preparation example
     * carries all print-station and original-order metadata that live jobs use.
     * The submitted section ordering intentionally starts kitchen-first, as the
     * default production preparation payload does.  The original order_index
     * values differ, so all three operator choices visibly differ in Print Agent.
     */
    private function fixture(string $kind): array
    {
        if($kind==='preparation'){
            $items=[
                ['name'=>'پیتزا مخصوص','quantity'=>1,'note'=>'بدون پیاز؛ سس جداگانه','station'=>'kitchen','order_index'=>1],
                ['name'=>'سیب‌زمینی','quantity'=>1,'note'=>null,'station'=>'kitchen','order_index'=>3],
                ['name'=>'چای ساده','quantity'=>2,'note'=>'کم‌رنگ','station'=>'hot_bar','order_index'=>0],
                ['name'=>'لیموناد','quantity'=>1,'note'=>'بدون یخ','station'=>'cold_bar','order_index'=>2],
            ];
            return [
                'schema'=>'sokna-print-document-v2','document_kind'=>'preparation',
                'badge'=>'پیش‌نمایش قالب','table_name'=>'میز ۲',
                'order_number'=>'2048','created_at'=>date('Y-m-d H:i:s'),
                'sections'=>[['title'=>'','items'=>$items]],
                'customer_note'=>'مهمان عجله دارد',
            ];
        }
        return [
            'schema'=>'sokna-print-document-v2','document_kind'=>'customer',
            'document_role'=>'receipt_preview',
            'invoice_number'=>'INV-2048','table_name'=>'میز ۲','created_at'=>date('Y-m-d H:i:s'),
            'currency'=>'تومان',
            'sections'=>[['items'=>[
                ['name'=>'قهوه دمی','quantity'=>2,'unit_price'=>180000,'line_total'=>360000],
                ['name'=>'کیک روز','quantity'=>1,'unit_price'=>220000,'line_total'=>220000],
            ]]],
            'subtotal'=>580000,'discount'=>0,'tax'=>0,'total'=>580000,
            'settlement_label'=>'کارتخوان',
        ];
    }
    private function payloadKind(array $payload): string{$kind=(string)($payload['document_kind']??'');return $kind==='preparation'?'preparation':'customer';}
    private function destinationKind(string $type): string{return $type==='preparation'?'preparation':'customer';}
    private function destination(string $key): array{$q=$this->pdo->prepare('SELECT * FROM print_destinations WHERE destination_key=? LIMIT 1');$q->execute([$key]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($r))throw new PrintException('destination_not_found','مقصد چاپ پیدا نشد.',404);return $r;}
    private function packageRow(int $id): array{$q=$this->pdo->prepare('SELECT * FROM print_template_packages WHERE id=? LIMIT 1');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($r))throw new PrintException('print_template_not_found','قالب چاپ پیدا نشد.',404);return $r;}
    private function decodeTemplate(string $json): array{$v=json_decode($json,true);if(!is_array($v))throw new PrintException('print_template_corrupt','نسخه ذخیره‌شده قالب معتبر نیست.',500);return $v;}
    private function decodePackage(string $json): array{$v=json_decode($json,true);if(!is_array($v)||array_is_list($v))throw new PrintException('print_template_corrupt','بسته ذخیره‌شده قالب معتبر نیست.',500);return $v;}
    private function keys(array $value,array $allowed,string $scope): void{foreach(array_keys($value) as $key)if(!in_array((string)$key,$allowed,true))throw new PrintException('print_template_unknown_field','فیلد '.$scope.'.'.$key.' در contract قالب چاپ مجاز نیست.',422);}
    private function admin(array $actor): int{if((string)($actor['role']??'')!=='admin'||(int)($actor['id']??0)<1)throw new PrintException('forbidden','این عملیات فقط برای مدیر فعال است.',403);return (int)$actor['id'];}
    private function text(mixed $value,int $max,string $label): string{$v=trim((string)$value);if($v===''||strlen($v)>$max*4||preg_match('/[<>]/u',$v))throw new PrintException('print_template_text',$label.' معتبر نیست.',422);return $v;}
    private function optional(mixed $value,int $max): string{$v=trim((string)$value);if($v==='')return '';if(strlen($v)>$max*4||preg_match('/[<>]/u',$v))throw new PrintException('print_template_text','متن قالب معتبر نیست.',422);return $v;}
    private function audit(int $uid,string $action,string $type,string $id,array $details): void{$q=$this->pdo->prepare('INSERT INTO audit_log(actor_user_id,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?)');$q->execute([$uid,$action,$type,$id,self::json($details)]);}
    private static function json(array $value): string{return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
}
