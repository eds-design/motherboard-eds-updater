import tempfile
import unittest
from pathlib import Path
from zipfile import ZipFile

from package import DOCUMENTS, GUARDS, package


class PackageTests(unittest.TestCase):
    def test_runtime_excluded_and_existing_backup_preserved(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source = root / "source"
            module = source / "eds-updater"
            storage = module / "storage"
            storage.mkdir(parents=True)
            (module / "index.php").write_text("<?php return [];")
            for name in DOCUMENTS:
                (source / name).write_text("Module documentation: " + name)
            for name in GUARDS:
                (storage / name).write_text("guard")
            (storage / "jobs").mkdir()
            for name in ("database.sql", "backup.zip", "config.php", "state.json", "unknown.txt"):
                (storage / "jobs" / name).write_text("private-test-data")
            (storage / "linked-data").symlink_to(root, target_is_directory=True)
            (module / "tests").mkdir()
            (module / "tests" / "run.php").write_text("test")
            destination = root / "release.zip"
            package(source, destination)
            with ZipFile(destination) as archive:
                self.assertEqual(set(archive.namelist()), set(DOCUMENTS) | {"eds-updater/index.php"} |
                                 {"eds-updater/storage/" + name for name in GUARDS})
                for name in DOCUMENTS:
                    self.assertEqual(archive.read(name), (source / name).read_bytes())
                installed = root / "installed"
                saved = installed / "eds-updater/storage/jobs/database.sql"
                saved.parent.mkdir(parents=True)
                saved.write_text("existing-backup")
                archive.extractall(installed)
                self.assertEqual(saved.read_text(), "existing-backup")
            self.assertEqual((storage / "jobs/database.sql").read_text(), "private-test-data")
            with self.assertRaises(FileExistsError):
                package(source, destination)


if __name__ == "__main__":
    unittest.main()
