#!/usr/bin/env python3
"""Build a distributable module ZIP without local runtime files or tests."""
import argparse
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile

GUARDS = {".gitignore", ".htaccess", "index.php"}
DOCUMENTS = ("README.md", "README-BG.md", "CHANGELOG.md", "LICENSE")


def package(source: Path, destination: Path) -> None:
    module = source / "eds-updater"
    if not (module / "index.php").is_file():
        raise ValueError("Not an EDS Updater source directory")
    # Never traverse storage: runtime contents are not build inputs.
    def files(directory):
        for path in sorted(directory.iterdir()):
            if path.is_symlink():
                raise ValueError(f"Refusing symlink: {path}")
            if path == module / "storage":
                for name in sorted(GUARDS):
                    guard = path / name
                    if guard.is_symlink() or not guard.is_file():
                        raise ValueError(f"Missing or unsafe storage guard: {guard}")
                    yield guard
            elif path == module / "tests":
                continue
            elif path.is_dir():
                yield from files(path)
            elif path.is_file():
                yield path
    entries = list(files(module))
    # Exclusive creation prevents accidental replacement of an existing release.
    with ZipFile(destination, "x", ZIP_DEFLATED) as archive:
        for path in entries:
            archive.write(path, path.relative_to(source).as_posix())
        for name in DOCUMENTS:
            archive.write(source / name, name)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("destination", type=Path)
    args = parser.parse_args()
    package(Path(__file__).resolve().parent.parent, args.destination)
