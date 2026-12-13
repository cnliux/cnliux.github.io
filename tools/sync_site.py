#!/usr/bin/env python3
"""把 top.html / bottom.html 的结构嵌入各导航页（方案A：构建时静态嵌入）。

- 只维护 top.html、top.css、bottom.html、bottom.css 这一处来源。
- 修改后运行：  python tools/sync_site.py
- 脚本会按页面层级改写相对链接，并给顶部当前导航项加 active。
- 纯静态输出，本地 file:// 与线上 http(s) 都正常显示。
"""
from pathlib import Path
import os
import re

ROOT = Path(__file__).resolve().parents[1]

TOP = (ROOT / "top.html").read_text(encoding="utf-8")
BOTTOM = (ROOT / "bottom.html").read_text(encoding="utf-8")

top_match = re.search(r'<header class="site-top">.*?</header>', TOP, re.S)
if not top_match:
    raise SystemExit("top.html 中找不到 <header class=\"site-top\">")
TOP_HEADER = top_match.group(0)

bottom_match = re.search(r'<footer class="site-foot">.*?</footer>', BOTTOM, re.S)
if not bottom_match:
    raise SystemExit("bottom.html 中找不到 <footer class=\"site-foot\">")
BOTTOM_FOOTER = bottom_match.group(0)

# 页 → 相对根目录的前缀
PAGES = {
    "index.html": "",
    "tvbox_decrypt.html": "",
    "live/index.html": "../",
    "guestbook/index.html": "../",
    "m3u/index.html": "../",
    "mv/index.html": "../",
    "apps/juhe/index.html": "../../",
    "apps/xbw/index.html": "../../",
    "apps/musicfree/index.html": "../../",
}

# top.html / bottom.html 里的站点路径 → 相对目标文件
TARGETS = {
    "/": "index.html",
    "/tvbox_decrypt.html": "tvbox_decrypt.html",
    "/live/": "live/index.html",
    "/m3u": "m3u/index.html",
    "/guestbook/": "guestbook/index.html",
    "/apps/juhe/": "apps/juhe/index.html",
    "/apps/xbw/": "apps/xbw/index.html",
    "/apps/musicfree/": "apps/musicfree/index.html",
}


def add_active(header: str, key: str) -> str:
    pattern = re.compile(
        r'(<(?:a|summary)\b[^>]*\bdata-nav="' + re.escape(key) + r'"[^>]*)(>)'
    )

    def repl(match_obj):
        tag = match_obj.group(1)
        if 'class="' in tag:
            tag = tag.replace('class="', 'class="active ', 1)
        else:
            tag += ' class="active"'
        return tag + ' aria-current="page"' + match_obj.group(2)

    return pattern.sub(repl, header, count=1)


def rewrite_links(html: str, prefix: str) -> str:
    # 只改写以 / 开头的站内路径（href="/..." 或 href="/.../..."）
    return re.sub(r'href="(/[^"]*)"', lambda mm: _map(mm.group(1), prefix), html)


def _map(path: str, prefix: str) -> str:
    if path in TARGETS:
        return 'href="' + prefix + TARGETS[path] + '"'
    return 'href="' + path + '"'


def ensure_css_link(html: str, page: str, css_file: str) -> str:
    rel = os.path.relpath(ROOT / css_file, path_parent(page)).replace("\\", "/")
    link = f'<link rel="stylesheet" href="{rel}">'
    if f'href="{rel}"' in html:
        return html
    # 插到 </head> 前
    return html.replace("</head>", link + "\n</head>", 1)


def path_parent(page: str):
    return (ROOT / page).parent


def main():
    for page, prefix in PAGES.items():
        path = ROOT / page
        html = path.read_text(encoding="utf-8")

        body = re.search(r'<body[^>]*\bdata-nav="([^"]+)"', html)
        key = body.group(1) if body else ""

        # 顶部
        header = TOP_HEADER
        header = rewrite_links(header, prefix)
        if key:
            header = add_active(header, key)
        top_block = '<!-- TOP:START -->\n<div id="site-top">\n' + header + '\n</div>\n<!-- TOP:END -->'

        # 底部
        footer = rewrite_links(BOTTOM_FOOTER, prefix)
        foot_block = '<!-- FOOT:START -->\n<div id="site-foot">\n' + footer + '\n</div>\n<!-- FOOT:END -->'

        # 替换（兼容 iframe 占位或已有嵌入块）
        top_marker = re.compile(r'<!-- TOP:START -->[\s\S]*?<!-- TOP:END -->')
        if top_marker.search(html):
            html = top_marker.sub(lambda _m: top_block, html, count=1)
        else:
            raise SystemExit(f"{page}: 找不到 TOP 块")

        foot_marker = re.compile(r'<!-- FOOT:START -->[\s\S]*?<!-- FOOT:END -->')
        if foot_marker.search(html):
            html = foot_marker.sub(lambda _m: foot_block, html, count=1)
        else:
            # mv 等原本没有底部的页面：在 </body> 前补上，保证全站统一
            if "</body>" in html:
                html = html.replace("</body>", "\n" + foot_block + "\n</body>", 1)
            else:
                print(f"{page}: 无 </body>，跳过底部")

        # 确保 css 链接
        html = ensure_css_link(html, page, "top.css")
        html = ensure_css_link(html, page, "bottom.css")

        path.write_text(html, encoding="utf-8")
        print(f"synced {page} (active={key or '-'})")


if __name__ == "__main__":
    main()
