#!/usr/bin/env python3
"""Check repository-relative Markdown links and GitHub-style heading fragments."""

from collections import Counter
from pathlib import Path
import re
import sys
from urllib.parse import unquote, urlsplit

ROOT = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
LINK = re.compile(r'!?\[[^\]\n]+\]\((?:<([^>]+)>|([^\s)]+))(?:\s+"[^"]*")?\)')
HEADING = re.compile(r'^ {0,3}#{1,6}\s+(.+?)\s*#*\s*$')
FENCE = re.compile(r'^ {0,3}(`{3,}|~{3,})')


def prose(path):
    fence = None
    for number, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
        m = FENCE.match(line)
        if m:
            marker = m.group(1)
            if fence is None:
                fence = marker
            elif marker[0] == fence[0] and len(marker) >= len(fence):
                fence = None
            continue
        if fence is None:
            yield number, line


def fragments(path):
    result = set()
    seen = Counter()
    for _, line in prose(path):
        match = HEADING.match(line)
        if not match:
            continue
        heading = match.group(1).lower()
        slug = re.sub(r'[^\w\s-]', '', heading).replace(' ', '-')
        count = seen[slug]
        seen[slug] += 1
        result.add(f"{slug}-{count}" if count else slug)
    return result


def main():
    files = sorted(ROOT.glob("*.md")) + sorted((ROOT / "docs").rglob("*.md"))
    if (ROOT / "knowledge-base").is_dir():
        files += sorted((ROOT / "knowledge-base").rglob("*.md"))
    errors = []
    checked = 0
    for path in files:
        for number, line in prose(path):
            for match in LINK.finditer(line):
                link = match.group(1) or match.group(2)
                url = urlsplit(link)
                if url.scheme or url.netloc:
                    continue
                target = (path.parent / unquote(url.path)).resolve() if url.path else path
                checked += 1
                if not target.is_relative_to(ROOT) or not target.exists():
                    errors.append(f"{path.relative_to(ROOT)}:{number}: broken path {link}")
                elif url.fragment and target.suffix == ".md" and unquote(url.fragment) not in fragments(target):
                    errors.append(f"{path.relative_to(ROOT)}:{number}: missing heading {link}")
    for error in errors:
        print(error, file=sys.stderr)
    print(f"Checked {checked} local links in {len(files)} Markdown files.")
    return bool(errors)


if __name__ == "__main__":
    sys.exit(main())
