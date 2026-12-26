"""Restore curated MILI 28C site assets."""
from pathlib import Path
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parent.parent
ARCHIVE = ROOT / "branding" / "site-assets-28c.zip"
FILES = (
    "public/favicon.ico",
    "public/assets/admin/img/favicon.png",
    "public/assets/admin/img/6m-logo.png",
    "public/assets/admin/img/invoice-logo.png",
    "public/assets/admin/img/invoice/logo.png",
)
import sys

def main():
    if sys.argv[1:] not in ([], ["--restore"]):
        raise SystemExit("Usage: build_site_assets.py [--restore]")
    with ZipFile(ARCHIVE) as archive:
        names = archive.namelist()
        if len(names) != len(FILES) or set(names) != set(FILES):
            raise SystemExit("Unexpected site asset archive members")
        data = {name: archive.read(name) for name in FILES}
    targets = {name: ROOT / name for name in FILES}
    if any(not path.resolve().is_relative_to(ROOT) for path in targets.values()):
        raise SystemExit("Site asset target escapes repository")
    changed = [
        name for name, path in targets.items()
        if not path.is_file() or path.read_bytes() != data[name]
    ]
    if changed and not sys.argv[1:]:
        raise SystemExit("Site assets differ: " + ", ".join(changed))
    if sys.argv[1:]:
        for name in changed:
            targets[name].parent.mkdir(parents=True, exist_ok=True)
            targets[name].write_bytes(data[name])
    print("Site assets verified" if not changed else "Site assets restored: " + ", ".join(changed))

if __name__ == "__main__":
    main()