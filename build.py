#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-only
# Copyright (C) 2026 Philipp Niebler
"""Packs src/ into one readable raidboard.plg. Same input, same output.

usage: build.py VERSION          writes raidboard.plg, which servers fetch from the branch main
       build.py --check          fails if raidboard.plg does not match src/
"""
import argparse
import base64
import hashlib
import pathlib
import re
import textwrap
from xml.sax.saxutils import quoteattr

ROOT = pathlib.Path(__file__).resolve().parent
SOURCE = ROOT / "src"
STAGING = "/usr/local/raidboard-staging"
PLG = ROOT / "raidboard.plg"
# Unraid looks here for updates. What is merged into main is therefore published.
URL = "https://raw.githubusercontent.com/phil1998n/Raidboard_plugin/main/raidboard.plg"

args = argparse.ArgumentParser()
args.add_argument("version", nargs="?", default="")
args.add_argument("--check", action="store_true")
args = args.parse_args()
if args.check:
    args.version = re.search(r'^<PLUGIN .* version="([^"]*)"', PLG.read_text("utf-8"), re.M)[1]
if not re.fullmatch(r"\d{4}\.\d{2}\.\d{2}[a-z]?", args.version):
    raise SystemExit("version must look like 2026.12.31 or 2026.12.31a")


def inline(text: str) -> str:
    if "]]>" in text:
        raise SystemExit("a file contains the end marker of CDATA")
    return f"<INLINE><![CDATA[\n{text}\n]]></INLINE>"


paths = {p.relative_to(SOURCE).as_posix(): p for p in sorted(SOURCE.rglob("*")) if p.is_file()}
files = {name: p.read_text("utf-8") for name, p in paths.items() if p.suffix != ".png"}
images = {name: p.read_bytes() for name, p in paths.items() if p.suffix == ".png"}
files["VERSION"] = args.version
files["LICENSE"] = (ROOT / "LICENSE").read_text("utf-8")

elements, sums = [], []
for name, text in sorted(files.items()):
    text = text.strip(" \t\n\r\0\x0b")  # what trim() of the plugin manager leaves
    digest = hashlib.sha256((text + "\n").encode()).hexdigest()
    sums.append(f"{digest}  {name}")
    elements.append(
        f'<FILE Name="{STAGING}/{name}" Mode="0644">\n{inline(text)}\n<SHA256>{digest}</SHA256>\n</FILE>'
    )

for name, data in sorted(images.items()):
    digest = hashlib.sha256(data).hexdigest()
    sums.append(f"{digest}  {name}")
    text = "\n".join(textwrap.wrap(base64.b64encode(data).decode(), 120))
    elements.append(
        f'<FILE Name="{STAGING}/{name}" Mode="0644" Type="base64">\n{inline(text)}\n<SHA256>{digest}</SHA256>\n</FILE>'
    )

install = (ROOT / "installer/install.sh").read_text().replace("@SUMS@", "\n".join(sums)).replace("@VERSION@", args.version)
prepare = f"rm -rf {STAGING}\n"
remove = (ROOT / "installer/remove.sh").read_text()
changes = (ROOT / "CHANGES.md").read_text().strip()

plg = f"""<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<!-- Raidboard plugin for Unraid. GPL-3.0-only. Built by build.py, do not edit. -->
<PLUGIN name="raidboard" author="Philipp Niebler" version="{args.version}" pluginURL={quoteattr(URL)}
  launch="Settings/Raidboard" icon="raidboard.png" min="7.2.0"
  support="https://github.com/phil1998n/Raidboard_plugin/issues">

<CHANGES><![CDATA[
{changes}
]]></CHANGES>

<FILE Run="/bin/bash" Method="install">
{inline(prepare)}
</FILE>

{chr(10).join(elements)}

<FILE Run="/bin/bash" Method="install">
{inline(install)}
</FILE>

<FILE Run="/bin/bash" Method="remove">
{inline(remove)}
</FILE>

</PLUGIN>
"""
if args.check:
    if PLG.read_text("utf-8") != plg:
        raise SystemExit("raidboard.plg is not up to date, run build.py with a new version")
else:
    PLG.write_text(plg, "utf-8")
print(hashlib.sha256(plg.encode()).hexdigest(), PLG.name, args.version, len(plg))
