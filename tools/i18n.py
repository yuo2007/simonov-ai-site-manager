#!/usr/bin/env python3
"""Translation helper without wp-cli/gettext.

    python tools/i18n.py pot          # extract strings -> languages/<domain>.pot
    python tools/i18n.py mo           # compile every languages/*.po -> .mo
    python tools/i18n.py check        # every .po covers every .pot entry, placeholders and tags match

Understands __, _e, esc_html__, esc_html_e, esc_attr__, esc_attr_e, _x, _n with the plugin's
text domain, plus "translators:" comments right above the call.
"""
import ast
import pathlib
import re
import struct
import sys

ROOT = pathlib.Path(__file__).resolve().parents[1]
DOMAIN = "simonov-ai-site-manager"
LANG = ROOT / "languages"
SKIP = {"tests", "tools", "vendor", "node_modules", ".git", "dist", ".distbuild"}

STR = r"'(?:[^'\\]|\\.)*'|\"(?:[^\"\\]|\\.)*\""
DOM = r"\s*,\s*'" + DOMAIN + r"'\s*\)"
SIMPLE = re.compile(r"\b(__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(\s*(" + STR + r")" + DOM, re.S)
CTX = re.compile(r"\b_x\(\s*(" + STR + r")\s*,\s*(" + STR + r")" + DOM, re.S)
PLURAL = re.compile(r"\b_n\(\s*(" + STR + r")\s*,\s*(" + STR + r")\s*,\s*[^,]+" + DOM, re.S)
TCOMMENT = re.compile(r"/\*\s*translators:(.*?)\*/", re.S)
PH = re.compile(r"%(?:\d+\$)?[sd]")


def php_str(lit):
    q, body = lit[0], lit[1:-1]
    if q == "'":
        return body.replace("\\'", "'").replace("\\\\", "\\")
    return ast.literal_eval('"' + body + '"')


def po_esc(s):
    return s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n").replace("\t", "\\t")


def extract():
    entries = {}
    for f in sorted(ROOT.rglob("*.php")):
        if SKIP & set(f.relative_to(ROOT).parts):
            continue
        src = f.read_text(encoding="utf-8")
        rel = f.relative_to(ROOT).as_posix()
        for rx, kind in ((SIMPLE, "s"), (CTX, "x"), (PLURAL, "n")):
            for m in rx.finditer(src):
                line = src.count("\n", 0, m.start()) + 1
                before = src[max(0, m.start() - 400):m.start()]
                cm = list(TCOMMENT.finditer(before))
                comment = cm[-1].group(1).strip() if cm and before[cm[-1].end():].count("\n") <= 3 else ""
                if kind == "s":
                    key = ("", php_str(m.group(2)), "")
                elif kind == "x":
                    key = (php_str(m.group(2)), php_str(m.group(1)), "")
                else:
                    key = ("", php_str(m.group(1)), php_str(m.group(2)))
                e = entries.setdefault(key, {"refs": [], "comment": ""})
                e["refs"].append(f"{rel}:{line}")
                e["comment"] = e["comment"] or comment
    return entries


def write_pot():
    entries = extract()
    out = [
        'msgid ""', 'msgstr ""',
        '"Project-Id-Version: Simonov AI Site Manager\\n"',
        '"MIME-Version: 1.0\\n"',
        '"Content-Type: text/plain; charset=UTF-8\\n"',
        '"Content-Transfer-Encoding: 8bit\\n"',
        f'"X-Domain: {DOMAIN}\\n"', "",
    ]
    for (ctx, mid, plural), e in entries.items():
        if e["comment"]:
            out.append(f"#. translators: {e['comment']}")
        out.append("#: " + " ".join(e["refs"]))
        if ctx:
            out.append(f'msgctxt "{po_esc(ctx)}"')
        out.append(f'msgid "{po_esc(mid)}"')
        if plural:
            out += [f'msgid_plural "{po_esc(plural)}"', 'msgstr[0] ""', 'msgstr[1] ""']
        else:
            out.append('msgstr ""')
        out.append("")
    LANG.mkdir(exist_ok=True)
    (LANG / f"{DOMAIN}.pot").write_text("\n".join(out), encoding="utf-8")
    print(f"{len(entries)} strings -> languages/{DOMAIN}.pot")


def unq(s):
    return ast.literal_eval(s)


def parse_po(path):
    """Entries as dicts: ctx, id, pl, str{n: text}. The header has id ''."""
    items, cur, field = [], None, None
    for raw in path.read_text(encoding="utf-8").splitlines():
        line = raw.strip()
        if not line:
            if cur is not None:
                items.append(cur)
                cur = None
            continue
        if line.startswith("#"):
            continue
        if cur is None:
            cur = {"ctx": "", "id": "", "pl": "", "str": {}}
        if line.startswith("msgctxt "):
            cur["ctx"] = unq(line[8:]); field = "ctx"
        elif line.startswith("msgid_plural "):
            cur["pl"] = unq(line[13:]); field = "pl"
        elif line.startswith("msgid "):
            cur["id"] = unq(line[6:]); field = "id"
        elif line.startswith("msgstr["):
            n = int(line[7:line.index("]")])
            cur["str"][n] = unq(line[line.index("]") + 2:]); field = ("str", n)
        elif line.startswith("msgstr "):
            cur["str"][0] = unq(line[7:]); field = ("str", 0)
        elif line.startswith('"'):
            if isinstance(field, tuple):
                cur["str"][field[1]] += unq(line)
            else:
                cur[field] += unq(line)
    if cur is not None:
        items.append(cur)
    return items


def write_mo(po):
    pairs = []
    for it in parse_po(po):
        strs = [it["str"][k] for k in sorted(it["str"])]
        if it["id"] and not all(strs):
            continue
        key = (it["ctx"] + "\x04" if it["ctx"] else "") + it["id"] + ("\x00" + it["pl"] if it["pl"] else "")
        pairs.append((key.encode("utf-8"), "\x00".join(strs).encode("utf-8")))
    pairs.sort()
    n = len(pairs)
    ids = b"".join(k + b"\0" for k, _ in pairs)
    vals = b"".join(v + b"\0" for _, v in pairs)
    kstart = 28 + 16 * n
    vstart = kstart + len(ids)
    ktab, vtab, ko, vo = b"", b"", 0, 0
    for k, v in pairs:
        ktab += struct.pack("<2I", len(k), kstart + ko); ko += len(k) + 1
        vtab += struct.pack("<2I", len(v), vstart + vo); vo += len(v) + 1
    data = struct.pack("<7I", 0x950412DE, 0, n, 28, 28 + 8 * n, 0, 0) + ktab + vtab + ids + vals
    po.with_suffix(".mo").write_bytes(data)
    return n


def check():
    pot = {(i["ctx"], i["id"]): i for i in parse_po(LANG / f"{DOMAIN}.pot") if i["id"]}
    bad = 0
    for po in sorted(LANG.glob("*.po")):
        items = {(i["ctx"], i["id"]): i for i in parse_po(po) if i["id"]}
        problems = []
        for key, src in pot.items():
            tr = items.get(key)
            if not tr or not all(tr["str"].values()) or not tr["str"]:
                problems.append("missing: " + key[1][:60])
                continue
            for n, s in tr["str"].items():
                ref = src["pl"] if (src["pl"] and n > 0) else key[1]
                if sorted(PH.findall(s)) != sorted(PH.findall(ref)):
                    problems.append(f"placeholders [{n}]: " + key[1][:60])
                if sorted(re.findall(r"</?\w+", s)) != sorted(re.findall(r"</?\w+", ref)):
                    problems.append(f"tags [{n}]: " + key[1][:60])
        print(f"{po.name}: {len(items)} entries, {len(problems)} problems")
        for p in problems[:8]:
            print("    " + p)
        bad += len(problems)
    return 1 if bad else 0


if __name__ == "__main__":
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8")
    cmd = sys.argv[1] if len(sys.argv) > 1 else "pot"
    if cmd == "pot":
        write_pot()
    elif cmd == "mo":
        for po in sorted(LANG.glob("*.po")):
            print(po.name, "->", write_mo(po), "strings")
    elif cmd == "check":
        sys.exit(check())
