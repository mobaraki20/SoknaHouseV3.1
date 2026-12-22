<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Update;

/** Candidate byte-separation contract for host handlers. It does NOT authorize
 * a source tree, rewrite the ledger, or change the v1 managed-tree policy.
 * Baseline and target identities must be obtained from qualified manifests,
 * never from a browser-provided hash. Runtime/host qualification is separate.
 */
final class PublicHostHandler
{
    public static function classify(string $baseline,string $baselineSha,string $actual):array
    {
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$baselineSha)||!hash_equals($baselineSha,hash('sha256',$baseline)))
            throw new \RuntimeException('host_handler_baseline_invalid');
        if(hash_equals($baseline,$actual))return ['classification'=>'exact','suffix'=>'','handler'=>null,'actual_sha256'=>hash('sha256',$actual)];
        if(!str_ends_with($baseline,"\n")||!str_starts_with($actual,$baseline)||strlen($actual)>strlen($baseline)+512)
            throw new \RuntimeException('host_handler_product_rules_changed');
        $suffix=substr($actual,strlen($baseline));$handler=null;
        // Precisely enumerated candidate grammar. No normalization of rules,
        // generic comments, other directives, nested blocks or arbitrary MIME.
        // cPanel optionally emits an exact descriptive line, with UTF-8 smart quotes.
        // Bind its PHP slot to the actual directive; never accept arbitrary comments.
        if(preg_match('~\A\n?# php -- BEGIN cPanel-generated handler, do not edit\n(?:# Set the “ea-php([0-9]{2})” package as the default “PHP” programming language\.\n)?<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php([0-9]{2}) \.php \.php8 \.phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n\z~D',$suffix,$m)){
            if($m[1]!==''&&$m[1]!==$m[2])throw new \RuntimeException('host_handler_unrecognized');
            // The configured MIME slot is host-owned metadata, not PHP_VERSION_ID.
            // Preserve it byte-for-byte; actual web runtime qualification remains
            // mandatory for activation, handoff, commit and recovery.
            $handler=['family'=>'cpanel-ea','php_slot'=>$m[2]];
        }
        elseif($suffix==="\n<IfModule mime_module>\n  AddHandler application/x-httpd-php .php\n</IfModule>\n")
            $handler=['family'=>'apache-mod_php','php_slot'=>null];
        if($handler===null)throw new \RuntimeException('host_handler_unrecognized');
        return ['classification'=>'candidate_handler_only','suffix'=>$suffix,'handler'=>$handler,'actual_sha256'=>hash('sha256',$actual)];
    }
    public static function compose(string $baseline,string $baselineSha,string $actual,string $target,string $targetSha):array
    {
        $proof=self::classify($baseline,$baselineSha,$actual);
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$targetSha)||!hash_equals($targetSha,hash('sha256',$target))||!str_ends_with($target,"\n"))throw new \RuntimeException('host_handler_target_invalid');
        $bytes=$target.$proof['suffix'];
        return ['bytes'=>$bytes,'product_sha256'=>$targetSha,'raw_sha256'=>hash('sha256',$bytes),'classification'=>$proof['classification'],'handler'=>$proof['handler']];
    }
}
