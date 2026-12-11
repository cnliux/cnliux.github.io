#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
检测 GitHub 仓库最新 Release，替换 index.html 中 APK_BLOCK 标记之间的下载区内容。
监控目标：
  - cnliux/tvbox -> 聚合视频手机/TV版本
  - cnliux/xbw   -> 小霸王TV
"""

import json
import os
import re
import sys
import urllib.request
import urllib.error

TARGETS = {
    "tvbox": {
        "repo": "cnliux/tvbox",
        "apk_pattern": r"\.apk$",
        "cdn_prefixes": [
            ("官方下载",   "https://cors.isteed.cc/github.com"),
            ("镜像下载",   "https://ghfast.top"),
            ("GitHub下载", "https://ghfile.geekertao.top"),
        ],
    },
    "xbw": {
        "repo": "cnliux/xbw",
        "apk_pattern": r"\.apk$",
        "cdn_prefixes": [
            ("官方下载",   "https://ghfast.top"),
            ("镜像下载",   "https://gh.h233.eu.org"),
            ("GitHub下载", "https://ghproxy.it"),
        ],
    },
    "musicfree": {
        "repo": "cnliux/MusicFreeTV",
        "apk_pattern": r"\.apk$",
        "cdn_prefixes": [
            ("官方下载",   "https://ghfast.top"),
            ("镜像下载",   "https://gh.h233.eu.org"),
            ("GitHub下载", "https://ghproxy.it"),
        ],
    },
}

HTML_FILE = os.environ.get("HTML_FILE", "index.html")


def fetch_latest_release(repo: str) -> dict:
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


def build_url(prefix: str, repo: str, tag: str, filename: str) -> str:
    return f"{prefix.rstrip('/')}/{repo}/releases/download/{tag}/{filename}"


def render_block(key: str, cfg: dict, release: dict, indent: str = "") -> str:
    tag = release.get("tag_name", "")
    apks = [
        a for a in release.get("assets", [])
        if re.search(cfg["apk_pattern"], a.get("name", ""), re.I)
    ]
    if not apks:
        raise RuntimeError(f"{cfg['repo']}: 最新 Release {tag} 无 APK 资产")

    apk = apks[0]
    name = apk["name"]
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


def main():
    with open(HTML_FILE, "r", encoding="utf-8") as f:
        html = f.read()

    changed = False
    for key, cfg in TARGETS.items():
        try:
            release = fetch_latest_release(cfg["repo"])
        except RuntimeError as e:
            print(f"[跳过] {e}", file=sys.stderr)
            continue

        old_match = re.search(
            rf"(?P<indent>[ \t]*)<!-- APK_BLOCK:{key}:START -->"
            rf".*?<!-- APK_BLOCK:{key}:END -->",
            html, re.S,
        )
        indent = old_match.group("indent") if old_match else ""
        new_block = render_block(key, cfg, release, indent)
        if old_match and old_match.group(0) == new_block:
            print(f"[不变] {key}: {release.get('tag_name')}")
            continue

        html = replace_block(html, key, new_block)
        changed = True
        print(f"[更新] {key}: {release.get('tag_name')}")

    if changed:
        with open(HTML_FILE, "w", encoding="utf-8") as f:
            f.write(html)

    gh_output = os.environ.get("GITHUB_OUTPUT")
    if gh_output:
        with open(gh_output, "a", encoding="utf-8") as out:
            out.write(f"changed={'true' if changed else 'false'}\n")


if __name__ == "__main__":
    try:
        main()
    except Exception as e:
        print(f"[错误] {e}", file=sys.stderr)
        sys.exit(1)
