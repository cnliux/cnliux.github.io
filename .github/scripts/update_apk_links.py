#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""检测 GitHub 仓库最新 Release，自动更新站内 APK 版本与下载地址。

覆盖范围：
  1. index.html 中 ``<!-- APK_BLOCK:{key}:START/END -->`` 标记块
     （当前版本 + 多线路下载地址 + 发布页）
  2. apps/<app>/index.html 应用详情页中的版本号、发布日期、文件大小、
     APK 文件名，以及所有下载 / 发布页链接

监控目标：
  - cnliux/tvbox       -> 聚合视频
  - cnliux/xbw         -> 小霸王TV
  - cnliux/MusicFreeTV -> MusicFreeTV

运行：  python .github/scripts/update_apk_links.py
环境变量：
  GITHUB_TOKEN   可选，提高 GitHub API 限额
  HTML_FILE      首页路径，默认仓库根 index.html
  APK_FIXTURES   可选，JSON 文件（key -> release 对象），用于离线测试
  GITHUB_OUTPUT  GitHub Actions 输出 changed / files
"""

import json
import os
import re
import sys
import urllib.request
import urllib.error
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

TARGETS = {
    "tvbox": {
        "repo": "cnliux/tvbox",
        "page": "apps/juhe/index.html",
        "apk_pattern": r"\.apk$",
        # 优先选正式包，避免选中 app-debug.apk 之类的调试包
        "asset_prefer": r"^juhe-video-.*\.apk$",
        "cdn_prefixes": [
            ("官方下载", "https://cors.isteed.cc/github.com"),
            ("镜像下载", "https://ghfast.top"),
            ("GitHub下载", "https://ghfile.geekertao.top"),
        ],
    },
    "xbw": {
        "repo": "cnliux/xbw",
        "page": "apps/xbw/index.html",
        "apk_pattern": r"\.apk$",
        "asset_prefer": r"^app-release\.apk$",
        "cdn_prefixes": [
            ("官方下载", "https://ghfast.top"),
            ("镜像下载", "https://gh.h233.eu.org"),
            ("GitHub下载", "https://ghproxy.it"),
        ],
    },
    "musicfree": {
        "repo": "cnliux/MusicFreeTV",
        "page": "apps/musicfree/index.html",
        "apk_pattern": r"\.apk$",
        "asset_prefer": r"^app-release\.apk$",
        "cdn_prefixes": [
            ("官方下载", "https://ghfast.top"),
            ("镜像下载", "https://gh.h233.eu.org"),
            ("GitHub下载", "https://ghproxy.it"),
        ],
    },
}

HTML_FILE = Path(os.environ.get("HTML_FILE", ROOT / "index.html"))


def fetch_latest_release(repo: str, key: str) -> dict:
    """取最新 Release；APK_FIXTURES 存在时用本地夹具，便于离线验证。"""
    fixtures = os.environ.get("APK_FIXTURES")
    if fixtures:
        data = json.loads(Path(fixtures).read_text(encoding="utf-8"))
        if key not in data:
            raise RuntimeError(f"夹具文件缺少 {key} 的 Release 数据")
        return data[key]

    url = f"https://api.github.com/repos/{repo}/releases/latest"
    req = urllib.request.Request(url, headers={
        "Accept": "application/vnd.github+json",
        "User-Agent": "apk-release-updater/1.0",
    })
    token = os.environ.get("GITHUB_TOKEN")
    if token:
        req.add_header("Authorization", f"Bearer {token}")
    try:
        with urllib.request.urlopen(req, timeout=20) as resp:
            return json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"{repo}: HTTP {e.code} {e.reason}")
    except urllib.error.URLError as e:
        raise RuntimeError(f"{repo}: 网络错误 {e.reason}")


def pick_asset(cfg: dict, release: dict) -> dict:
    """从 Release 资产里挑正式 APK（优先 asset_prefer，其次非 debug，最后取第一个）。"""
    apks = [
        a for a in release.get("assets", [])
        if re.search(cfg["apk_pattern"], a.get("name", ""), re.I)
    ]
    if not apks:
        raise RuntimeError(f"{cfg['repo']}: 最新 Release {release.get('tag_name')} 无 APK 资产")

    prefer = [a for a in apks if re.search(cfg["asset_prefer"], a["name"], re.I)]
    stable = [a for a in apks if "debug" not in a["name"].lower()]
    return (prefer or stable or apks)[0]


def asset_info(asset: dict) -> tuple:
    """返回 (文件名, 大小文本, 发布日期)。"""
    name = asset["name"]
    size_mb = f"{int(asset.get('size') or 0) / 1048576:.1f} MB"
    return name, size_mb


def build_url(prefix: str, repo: str, tag: str, filename: str) -> str:
    return f"{prefix.rstrip('/')}/{repo}/releases/download/{tag}/{filename}"


def render_block(key: str, cfg: dict, release: dict, asset: dict, indent: str = "") -> str:
    tag = release.get("tag_name", "")
    name = asset["name"]
    lines = [f'{indent}<!-- APK_BLOCK:{key}:START -->']
    lines.append(f'{indent}<p class="apk-version">当前版本：<b>{tag}</b>（{name}）</p>')
    lines.append(f'{indent}<div class="download-links">')
    # 与 index.html 现有样式保持一致：按 CDN 顺序分别使用 fa-download / fa-cloud-download-alt / fa-code-branch
    icons = ["fa-download", "fa-cloud-download-alt", "fa-code-branch"]
    for i, (label, prefix) in enumerate(cfg["cdn_prefixes"]):
        url = build_url(prefix, cfg["repo"], tag, name)
        icon = icons[i] if i < len(icons) else "fa-download"
        lines.append(
            f'{indent}    <a href="{url}" class="download-btn">'
            f'<i class="fas {icon}"></i> {label}</a>'
        )
    lines.append(
        f'{indent}    <a href="https://github.com/{cfg["repo"]}/releases/tag/{tag}" '
        f'class="download-btn"><i class="fas fa-external-link-alt"></i> 发布页</a>'
    )
    lines.append(f'{indent}</div>')
    lines.append(f'{indent}<!-- APK_BLOCK:{key}:END -->')
    return "\n".join(lines)


def replace_block(html: str, key: str, new_block: str) -> str:
    pattern = re.compile(
        rf"(?P<indent>[ \t]*)<!-- APK_BLOCK:{key}:START -->"
        rf".*?<!-- APK_BLOCK:{key}:END -->",
        re.S,
    )
    if not pattern.search(html):
        raise RuntimeError(f"HTML 中找不到 {key} 的标记块，请先插入占位标记")
    return pattern.sub(new_block, html)


def update_app_page(cfg: dict, release: dict, asset: dict) -> bool:
    """更新应用详情页的版本号、文件名、大小、日期与全部下载/发布页链接。

    采用「定向替换」：只处理属于该仓库的 release 链接，以及页面内的版本、
    大小、日期文本，不会动到其它仓库或无关内容。
    """
    path = ROOT / cfg["page"]
    if not path.exists():
        print(f"[跳过] 页面不存在: {cfg['page']}", file=sys.stderr)
        return False

    html = path.read_text(encoding="utf-8")
    original = html
    repo = cfg["repo"]
    tag = release.get("tag_name", "")
    name, size_mb = asset_info(asset)
    date = (release.get("published_at") or "")[:10]

    # 探测页面里当前的 tag 与 APK 文件名（用于替换散落在正文里的版本号/文件名）
    old_tag = None
    m = re.search(re.escape(repo) + r'/releases/(?:download|tag)/([^"/?\s]+)', html)
    if m:
        old_tag = m.group(1)
    else:
        m = re.search(r"\bv\d+\.\d+\.\d+\b", html)
        old_tag = m.group(0) if m else None

    old_name = None
    m = re.search(re.escape(repo) + r'/releases/download/[^/"]+/([^"?\s]+\.apk)', html)
    if m:
        old_name = m.group(1)

    # 1. 下载链接：保留原有 CDN 前缀，只替换 tag 与文件名
    dl_pat = re.compile(
        r'(https?://[^"\s]*?' + re.escape(repo) + r'/releases/download/)[^/"\s]+/[^"\s]*?\.apk'
    )
    html = dl_pat.sub(lambda mm: mm.group(1) + tag + "/" + name, html)

    # 2. 发布页链接
    tag_pat = re.compile(
        r'(https?://[^"\s]*?' + re.escape(repo) + r'/releases/tag/)[^"\s?]+'
    )
    html = tag_pat.sub(lambda mm: mm.group(1) + tag, html)

    # 3. 正文里的版本号（meta、float-chip、下载面板描述、文件名内嵌版本）
    if old_tag and old_tag != tag:
        html = html.replace(old_tag, tag)
    if old_name and old_name != name:
        html = html.replace(old_name, name)

    # 4. 文件大小（26.0 MB / 文件约 26 MB 等统一为带一位小数的实际大小）
    html = re.sub(r"\d+(?:\.\d+)?\s*MB", size_mb, html)

    # 5. 发布日期
    if date:
        html = re.sub(r"\d{4}-\d{2}-\d{2}", date, html)

    if html == original:
        print(f"[不变] {cfg['page']}: {tag}")
        return False

    path.write_text(html, encoding="utf-8")
    print(f"[更新] {cfg['page']}: {tag} / {name} / {size_mb}" + (f" / {date}" if date else ""))
    return True


def main():
    html = HTML_FILE.read_text(encoding="utf-8")
    changed_files = []

    for key, cfg in TARGETS.items():
        try:
            release = fetch_latest_release(cfg["repo"], key)
            asset = pick_asset(cfg, release)
        except RuntimeError as e:
            print(f"[跳过] {e}", file=sys.stderr)
            continue

        # 首页标记块
        old_match = re.search(
            rf"(?P<indent>[ \t]*)<!-- APK_BLOCK:{key}:START -->"
            rf".*?<!-- APK_BLOCK:{key}:END -->",
            html, re.S,
        )
        indent = old_match.group("indent") if old_match else ""
        new_block = render_block(key, cfg, release, asset, indent)
        if old_match and old_match.group(0) == new_block:
            print(f"[不变] index.html {key}: {release.get('tag_name')}")
        else:
            html = replace_block(html, key, new_block)
            if "index.html" not in changed_files:
                changed_files.append("index.html")
            print(f"[更新] index.html {key}: {release.get('tag_name')} / {asset['name']}")

        # 应用详情页
        if update_app_page(cfg, release, asset) and cfg["page"] not in changed_files:
            changed_files.append(cfg["page"])

    if "index.html" in changed_files:
        HTML_FILE.write_text(html, encoding="utf-8")

    changed = bool(changed_files)
    gh_output = os.environ.get("GITHUB_OUTPUT")
    if gh_output:
        with open(gh_output, "a", encoding="utf-8") as out:
            out.write(f"changed={'true' if changed else 'false'}\n")
            out.write("files=" + " ".join(changed_files) + "\n")

    print(f"改动文件: {', '.join(changed_files) if changed_files else '无'}")


if __name__ == "__main__":
    try:
        main()
    except Exception as e:
        print(f"[错误] {e}", file=sys.stderr)
        sys.exit(1)
