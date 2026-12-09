<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Maintenance;

final class PublicMaintenanceStorage
{
    private string $componentRoot;
    private string $storageRoot;
    private ?string $documentRoot;

    public function __construct(string $componentRoot,string $storageRoot,?string $documentRoot=null)
    {
        $this->componentRoot=self::normalize($componentRoot);
        $this->storageRoot=self::normalize($storageRoot);
        // Under HTTP the component may be only a subdirectory of the actual web root.
        // CLI callers may supply the real web root explicitly; absent CLI metadata
        // means only component-relative protection can be established.
        $http=PHP_SAPI!=='cli'&&PHP_SAPI!=='phpdbg';
        $this->documentRoot=$documentRoot!==null?self::normalize($documentRoot):($http?self::normalize((string)($_SERVER['DOCUMENT_ROOT']??'')):null);
        if($this->componentRoot===''||$this->storageRoot==='')throw new MaintenanceException('storage_path_invalid','Maintenance storage path is invalid.',500);
    }

    public function status(): array
    {
        $mode=$this->protectionMode();
        $safe=$mode!=='unsafe_inside_webroot';
        $base=$this->basePath();
        $exists=is_dir($base);
        $parent=$exists?$base:dirname($base);
        $writable=$safe&&is_dir($parent)&&is_writable($parent);
        return ['safe'=>$safe,'protection_mode'=>$mode,'base_exists'=>$exists,'parent_writable'=>$writable,'ready'=>$safe&&$writable];
    }

    public function basePath(): string{return $this->storageRoot.'/maintenance-v4';}

    public function ensureBase(): string
    {
        $status=$this->status();
        if(!$status['safe'])throw new MaintenanceException('vault_storage_unsafe','Maintenance storage is web-visible or cannot be safely resolved.',500);
        $base=$this->basePath();
        if(!is_dir($base)&&!@mkdir($base,0700,true)&&!is_dir($base))throw new MaintenanceException('vault_storage_unavailable','Maintenance storage is unavailable.',500);
        // Recheck the now-existing destination before permission changes or use.
        clearstatcache(true);
        if($this->protectionMode()==='unsafe_inside_webroot')throw new MaintenanceException('vault_storage_unsafe','Maintenance storage changed during preparation.',500);
        @chmod($base,0700);
        clearstatcache(true,$base);
        if(PHP_OS_FAMILY!=='Windows'){
            $mode=@fileperms($base);
            if($mode===false||($mode&0077)!==0)throw new MaintenanceException('vault_storage_permissions_unsafe','Maintenance storage is not private to its operating-system owner.',500);
        }
        return $base;
    }

    private static function normalize(string $path): string
    {return rtrim(str_replace('\\','/',$path),'/');}

    private static function pathKey(string $path): string
    {return PHP_OS_FAMILY==='Windows'?strtolower($path):$path;}

    private static function within(string $path,string $root): bool
    {$p=self::pathKey($path);$r=self::pathKey($root);return $p===$r||str_starts_with($p,$r.'/');}

    /** Resolve the nearest existing ancestor, including a not-yet-created tail. */
    private static function resolved(string $path): ?string
    {
        if($path===''||str_contains($path,"\0")||!preg_match('~^(?:/|[A-Za-z]:/)~D',$path)||preg_match('~(?:^|/)\.{1,2}(?:/|$)~D',$path))return null;
        // No drive-relative names, NTFS alternate data streams, or PHP wrappers.
        if(str_contains(substr($path,preg_match('~^[A-Za-z]:/~D',$path)?2:0),':'))return null;
        $cursor=$path;$tail=[];
        while(true){
            clearstatcache(true,$cursor);
            if(is_link($cursor))return null;
            if(file_exists($cursor)){
                if(!is_dir($cursor))return null;
                $real=realpath($cursor);if($real===false)return null;
                $resolved=self::normalize($real).($tail!==[]?'/'.implode('/',$tail):'');
                // A path alias (symlink/junction/canonical mismatch) is not accepted as private.
                return self::pathKey($resolved)===self::pathKey($path)?$resolved:null;
            }
            $parent=self::normalize(dirname($cursor));
            if($parent===''||$parent===$cursor)return null;
            array_unshift($tail,basename($cursor));$cursor=$parent;
        }
    }

    private static function existingRoot(string $path): ?string
    {
        if($path===''||!is_dir($path))return null;
        $real=realpath($path);if($real===false)return null;
        $root=self::normalize($real);return $root===''?null:$root;
    }

    private function protectionMode(): string
    {
        clearstatcache(true);
        // Root aliases are resolved for containment comparisons; storage aliases are refused.
        $root=self::existingRoot($this->componentRoot);$storage=self::resolved($this->storageRoot);$base=self::resolved($this->basePath());
        $doc=$this->documentRoot===null?null:self::existingRoot($this->documentRoot);
        if($root===null||$storage===null||$base===null||($this->documentRoot!==null&&$doc===null))return 'unsafe_inside_webroot';
        if(self::within($storage,$root.'/storage')&&self::within($base,$root.'/storage'))return 'component_storage_denied';
        if(self::within($storage,$root)||self::within($base,$root)||($doc!==null&&(self::within($storage,$doc)||self::within($base,$doc))))return 'unsafe_inside_webroot';
        return 'outside_component_root';
    }
}
