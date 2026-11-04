"""A small Markdown reader for docs on the phone: headings, tables, lists, code, quotes, links, images. Everything is
escaped first, so a doc can never inject a script into the page."""
from __future__ import annotations

import html
import re


def _safe(url: str) -> str:
    return "#" if re.match(r"\s*(javascript|data|vbscript):", url, re.I) else url.replace('"', "%22")


def _inline(s: str) -> str:
    s = html.escape(s, quote=True)
    codes: list[str] = []

    def keep(m):
        codes.append(m.group(1))
        return f"\0{len(codes) - 1}\0"

    s = re.sub(r"`([^`]+)`", keep, s)
    s = re.sub(r"!\[([^\]]*)\]\(([^)\s]+)\)", lambda m: f'<img alt="{m.group(1)}" src="{_safe(m.group(2))}">', s)
    s = re.sub(r"\[([^\]]+)\]\(([^)\s]+)\)", lambda m: f'<a href="{_safe(m.group(2))}">{m.group(1)}</a>', s)
    s = re.sub(r"\*\*([^*]+)\*\*", r"<b>\1</b>", s)
    s = re.sub(r"(?<![\w*])\*([^*\s][^*]*)\*(?![\w*])", r"<i>\1</i>", s)
    return re.sub(r"\0(\d+)\0", lambda m: f"<code>{codes[int(m.group(1))]}</code>", s)


def _cells(line: str) -> list[str]:
    return [c.strip() for c in re.split(r"(?<!\\)\|", line.strip().strip("|"))]


def render(text: str) -> str:
    lines, out, i = text.splitlines(), [], 0
    while i < len(lines):
        s = lines[i].strip()
        if not s:
            i += 1
        elif s.startswith("```"):
            i += 1
            code = []
            while i < len(lines) and not lines[i].strip().startswith("```"):
                code.append(lines[i])
                i += 1
            i += 1
            out.append("<pre><code>" + html.escape("\n".join(code), quote=False) + "</code></pre>")
        elif m := re.match(r"(#{1,6})\s+(.*)", s):
            n = len(m.group(1))
            out.append(f"<h{n}>{_inline(m.group(2))}</h{n}>")
            i += 1
        elif s.startswith("|") and i + 1 < len(lines) and re.fullmatch(r"[\s|:\-]+", lines[i + 1].strip() or "x"):
            head = _cells(s)
            i += 2
            body = []
            while i < len(lines) and lines[i].strip().startswith("|"):
                body.append(_cells(lines[i]))
                i += 1
            out.append('<div class="tw"><table><thead><tr>' + "".join(f"<th>{_inline(c)}</th>" for c in head) + "</tr></thead><tbody>"
                       + "".join("<tr>" + "".join(f"<td>{_inline(c)}</td>" for c in r) + "</tr>" for r in body) + "</tbody></table></div>")
        elif re.fullmatch(r"-{3,}|\*{3,}", s):
            out.append("<hr>")
            i += 1
        elif s.startswith(">"):
            q = []
            while i < len(lines) and lines[i].strip().startswith(">"):
                q.append(lines[i].strip().lstrip("> "))
                i += 1
            out.append("<blockquote>" + _inline(" ".join(q)) + "</blockquote>")
        elif re.match(r"([-*]|\d+\.)\s", s):
            tag = "ol" if s[0].isdigit() else "ul"
            items: list[str] = []
            while i < len(lines):
                t = lines[i].strip()
                if re.match(r"([-*]|\d+\.)\s", t):
                    items.append(re.sub(r"^([-*]|\d+\.)\s+", "", t))
                elif t and lines[i].startswith((" ", "\t")) and items:
                    items[-1] += " " + t
                else:
                    break
                i += 1
            out.append(f"<{tag}>" + "".join(f"<li>{_inline(x)}</li>" for x in items) + f"</{tag}>")
        else:
            para = [s]
            i += 1
            while i < len(lines) and lines[i].strip() and not re.match(r"(#{1,6}\s|```|\||>|[-*]\s|\d+\.\s)", lines[i].strip()):
                para.append(lines[i].strip())
                i += 1
            out.append("<p>" + _inline(" ".join(para)) + "</p>")
    return "\n".join(out)
