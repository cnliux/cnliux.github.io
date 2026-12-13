#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""根据最新的 tv.m3u 自动生成 live/channels.js（window.LIVE_DATA）。

数据来源优先级：
  1. --url / TV_M3U_URL：远程最新 tv.m3u（默认走 GitHub raw，拿到线上最新版本）
  2. --source：仓库内 tv.m3u（由 iptv.yml 每 3 小时同步，作为远程失败时的回退）

输出格式与 live/index.html 的约定保持一致：
  window.LIVE_DATA={"updated":"YYYY-MM-DD","channels":[{"n","g","l","u"}],"groups":[...]};

幂等：生成内容与现有文件一致时不写入，并输出 changed=false，避免无意义提交。
安全：解析出的频道数低于 MIN_CHANNELS 视为源异常，拒绝覆盖已有数据。

用法：
  python .github/scripts/gen_channels.py
  python .github/scripts/gen_channels.py --source tv.m3u --output live/channels.js --url ''
环境变量：
  TV_M3U_URL     远程 tv.m3u 地址
  CHANNELS_DATE  覆盖 updated 日期（YYYY-MM-DD），默认北京时间当天
  GITHUB_OUTPUT  GitHub Actions 输出 changed / channels / lines / groups
"""

import argparse
import json
import os
import re
import sys
import urllib.request
from collections import Counter, OrderedDict
from datetime import datetime, timedelta, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
DEFAULT_SOURCE = ROOT / "tv.m3u"
DEFAULT_OUTPUT = ROOT / "live" / "channels.js"
DEFAULT_URL = "https://raw.githubusercontent.com/cnliux/cnliux.github.io/main/tv.m3u"

MAX_LINES = 8        # 每个频道最多保留的线路数，与既有数据格式一致
MIN_CHANNELS = 100   # 低于此数量视为源异常，拒绝覆盖现有数据

EXTINF_NAME = re.compile(r",([^,]*)$")
EXTINF_GROUP = re.compile(r'group-title="([^"]*)"')
EXTINF_LOGO = re.compile(r'tvg-logo="([^"]*)"')
URL_LINE = re.compile(r"^https?://", re.I)


def today():
    """北京时间当天日期，作为 updated 字段。"""
    return datetime.now(timezone(timedelta(hours=8))).strftime("%Y-%m-%d")


def parse_m3u(text, updated=None):
    """解析 M3U 文本，返回可直接 JSON 序列化的数据字典。"""
    channels = OrderedDict()
    groups = Counter()
    pending = None

    for raw in text.splitlines():
        line = raw.strip()
        if line.startswith("#EXTINF:"):
            m = EXTINF_NAME.search(line)
            name = (m.group(1) if m else line[8:]).strip()
            g = EXTINF_GROUP.search(line)
            group = g.group(1) if g else "未分类"
            logo = EXTINF_LOGO.search(line)
            pending = (name, group, logo.group(1) if logo else "")
        elif line and not line.startswith("#") and URL_LINE.match(line) and pending:
            name, group, logo = pending
            item = channels.setdefault(
                name, {"n": name, "g": group, "l": logo, "u": []}
            )
            if line not in item["u"] and len(item["u"]) < MAX_LINES:
                item["u"].append(line)
                groups[group] += 1
            pending = None

    return {
        "updated": updated or today(),
        "channels": list(channels.values()),
        "groups": sorted(groups),
    }


def render(data):
    """渲染成 channels.js 文件内容。"""
    return (
        "window.LIVE_DATA="
        + json.dumps(data, ensure_ascii=False, separators=(",", ":"))
        + ";\n"
    )


def fetch(url):
    req = urllib.request.Request(url, headers={"User-Agent": "gen-channels/1.0"})
    with urllib.request.urlopen(req, timeout=30) as resp:
        return resp.read().decode("utf-8", errors="ignore")


def load_text(url, source):
    """优先取远程最新源，失败时回退仓库内文件。"""
    if url:
        try:
            text = fetch(url)
            if text.strip():
                print(f"[来源] 远程 {url}（{len(text)} 字符）")
                return text
            print("[警告] 远程源为空，回退本地文件", file=sys.stderr)
        except Exception as exc:
            print(f"[警告] 远程源拉取失败：{exc}，回退本地文件", file=sys.stderr)

    path = Path(source)
    text = path.read_text(encoding="utf-8", errors="ignore")
    print(f"[来源] 本地 {path}（{len(text)} 字符）")
    return text


def main():
    parser = argparse.ArgumentParser(description="从 tv.m3u 生成 live/channels.js")
    parser.add_argument("--url", default=os.environ.get("TV_M3U_URL", DEFAULT_URL))
    parser.add_argument("--source", default=str(DEFAULT_SOURCE))
    parser.add_argument("--output", default=str(DEFAULT_OUTPUT))
    parser.add_argument("--date", default=os.environ.get("CHANNELS_DATE"))
    args = parser.parse_args()

    text = load_text(args.url, args.source)
    data = parse_m3u(text, args.date)

    total_channels = len(data["channels"])
    total_lines = sum(len(c["u"]) for c in data["channels"])
    print(
        f"[解析] {total_channels} 频道 / {total_lines} 线路 / "
        f"{len(data['groups'])} 分组 / updated={data['updated']}"
    )

    if total_channels < MIN_CHANNELS:
        print(
            f"[错误] 频道数 {total_channels} < {MIN_CHANNELS}，疑似源异常，拒绝覆盖现有数据",
            file=sys.stderr,
        )
        return 1

    content = render(data)
    output = Path(args.output)
    old = output.read_text(encoding="utf-8") if output.exists() else ""
    changed = content != old
    if changed:
        output.write_text(content, encoding="utf-8")
    print(("[更新] " if changed else "[不变] ") + str(output))

    gh_output = os.environ.get("GITHUB_OUTPUT")
    if gh_output:
        with open(gh_output, "a", encoding="utf-8") as out:
            out.write(f"changed={'true' if changed else 'false'}\n")
            out.write(f"channels={total_channels}\n")
            out.write(f"lines={total_lines}\n")
            out.write(f"groups={len(data['groups'])}\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
