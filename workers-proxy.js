/**
 * TVBox / IPTV 跨域代理 — Cloudflare Workers 版
 * ============================================
 *
 * 部署步骤（免费，无需信用卡）：
 *   1. 注册并登录 https://dash.cloudflare.com → Workers & Pages → Create Worker
 *   2. 名字随意（如 tv-proxy），点 Deploy 后再点 Edit code
 *   3. 把本文件全部代码粘贴进去，替换默认内容，点 Deploy
 *   4. 记下你的域名，形如 https://tv-proxy.<你的子域>.workers.dev
 *
 * 使用方式（在 tvbox_decrypt.html / live 播放器的「自定义」代理里填）：
 *   查询参数式：https://tv-proxy.xxx.workers.dev/proxy?url={url}
 *   路径式：    https://tv-proxy.xxx.workers.dev/{url}
 *   （{url} 会自动替换成编码后的目标地址；也兼容不编码的裸地址）
 *
 * 可选安全加固（防止别人白嫖你的额度）：
 *   把下面的 ALLOW_TOKEN 改成一个随机字符串，然后在代理地址后追加 &key=你的token
 *   例如：https://tv-proxy.xxx.workers.dev/proxy?url={url}&key=my-secret-123
 *   留空 "" 表示不校验。
 */

const ALLOW_TOKEN = ""; // 例如 "my-secret-123"；留空则不校验

// 允许代理的协议
const ALLOWED_PROTOCOLS = new Set(["http:", "https:"]);

// 简单防 SSRF：拒绝内网地址
const BLOCKED_HOST_PATTERNS = [
  /^localhost$/i,
  /^127\./,
  /^10\./,
  /^192\.168\./,
  /^172\.(1[6-9]|2\d|3[01])\./,
  /^169\.254\./,
  /^\[?::1\]?$/,
  /\.local$/i,
];

function isBlockedHost(hostname) {
  return BLOCKED_HOST_PATTERNS.some((re) => re.test(hostname));
}

function checkToken(request, urlObj) {
  if (!ALLOW_TOKEN) return null; // 未启用
  const key = urlObj.searchParams.get("key") || request.headers.get("x-proxy-key");
  if (key === ALLOW_TOKEN) return null;
  return new Response(JSON.stringify({ error: "unauthorized", hint: "追加 &key=你的token" }), {
    status: 401,
    headers: { "content-type": "application/json; charset=utf-8", ...corsHeaders(request) },
  });
}

function corsHeaders(request) {
  const origin = request.headers.get("origin") || "*";
  return {
    "access-control-allow-origin": origin,
    "access-control-allow-methods": "GET, HEAD, OPTIONS",
    "access-control-allow-headers": "*",
    "access-control-max-age": "86400",
  };
}

function extractTarget(request, urlObj) {
  // 1) 查询参数 ?url=xxx（编码或未编码均可）
  let raw = urlObj.searchParams.get("url") || urlObj.searchParams.get("u");
  // 2) 路径式 /https://xxx 或 /https%3A%2F%2Fxxx
  if (!raw) {
    const path = decodeURIComponent(urlObj.pathname).replace(/^\/+/, "");
    if (/^https?:\/\//i.test(path)) raw = path;
  }
  if (!raw) return null;
  try {
    return new URL(raw);
  } catch {
    return null;
  }
}

export default {
  async fetch(request) {
    const urlObj = new URL(request.url);

    // 预检请求
    if (request.method === "OPTIONS") {
      return new Response(null, { status: 204, headers: corsHeaders(request) });
    }

    if (request.method !== "GET" && request.method !== "HEAD") {
      return new Response(JSON.stringify({ error: "method_not_allowed" }), {
        status: 405,
        headers: { "content-type": "application/json; charset=utf-8", ...corsHeaders(request) },
      });
    }

    const unauthorized = checkToken(request, urlObj);
    if (unauthorized) return unauthorized;

    const target = extractTarget(request, urlObj);
    if (!target || !ALLOWED_PROTOCOLS.has(target.protocol)) {
      return new Response(
        JSON.stringify({
          error: "invalid_url",
          usage: "GET /proxy?url=<目标地址>  或  GET /<目标地址>",
        }),
        { status: 400, headers: { "content-type": "application/json; charset=utf-8", ...corsHeaders(request) } }
      );
    }

    if (isBlockedHost(target.hostname)) {
      return new Response(JSON.stringify({ error: "blocked_host" }), {
        status: 403,
        headers: { "content-type": "application/json; charset=utf-8", ...corsHeaders(request) },
      });
    }

    // 转发请求：透传 Range（视频拖动需要）等头，自定义 UA 减少被拒
    const headers = new Headers();
    const passthrough = ["range", "accept", "accept-language", "referer"];
    for (const name of passthrough) {
      const v = request.headers.get(name);
      if (v) headers.set(name, v);
    }
    headers.set("user-agent", request.headers.get("user-agent") || "Mozilla/5.0 (SmartTV)");
    if (!headers.has("referer")) {
      try {
        headers.set("referer", target.origin + "/");
      } catch {}
    }

    const upstream = await fetch(target.href, {
      method: request.method,
      headers,
      redirect: "follow",
    });

    // 透传上游响应，注入 CORS 头；content-encoding 由 fetch 自动解压，需去掉对应头
    const respHeaders = new Headers(upstream.headers);
    respHeaders.delete("content-encoding");
    respHeaders.delete("content-length");
    respHeaders.delete("access-control-allow-origin");
    for (const [k, v] of Object.entries(corsHeaders(request))) respHeaders.set(k, v);

    return new Response(request.method === "HEAD" ? null : upstream.body, {
      status: upstream.status,
      statusText: upstream.statusText,
      headers: respHeaders,
    });
  },
};
