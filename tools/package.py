"""Build the installable ZIP from the distribution files using Python 3."""
import hashlib
import json
from pathlib import Path
import re
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

ROOT = Path(__file__).resolve().parents[1]
SLUG = "jimmy-affiliate-box"


def package():
    main = SLUG + ".php"
    header = (ROOT / main).read_text(encoding="utf-8")
    version = re.search(r"(?m)^ \* Version: (\d+\.\d+\.\d+)$", header).group(1)
    if ("define( 'JAB_VERSION', '" + version + "' );" not in header
            or "Stable tag: " + version not in (ROOT / "readme.txt").read_text(encoding="utf-8").splitlines()
            or json.loads((ROOT / "blocks/product/block.json").read_text(encoding="utf-8"))["name"] != SLUG + "/product"):
        raise ValueError("Check the version and product block metadata")

    files = [ROOT / name for name in (
        main, "uninstall.php", "LICENSE", "README.md", "readme.txt", "CONTRIBUTING.md",
        "CHANGELOG.md", "blocks/product/block.json",
    )]
    for pattern in ("src/*.php", "assets/*.css", "assets/*.js", "docs/*.md", "docs/images/*.png"):
        files.extend(f for f in ROOT.glob(pattern) if not f.name.startswith("."))
    output = ROOT / "dist" / (SLUG + "-" + version + ".zip")
    output.parent.mkdir(exist_ok=True)
    with ZipFile(output, "w") as archive:
        for path in sorted(files):
            if not path.is_file() or path.resolve() != path:
                raise ValueError("Unusable file: " + str(path))
            entry = ZipInfo(SLUG + "/" + path.relative_to(ROOT).as_posix())
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, path.read_bytes(), compress_type=ZIP_DEFLATED, compresslevel=9)

    with ZipFile(output) as archive:
        if archive.testzip() is not None:
            raise ValueError("ZIP verification failed")
    print(hashlib.sha256(output.read_bytes()).hexdigest(), output.name)


if __name__ == "__main__":
    package()
