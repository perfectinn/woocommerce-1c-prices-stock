<?php
declare(strict_types=1);
namespace WC1CSync;

defined('ABSPATH') || exit;

/** Прямой обмен каталогом и заказами с отдельными сеансами. */
final class Exchange {
    private static function basic(string $hash): bool {
        $login = $_SERVER['PHP_AUTH_USER'] ?? null;
        $pass = $_SERVER['PHP_AUTH_PW'] ?? '';
        if ($login===null) {
            $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if (!preg_match('/^Basic (\S+)$/iD',$header,$m)) return false;
            [$login,$pass] = array_pad(explode(':',(string)base64_decode($m[1],true),2),2,'');
        }
        return ($login==='wc1csync' || Compatibility::login($login)) && $hash!=='' && password_verify($pass,$hash);
    }

    private static function handle(): string {
        if (config()['source']!=='direct' || legacy()) throw new \RuntimeException('Standalone exchange disabled',403);
        if (!is_ssl() && wp_get_environment_type()!=='local') throw new \RuntimeException('HTTPS required',403);
        $type=$_GET['type'] ?? '';
        if (!in_array($type,['catalog','sale'],true)) throw new \RuntimeException('Unsupported type',400);
        $sale=$type==='sale';
        $settings=$sale ? Orders::settings() : [];
        if ($sale && !$settings) throw new \RuntimeException('Sales disabled',403);
        $mode = $_GET['mode'] ?? '';
        $hash = (string)get_option('wc1csync_password','');
        $session = 'wc1csync_'.substr(hash('sha256',$hash.($settings['key'] ?? '')),0,24);
        $cookie = $sale ? 'wc1csync_sale_session' : 'wc1csync_session';
        if ($mode==='checkauth') {
            if (!self::basic($hash)) throw new \RuntimeException('Auth failed',401);
            $token = bin2hex(random_bytes(32));
            if (!$sale) update_option('wc1csync_auth_time',time(),false);
            set_transient($session,hash('sha256',$token),2*HOUR_IN_SECONDS);
            setcookie($cookie,$token,time()+7200,'/','',is_ssl(),true);
            return "success\n$cookie\n$token";
        }
        $active = get_transient($session);
        $token = $_COOKIE[$cookie] ?? '';
        if (!$active || ($token!=='' ? !is_string($token) || !hash_equals($active,hash('sha256',$token)) : !self::basic($hash))) {
            throw new \RuntimeException('Run checkauth first',401);
        }
        if ($sale) {
            if ($token==='') throw new \RuntimeException('Sale session cookie required',401);
            return Orders::handle((string)$mode,$active);
        }
        $base = Queue::dir().'/in-'.substr($active,0,24);
        if ($mode==='init') {
            foreach (glob(Queue::dir().'/in-*') ?: [] as $f) {
                if (str_starts_with($f,$base) || filemtime($f)<time()-7200) @unlink($f);
            }
            return "zip=no\nfile_limit=4194304";
        }
        $name = $_GET['filename'] ?? '';
        if (!is_string($name) || !preg_match('/^(offers|prices|rests|stocks|import)[a-zA-Z0-9._-]{0,100}\.xml$/iD',$name)) {
            throw new \RuntimeException('Unsupported filename',400);
        }
        $path = $base.'-'.$name;
        $receipt = $path.'.done';
        if ($mode==='file') {
            if ($_SERVER['REQUEST_METHOD']!=='POST') throw new \RuntimeException('POST required',405);
            $chunk = file_get_contents('php://input',false,null,0,4194305);
            if (!$chunk || strlen($chunk)>4194304 || (is_file($path) ? filesize($path):0)+strlen($chunk)>Queue::MAX) {
                throw new \RuntimeException('Empty or oversized chunk',413);
            }
            @unlink($receipt);
            if (file_put_contents($path,$chunk,FILE_APPEND|LOCK_EX)!==strlen($chunk)) {
                @unlink($path);
                throw new \RuntimeException('Write failed');
            }
            return 'success';
        }
        if ($mode==='import') {
            if (is_file($receipt)) return 'success';
            if (!is_file($path)) throw new \RuntimeException('Upload missing');
            // Каталог нужен только для создания черновиков.
            if (stripos($name,'import')!==0 || !empty(config()['drafts'])) Queue::enqueue($path,$name);
            @unlink($path);
            touch($receipt);
            return 'success';
        }
        throw new \RuntimeException('Unsupported mode',400);
    }

    public static function route(): void {
        $path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '',PHP_URL_PATH);
        $url = wp_parse_url(home_url('/wc-1c-sync/'),PHP_URL_PATH);
        if (($_GET['wc1csync'] ?? '')!=='1' && (!$path || untrailingslashit($path)!==untrailingslashit($url))
            && !Compatibility::route($path)) return;
        nocache_headers();
        header('Content-Type: text/plain; charset=UTF-8');
        try {
            echo self::handle();
        } catch (\Throwable $e) {
            $code = $e->getCode();
            if ($code>=500 || ($code===0 && is_string($_GET['mode'] ?? null) && in_array($_GET['mode'],['file','import','query'],true))) Monitor::alert('transport');
            status_header(in_array($code,[400,401,403,405,409,413,422],true) ? $code:500);
            if ($code===401) header('WWW-Authenticate: Basic realm="WooCommerce 1C Sync"');
            echo "failure\n".($e instanceof \RuntimeException && $code>=400 && $code<500 ? $e->getMessage():'Exchange error');
        }
        exit;
    }
}
