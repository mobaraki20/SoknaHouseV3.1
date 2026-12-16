#!/usr/bin/env bash
set -euo pipefail
test "$(id -u)" = 0
test ! -e /opt/sokna-c52-lab
mkdir -p /opt/sokna-c52-lab/public /opt/sokna-c52-lab/private
unzip -q "$1" -d /opt/sokna-c52-lab/public
mkdir -p /run/mysqld
chown mysql:mysql /run/mysqld
nohup mariadbd --user=mysql --bind-address=127.0.0.1 --port=3307 --socket=/run/mysqld/mysqld.sock >/tmp/c52-maria.log 2>&1 </dev/null &
for i in $(seq 1 50); do mariadb-admin --socket=/run/mysqld/mysqld.sock ping >/dev/null 2>&1 && break; sleep .2; done
mariadb-admin --socket=/run/mysqld/mysqld.sock ping
mariadb --socket=/run/mysqld/mysqld.sock -e "CREATE DATABASE sokna_c52_lab CHARACTER SET utf8mb4; CREATE USER 'c52lab'@'127.0.0.1' IDENTIFIED BY 'disposable-fixture-only-c52'; GRANT ALL PRIVILEGES ON sokna_c52_lab.* TO 'c52lab'@'127.0.0.1';"
cd /opt/sokna-c52-lab/public
cat >/tmp/c52-router.php <<'PHP'
<?php
$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(in_array($p,['/emergency.php','/recovery.php','/setup/api.php','/setup/index.php'],true)||str_starts_with($p,'/assets/'))return false;
require '/opt/sokna-c52-lab/public/index.php';
PHP
nohup php -S 127.0.0.1:18080 -t . /tmp/c52-router.php >/tmp/c52-php.log 2>&1 </dev/null &
php -r '
function req($path,$body=null){$h=curl_init("http://127.0.0.1:18080".$path);curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIEJAR=>"/tmp/c52-cookie",CURLOPT_COOKIEFILE=>"/tmp/c52-cookie",CURLOPT_TIMEOUT=>30]);if($body!==null){curl_setopt($h,CURLOPT_POST,true);curl_setopt($h,CURLOPT_HTTPHEADER,["Content-Type: application/json"]);curl_setopt($h,CURLOPT_POSTFIELDS,json_encode($body));}$raw=curl_exec($h);$status=curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);return [$status,json_decode($raw?: "",true)];}
for($i=0;$i<50;$i++){[$code,$s]=req("/__sokna_route_probe__");if($code===204)break;usleep(200000);}
if($code!==204)throw new RuntimeException("ROUTE_PROBE");
[$code,$s]=req("/setup/api.php?action=status");
if($code!==200||!$s["success"]||$s["setup"]["installed"])throw new RuntimeException("INITIAL_STATUS");
$b=["csrf"=>$s["csrf"],"storage_dir"=>"/opt/sokna-c52-lab/private","db"=>["host"=>"127.0.0.1","port"=>3307,"name"=>"sokna_c52_lab","user"=>"c52lab","pass"=>"disposable-fixture-only-c52"],"create_database"=>false,"routing_probe_ok"=>true,"owner_password"=>"DisposableC52Owner-123","emergency_password"=>"DisposableC52Emergency-123"];
[$code,$s]=req("/setup/api.php?action=install",$b);
if($code!==200||!$s["success"]||!$s["installed"]||$s["paired"]){fwrite(STDERR,"INSTALL_HTTP=".$code." CODE=".($s["code"]??"unknown").PHP_EOL);exit(2);}echo "Linux KD installed; pairing not tested\n";
'
