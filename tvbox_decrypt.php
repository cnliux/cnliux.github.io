<?php
/**
 * TVBox 接口解密服务（PHP 版，单文件部署）
 *
 * 部署：上传到任意支持 PHP 7+ 且启用 curl、openssl、mbstring（可选）的服务器即可。
 *
 * API（均带 CORS 全开放头，可被 GitHub Pages 等其它域名的 HTML 页面直接调用）：
 *   GET  ?mode=fetch&url=<接口地址>      服务端抓取接口原文并透传（跨域代理，浏览器本地解密）
 *   GET  ?mode=decrypt&url=<接口地址>    服务端抓取 + 解密，直接返回明文 JSON
 *   POST ?mode=decrypt（body=密文文本）  服务端解密粘贴内容，返回明文 JSON
 *   GET  无参数 / ?mode=page             返回自带的解密页面
 *
 * 解密能力与 tvbox_decrypt.html（浏览器版）对齐：
 *   - 明文 JSON（容错：去 // 与块注释、去尾逗号，可从 HTML 包裹中提取 JSON）
 *   - "**" Base64 壳（多层嵌套最多剥 5 层）
 *   - "2423" Hex-AES-128-CBC 壳（密钥标记 $#...#$，IV 取密文尾部 13 字符左补 '0'）
 *   - sites 为子接口地址时递归抓取合并（一层）
 *
 * tvbox_decrypt.html 接入方式：跨域代理下拉选「PHP 解密服务」，填本文件部署地址即可。
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);

/* ================= 可按需修改的配置 ================= */
const ALLOW_PRIVATE_HOSTS = false;  // 是否允许抓取内网/保留地址（默认禁止，防 SSRF）
/* ==================================================== */

/* ---------- 基础工具 ---------- */

function toUtf8(string $text): string
{
    if (function_exists('mb_check_encoding') && !mb_check_encoding($text, 'UTF-8')) {
        $conv = @mb_convert_encoding($text, 'UTF-8', 'GBK');
        if (is_string($conv) && mb_check_encoding($conv, 'UTF-8')) return $conv;
    }
    return $text;
}

function headText(string $t, int $len = 120): string
{
    if (function_exists('mb_substr')) return mb_substr(preg_replace('/\s+/u', ' ', $t), 0, $len);
    return substr(preg_replace('/\s+/', ' ', $t), 0, $len);
}

/* 字符串感知密钥补齐：UTF-8 字节截 16 位，不足右补 '0'（0x30），与浏览器版 pad16 一致 */
function pad16(string $s): string
{
    if (strlen($s) > 16) $s = substr($s, 0, 16);
    return str_pad($s, 16, '0');
}

/* ---------- JSON 容错：字符串感知地去掉 // 与块注释、尾逗号 ---------- */

function sanitizeJson(string $t): string
{
    while (strncmp($t, "\xEF\xBB\xBF", 3) === 0) $t = substr($t, 3);
    $n = strlen($t);
    $out = '';
    $inStr = false;
    $q = '';
    for ($i = 0; $i < $n; $i++) {
        $c = $t[$i];
        $d = ($i + 1 < $n) ? $t[$i + 1] : '';
        if ($inStr) {
            $out .= $c;
            if ($c === '\\') { $out .= $d; $i++; continue; }
            if ($c === $q) $inStr = false;
            continue;
        }
        if ($c === '"' || $c === "'") { $inStr = true; $q = $c; $out .= $c; continue; }
        if ($c === '/' && $d === '/') { $e = strpos($t, "\n", $i); if ($e === false) break; $i = $e; continue; }
        if ($c === '/' && $d === '*') { $e = strpos($t, '*/', $i + 2); if ($e === false) break; $i = $e + 1; continue; }
        $out .= $c;
    }
    // 去尾逗号（仅在字符串外）
    $len = strlen($out);
    $res = '';
    $inS = false;
    $q2 = '';
    for ($k = 0; $k < $len; $k++) {
        $ch = $out[$k];
        if ($inS) {
            $res .= $ch;
            if ($ch === '\\') { $res .= ($k + 1 < $len) ? $out[++$k] : ''; continue; }
            if ($ch === $q2) $inS = false;
            continue;
        }
        if ($ch === '"' || $ch === "'") { $inS = true; $q2 = $ch; $res .= $ch; continue; }
        if ($ch === ',') {
            $j = $k + 1;
            while ($j < $len && ctype_space($out[$j])) $j++;
            if ($j < $len && ($out[$j] === '}' || $out[$j] === ']')) continue; // 跳过尾逗号
        }
        $res .= $ch;
    }
    return $res;
}

/* ---------- 从 HTML 包裹中提取 JSON，并按括号配平截取 ---------- */

function extractJsonCandidate(string $s): string
{
    if (preg_match('/^\s*</', $s) || preg_match('#</(pre|code|textarea|div|html)>#i', $s)) {
        if (preg_match('#<(pre|code|textarea)[^>]*>(.*?)</\1>#is', $s, $m)) {
            $s = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    if (!preg_match('/[\[{]/', $s, $mm, PREG_OFFSET_CAPTURE)) return $s;
    $s = substr($s, $mm[0][1]);
    $n = strlen($s);
    $depth = 0;
    $inStr = false;
    $q = '';
    $end = -1;
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($inStr) {
            if ($c === '\\') { $i++; continue; }
            if ($c === $q) $inStr = false;
            continue;
        }
        if ($c === '"' || $c === "'") { $inStr = true; $q = $c; continue; }
        if ($c === '{' || $c === '[') $depth++;
        elseif ($c === '}' || $c === ']') { $depth--; if ($depth === 0) { $end = $i; break; } }
    }
    return $end >= 0 ? substr($s, 0, $end + 1) : $s;
}

function parseConfig(string $raw): array
{
    $t = trim($raw);
    if ($t === '') throw new Exception('内容为空');
    // 先常规提取；失败时先把 // 与块注释整段剥掉再重新提取。
    // 兼容 JSON 前的说明性 // 注释，以及注释文字里出现的 [ ] { } 干扰括号配平的情况
    $obj = json_decode(sanitizeJson(extractJsonCandidate($t)), true);
    if (!is_array($obj)) {
        $obj = json_decode(sanitizeJson(extractJsonCandidate(sanitizeJson($t))), true);
    }
    if (!is_array($obj)) {
        $head = headText($t);
        if (preg_match('/^\s*</', $t) || preg_match('#</(div|html|body|pre)>#i', $t)) {
            throw new Exception('返回的是网页而不是 JSON（常见原因：链接不是 raw 直链、站点拦截、或代理返回了错误页）。内容开头：' . $head);
        }
        throw new Exception('JSON 语法错误：' . (function_exists('json_last_error_msg') ? json_last_error_msg() : 'parse failed') . '；内容开头：' . $head);
    }
    return $obj;
}

/* ---------- 壳解密 ---------- */

function b64Decode(string $s): string
{
    $s = preg_replace('/\s+/', '', $s);
    $s = str_replace(['-', '_'], ['+', '/'], $s); // 宽容 URL-Safe 变体
    if (strlen($s) % 4) $s .= str_repeat('=', 4 - strlen($s) % 4);
    $bin = base64_decode($s);
    if ($bin === false) throw new Exception('Base64 解码失败');
    return $bin;
}

function hexToBytes(string $hex): string
{
    $hex = trim($hex);
    if (strlen($hex) % 2) throw new Exception('Hex 长度为奇数，不是合法 Hex');
    if (!ctype_digit($hex) && !ctype_xdigit($hex)) throw new Exception('内容包含非 Hex 字符');
    $bin = @hex2bin($hex);
    if ($bin === false) throw new Exception('Hex 解码失败');
    return $bin;
}

/* "2423" Hex-AES-128-CBC 壳：
 * 文件整体为 Hex，解码后字节流 = "$#" + 密钥 + "#$" + AES 密文 + IV(13 字符)
 * 密钥/IV 均按 pad16 补齐后做 AES-128-CBC 解密，末字节 1..16 视为填充剥掉 */
function cbcShell(string $text): string
{
    $text = preg_replace('/\s+/', '', $text);
    $dec = strtolower(hexToBytes($text));
    $ks = strpos($dec, '$#');
    $ke = strpos($dec, '#$');
    if ($ks === false || $ke === false || $ke < $ks) throw new Exception('没找到密钥标记 $# ... #$');
    $key = pad16(substr($dec, $ks + 2, $ke - $ks - 2));
    $iv = pad16(substr($dec, -13));
    $body = strpos($text, '2324');
    if ($body === false) throw new Exception('没找到密文体标记 2324');
    $cipherHex = substr($text, $body + 4, strlen($text) - 26 - ($body + 4));
    $cipher = hexToBytes($cipherHex);
    if (!function_exists('openssl_decrypt')) throw new Exception('服务器未启用 openssl 扩展，无法做 AES 解密');
    $plain = openssl_decrypt($cipher, 'AES-128-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
    if ($plain === false) throw new Exception('AES 解密失败（密文长度不是 16 的倍数或密钥/IV 不合法）');
    $len = strlen($plain);
    if ($len > 0) {
        $p = ord($plain[$len - 1]);
        if ($p >= 1 && $p <= 16) $plain = substr($plain, 0, $len - $p);
    }
    return toUtf8($plain);
}

/* 相对路径修复：../ 与 ./ 按接口地址的上级/当前目录补全；__JS1__/__JS2__ 占位还原 */
function fixRel(?string $url, string $data): string
{
    if ($url) {
        $p = @parse_url($url);
        if (is_array($p) && !empty($p['scheme']) && !empty($p['host'])) {
            $base = strtolower($p['scheme']) . '://' . $p['host']
                . (isset($p['port']) ? ':' . $p['port'] : '');
            $path = isset($p['path']) ? $p['path'] : '/';
            if (substr($path, -1) !== '/') $path = preg_replace('~[^/]*$~', '', $path);
            if ($path === '') $path = '/';
            $dp = $base . $path;
            $parts = explode('/', rtrim($path, '/'));
            array_pop($parts);
            $up = $base . implode('/', $parts) . '/';
            if (strpos($data, '../') !== false) $data = str_replace('../', $up, $data);
            if (strpos($data, './') !== false) $data = str_replace('./', $dp, $data);
        }
    }
    return str_replace(['__JS1__', '__JS2__'], ['./', '../'], $data);
}

function resolveUrl(string $base, string $sub): string
{
    if (preg_match('/^https?:\/\//i', $sub)) return $sub;
    if (strncmp($sub, '//', 2) === 0) return 'https:' . $sub;
    $p = @parse_url($base);
    $origin = (isset($p['scheme']) ? strtolower($p['scheme']) : 'https') . '://' . $p['host']
        . (isset($p['port']) ? ':' . $p['port'] : '');
    $path = isset($p['path']) ? $p['path'] : '/';
    $full = (substr($sub, 0, 1) === '/') ? $sub : preg_replace('~[^/]*$~', '', $path) . $sub;
    $segs = explode('/', ltrim($full, '/'));
    $stk = [];
    foreach ($segs as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { array_pop($stk); continue; }
        $stk[] = $seg;
    }
    return $origin . '/' . implode('/', $stk);
}

/* 图片格式接口：JPEG/PNG/BMP 等图片里嵌入 **Base64 配置文本。
 * 找出首个 ** 之后的 Base64（含 = ），遇非 Base64 字符（图片二进制）即截止，返回可解壳的密文。 */
function extractFromImage(string $text): ?string
{
    $i = strpos($text, '**');
    if ($i === false) return null;
    if (preg_match('/\*\*([A-Za-z0-9+\/=]{16,})/', $text, $m)) {
        return '**' . $m[1];
    }
    return null;
}

/* 解壳主流程：明文直接校验；否则最多剥 5 层 "**" Base64 / "2423" AES 壳 */
function tvboxVerify(?string $url, string $text): string
{
    $t = trim($text);
    if ($t === '') throw new Exception('内容为空');
    if (substr(extractJsonCandidate($t), 0, 1) === '{') {
        parseConfig($t); // 校验（容错去注释/尾逗号），失败会抛
        return fixRel($url, $t);
    }
    // 图片格式接口（JPEG/PNG/BMP 内嵌 **Base64）：抽出密文再解壳
    if (strpos($t, '**') !== false) {
        $img = extractFromImage($t);
        if ($img !== null) $t = $img;
    }
    for ($n = 0; $n < 5; $n++) {
        $next = null;
        $i = strpos($t, '**');
        if ($i !== false) {
            $dec = b64Decode(substr($t, $i + 2));
            if (substr($dec, 0, 4) === '2423') {
                $next = $dec; // Base64 里还套着 AES 壳，继续剥
            } else {
                try { parseConfig($dec); $next = $dec; } catch (Exception $e) { /* 不是 JSON，保留原文 */ }
            }
        }
        if ($next === null && substr($t, 0, 4) === '2423') $next = cbcShell($t);
        if ($next === null) break;
        $t = $next;
        if (substr(extractJsonCandidate($t), 0, 1) === '{') break;
    }
    return fixRel($url, $t);
}

/* ---------- 抓取 ---------- */

function assertPublicHost(string $url): void
{
    $h = parse_url($url, PHP_URL_HOST);
    if (!is_string($h) || $h === '') throw new Exception('非法地址：' . $url);
    $host = strtolower(trim($h, '[]'));
    if ($host === 'localhost' || preg_match('/\.local$/i', $host)) throw new Exception('禁止访问本机地址');
    $ip = preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $host) ? $host : @gethostbyname($host);
    if (is_string($ip) && $ip !== $host && filter_var($ip, FILTER_VALIDATE_IP)) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new Exception('禁止抓取内网/保留地址（如需放开，请修改本文件顶部 ALLOW_PRIVATE_HOSTS）');
        }
    }
}

function httpGet(string $url): string
{
    if (!preg_match('/^https?:\/\//i', $url)) throw new Exception('仅支持 http/https 地址：' . $url);
    if (!ALLOW_PRIVATE_HOSTS) assertPublicHost($url);
    if (!function_exists('curl_init')) throw new Exception('服务器未启用 curl 扩展，无法抓取远程地址');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 18,
        CURLOPT_ENCODING => '',
        // 用 TVBox 风格 UA 抓取：部分源（如饭太硬）对浏览器 UA 返回导航页，对 okhttp/TVBox UA 才返回图片配置
        CURLOPT_USERAGENT => 'okhttp/4.9.3',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $text = curl_exec($ch);
    if ($text === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new Exception('抓取失败：' . $err . '（' . $url . '）');
    }
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($code >= 400) throw new Exception('抓取失败：HTTP ' . $code . ' ' . $url);
    $text = toUtf8($text);
    // 图片格式接口（JPEG/PNG/BMP 内嵌 **Base64）：抽出密文返回，供解密或浏览器端解壳
    if (strpos($text, '**') !== false &&
        (stripos($ct, 'image/') !== false || preg_match('/^\s*(\\xFF\\xD8\\xFF\\xE0|\\xFF\\xD8\\xFF\\xE1|BM|\\x89PNG)/', $text))) {
        $img = extractFromImage($text);
        if ($img !== null) $text = $img;
    }
    return $text;
}

/* ---------- 完整解密流程（等价浏览器版 runFlow） ---------- */

function tvboxRun(?string $url, string $raw): array
{
    $text = tvboxVerify($url, $raw);
    $obj = parseConfig($text);
    if (isset($obj['urls']) && $obj['urls']) throw new Exception('这是仓库(urls)接口，请填具体线路地址');
    if (isset($obj['sites']) && is_string($obj['sites'])) {
        $sub = trim($obj['sites']);
        if (!preg_match('/^https?:\/\//i', $sub) && $url) $sub = resolveUrl($url, $sub);
        if (!preg_match('/^https?:\/\//i', $sub)) throw new Exception('sites 指向子接口但不是 http 地址：' . $sub);
        $subText = httpGet($sub);
        $subObj = parseConfig(tvboxVerify($sub, $subText));
        $obj['sites'] = isset($subObj['sites']) ? $subObj['sites'] : [];
    }
    return $obj;
}

function jsonPretty($obj): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_PRETTY_PRINT')) $flags |= JSON_PRETTY_PRINT;
    return json_encode($obj, $flags);
}

/* ---------- 统计 ---------- */

function statsOf(array $obj): array
{
    $sites = (isset($obj['sites']) && is_array($obj['sites'])) ? $obj['sites'] : [];
    $csp = 0;
    $http = 0;
    $off = 0;
    foreach ($sites as $s) {
        $api = isset($s['api']) ? (string)$s['api'] : '';
        if (strncmp($api, 'csp_', 4) === 0) $csp++;
        elseif (strncmp($api, 'http', 4) === 0) $http++;
        if (!empty($s['off'])) $off++;
    }
    $extra = array();
    foreach (array_keys($obj) as $k) {
        if ($k !== 'sites' && $k !== 'spider') $extra[] = $k;
    }
    return ['sites' => count($sites), 'csp' => $csp, 'http' => $http, 'off' => $off, 'extra' => $extra];
}

/* ---------- 自带页面 ---------- */

function servePage(): void
{
    header('Content-Type: text/html; charset=utf-8');
    $api = htmlspecialchars($_SERVER['PHP_SELF'] ?? '', ENT_QUOTES);
    $html = <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>TVBox 接口解密（PHP 服务版）</title>
<style>
  :root { --bg:#12141a; --panel:#1a1e28; --panel2:#20252f; --line:#2c3342;
    --fg:#d8dee9; --dim:#8a93a6; --acc:#4da3ff; --ok:#4ade80; --err:#f87171; --warn:#fbbf24; }
  * { box-sizing: border-box; }
  body { margin:0; background:var(--bg); color:var(--fg);
    font-family:"Microsoft YaHei","PingFang SC",system-ui,sans-serif; font-size:14px; }
  .wrap { max-width:900px; margin:0 auto; padding:24px 16px 60px; }
  h1 { font-size:20px; margin:0 0 4px; }
  .sub { color:var(--dim); margin-bottom:20px; font-size:13px; }
  .panel { background:var(--panel); border:1px solid var(--line); border-radius:10px; padding:16px; margin-bottom:16px; }
  h2 { font-size:15px; margin:0 0 12px; }
  label { display:block; color:var(--dim); font-size:12px; margin:0 0 6px; }
  input[type=text], textarea { width:100%; background:var(--panel2); color:var(--fg); border:1px solid var(--line);
    border-radius:6px; padding:8px 10px; font-size:13px; font-family:inherit; }
  textarea { min-height:130px; resize:vertical; font-family:Consolas,Menlo,monospace; }
  button { background:var(--acc); color:#06121f; border:0; border-radius:6px; padding:9px 18px;
    font-size:14px; font-weight:600; cursor:pointer; font-family:inherit; }
  button:hover { filter:brightness(1.1); }
  button:disabled { opacity:.5; cursor:not-allowed; }
  #msg { padding:10px 12px; border-radius:6px; margin-bottom:14px; display:none; white-space:pre-wrap; font-size:13px; line-height:1.6; }
  #msg.ok { display:block; background:rgba(74,222,128,.08); border:1px solid rgba(74,222,128,.4); color:var(--ok); }
  #msg.err { display:block; background:rgba(248,113,113,.08); border:1px solid rgba(248,113,113,.4); color:var(--err); }
  #msg.warn { display:block; background:rgba(251,191,36,.08); border:1px solid rgba(251,191,36,.4); color:var(--warn); }
  .stats { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:12px; }
  .stat { background:var(--panel2); border:1px solid var(--line); border-radius:6px; padding:8px 14px; }
  .stat b { font-size:16px; }
  .stat span { color:var(--dim); font-size:12px; margin-left:6px; }
  pre { background:var(--panel2); border:1px solid var(--line); border-radius:6px; padding:12px; max-height:480px;
    overflow:auto; font-size:12px; line-height:1.5; font-family:Consolas,Menlo,monospace;
    white-space:pre-wrap; word-break:break-all; margin:0; }
  .toolbar { display:flex; gap:8px; margin-bottom:12px; flex-wrap:wrap; }
  button.ghost { background:var(--panel2); color:var(--fg); border:1px solid var(--line); font-weight:400; }
  .hidden { display:none; }
  .api { color:var(--dim); font-size:12.5px; line-height:1.9; word-break:break-all; }
  .api code { background:var(--panel2); border:1px solid var(--line); border-radius:4px; padding:1px 6px; color:var(--acc); }
</style>
</head>
<body>
<div class="wrap">
  <h1>TVBox 接口解密（PHP 服务版）</h1>
  <div class="sub">解密在服务器端完成：明文 JSON / ** Base64 壳 / 2423 Hex-AES-CBC 壳；支持接口地址抓取或粘贴文本，CORS 全开放，可被其它站点页面调用</div>

  <div id="msg"></div>

  <div class="panel">
    <h2>方式一：抓取接口地址（服务端抓取 + 解密）</h2>
    <label>接口地址（例如 https://…/config.txt）</label>
    <div style="display:flex; gap:10px; flex-wrap:wrap">
      <input type="text" id="url" placeholder="https://..." style="flex:1; min-width:240px">
      <button id="btnFetch">抓取并解密</button>
    </div>
  </div>

  <div class="panel">
    <h2>方式二：粘贴接口文本</h2>
    <label>把接口原始内容（密文或明文）整个粘贴进来；下方地址可选填，用于修复 ./ ../ 相对路径</label>
    <textarea id="paste" placeholder='2423……（Hex 密文）或 eyJ…（Base64）或 {"sites": …}（明文 JSON）'></textarea>
    <div style="margin-top:10px"><button id="btnDecrypt">解密粘贴内容</button></div>
  </div>

  <div class="panel hidden" id="resultPanel">
    <h2>解密结果</h2>
    <div class="stats" id="stats"></div>
    <div class="toolbar">
      <button id="btnDownload">下载 config.json</button>
      <button id="btnCopy" class="ghost">复制 JSON</button>
    </div>
    <pre id="out"></pre>
  </div>

  <div class="panel">
    <h2>接口用法（供其它 HTML 页面跨域调用，CORS 已全开放）</h2>
    <div class="api">
      服务端抓取并解密（返回明文 JSON）：<code>__API__?mode=decrypt&amp;url=&lt;接口地址&gt;</code><br>
      仅服务端抓取透传原文（浏览器本地解密）：<code>__API__?mode=fetch&amp;url=&lt;接口地址&gt;</code><br>
      解密粘贴内容（返回明文 JSON）：<code>POST __API__?mode=decrypt</code>，正文为密文文本<br>
      GitHub Pages 上的 <b>tvbox_decrypt.html</b> 已内置「PHP 解密服务」代理选项，填本页地址即可。
    </div>
  </div>
</div>
<script>
"use strict";
var API = location.pathname;
var $ = function (id) { return document.getElementById(id); };
var lastResult = null;

function msg(kind, text) { var el = $("msg"); el.className = kind; el.textContent = text; }

function statsHtml(obj) {
  var sites = Array.isArray(obj.sites) ? obj.sites : [];
  var csp = 0, http = 0, off = 0;
  sites.forEach(function (s) {
    var api = String(s.api || "");
    if (api.indexOf("csp_") === 0) csp++;
    else if (api.indexOf("http") === 0) http++;
    if (s.off) off++;
  });
  var extra = Object.keys(obj).filter(function (k) { return k !== "sites" && k !== "spider"; });
  return '<div class="stat"><b>' + sites.length + '</b><span>站点</span></div>' +
         '<div class="stat"><b>' + csp + '</b><span>csp 爬虫站</span></div>' +
         '<div class="stat"><b>' + http + '</b><span>http 站</span></div>' +
         '<div class="stat"><b>' + off + '</b><span>停用</span></div>' +
         '<div class="stat"><b>' + extra.length + '</b><span>顶层字段 ' +
           (extra.length ? "（" + extra.join(" / ") + "）" : "") + '</span></div>';
}

function showResult(text, note) {
  var obj;
  try { obj = JSON.parse(text); } catch (e) { obj = {}; }
  lastResult = text;
  $("out").textContent = text;
  $("stats").innerHTML = statsHtml(obj);
  $("resultPanel").classList.remove("hidden");
  msg("ok", "解密成功 ✓" + (note ? "\n" + note : ""));
}

function download() {
  if (!lastResult) return;
  var blob = new Blob([lastResult], { type: "application/json" });
  var a = document.createElement("a");
  a.href = URL.createObjectURL(blob);
  a.download = "config.json";
  a.click();
  URL.revokeObjectURL(a.href);
}
$("btnDownload").onclick = download;
$("btnCopy").onclick = function () {
  if (!lastResult) return;
  navigator.clipboard.writeText(lastResult).then(function () { msg("ok", "已复制到剪贴板 ✓"); });
};

$("btnFetch").onclick = async function () {
  var url = $("url").value.trim();
  if (!url) { msg("err", "请先填接口地址"); return; }
  if (!/^https?:\/\//i.test(url)) { msg("err", "地址要以 http:// 或 https:// 开头"); return; }
  var btn = this; btn.disabled = true;
  try {
    var r = await fetch(API + "?mode=decrypt&url=" + encodeURIComponent(url));
    var t = await r.text();
    if (!r.ok) {
      var e = "";
      try { e = JSON.parse(t).error || ""; } catch (err) { e = t; }
      throw new Error(e || ("HTTP " + r.status));
    }
    showResult(t);
  } catch (e) { msg("err", "解密失败：" + e.message); }
  btn.disabled = false;
};

$("btnDecrypt").onclick = async function () {
  var text = $("paste").value;
  if (!text.trim()) { msg("err", "请先粘贴接口内容"); return; }
  var btn = this; btn.disabled = true;
  try {
    var r = await fetch(API + "?mode=decrypt", {
      method: "POST",
      headers: { "Content-Type": "text/plain" },
      body: text
    });
    var t = await r.text();
    if (!r.ok) {
      var e = "";
      try { e = JSON.parse(t).error || ""; } catch (err) { e = t; }
      throw new Error(e || ("HTTP " + r.status));
    }
    showResult(t, $("url").value.trim() ? "已按接口地址修复相对路径" : "");
  } catch (e) { msg("err", "解密失败：" + e.message); }
  btn.disabled = false;
};
</script>
</body>
</html>
HTML;
    echo str_replace('__API__', $api, $html);
}

/* ================= HTTP 入口 ================= */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$mode = isset($_GET['mode']) ? (string)$_GET['mode'] : '';

try {
    if ($mode === 'fetch') {
        $url = trim((string)($_GET['url'] ?? ''));
        if ($url === '') throw new Exception('缺少 url 参数');
        header('Content-Type: text/plain; charset=utf-8');
        echo httpGet($url);
        exit;
    }
    if ($mode === 'decrypt') {
        $url = trim((string)($_GET['url'] ?? ''));
        $raw = ($url !== '') ? httpGet($url) : trim((string)file_get_contents('php://input'));
        if ($raw === '') throw new Exception('内容为空（未提供 url 参数或 POST 正文）');
        $obj = tvboxRun($url !== '' ? $url : null, $raw);
        header('Content-Type: text/plain; charset=utf-8');
        echo jsonPretty($obj);
        exit;
    }
    servePage();
} catch (Exception $e) {
    if ($mode === 'fetch') {
        http_response_code(502);
        header('Content-Type: text/plain; charset=utf-8');
        echo '抓取失败：' . $e->getMessage();
    } else {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
