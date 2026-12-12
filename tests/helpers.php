<?php
declare(strict_types=1);

// Aides communes aux tests d'intégration HTTP (à inclure au niveau global d'un script).
// Usage : php tests/<script>.php [http://localhost]
$ctx  = require dirname(__DIR__) . '/bin/bootstrap.php';
$pdo  = $ctx['pdo'];
$base = rtrim($argv[1] ?? 'http://localhost', '/');
$fail = 0; $total = 0;

function t(string $name, bool $ok, string $info = ''): void {
    global $fail, $total; $total++;
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $name . ($ok ? '' : "  -> $info") . PHP_EOL;
    if (!$ok) $fail++;
}

final class Client {
    public string $jar;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function req(string $method, string $path, array $data = []): array {
        global $base;
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 20]);
        if ($method === 'POST') {
            // multipart si un CURLFile est présent (upload), sinon x-www-form-urlencoded
            $multipart = (bool)array_filter($data, fn($v) => $v instanceof CURLFile);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $data : http_build_query($data));
        }
        $raw = (string)curl_exec($ch);
        $hs  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $r = ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
        curl_close($ch);
        $r['location'] = preg_match('/^Location:\s*(\S+)/mi', $r['headers'], $m) ? $m[1] : null;
        return $r;
    }
    public function get(string $p): array { return $this->req('GET', $p); }
    public function csrf(string $page = '/login'): string {
        $r = $this->get($page);
        return preg_match('/name="_csrf" value="([a-f0-9]+)"/', $r['body'], $m) ? $m[1] : '';
    }
    public function post(string $p, array $d, string $tokenPage = '/login'): array {
        return $this->req('POST', $p, $d + ['_csrf' => $this->csrf($tokenPage)]);
    }
    public function login(string $email, string $pw): array { return $this->post('/login', ['email' => $email, 'password' => $pw]); }
    public function sessionId(): ?string {
        foreach (file($this->jar) as $l) { $f = explode("\t", trim($l)); if (count($f) >= 7 && $f[5] === 'syndic_session') return $f[6]; }
        return null;
    }
}
