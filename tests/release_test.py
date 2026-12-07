import hashlib
from pathlib import Path
import stat
import subprocess
import tempfile
import unittest
import zipfile

SCRIPTS = Path(__file__).resolve().parents[1] / 'scripts'
CORE = ('.htaccess', 'LICENSE', 'composer.json', 'composer.lock', 'favicon.ico',
        'index.php', 'config/app.php', 'config/dependencies.php', 'kernel/Kernel.php',
        'vendor/autoload.php', 'app/Main.php', 'assets/static/main.js')
STATE = ('config/database.php', 'config/store.php', 'config/mcp.php', 'runtime/data',
         'kernel/Install/Lock', 'kernel/Install/OS/main.zip', 'assets/cache/upload.png',
         'app/Plugin/private.php', 'app/Pay/private.php', 'app/View/User/Theme/Pro/a.php')


class ReleaseTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.source = self.root / 'source'
        self.live = self.root / 'live'
        self.live.mkdir()
        (self.live / 'index.php').write_text('old')
        self.bundle = self.root / 'release.zip'
        self.dest = self.root / 'staged'
        for name in CORE + STATE:
            path = self.source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(name)

    def cli(self, script, *args, ok=True):
        result = subprocess.run([SCRIPTS / script, *args], capture_output=True, text=True)
        self.assertEqual(result.returncode == 0, ok, result.stderr)
        return result.stdout.strip() if ok else result.stderr

    def build(self, path=None, ok=True):
        return self.cli('build-local-release', '--source', self.source, '--output',
                        path or self.bundle, ok=ok)

    def stage(self, digest, dest=None, ok=True):
        return self.cli('stage-local-release', '--archive', self.bundle, '--sha256', digest,
                        '--destination', dest or self.dest, '--live-webroot', self.live, ok=ok)

    def test_round_trip_and_no_overwrite(self):
        digest = self.build()
        self.assertEqual(digest, hashlib.sha256(self.bundle.read_bytes()).hexdigest())
        self.assertEqual(digest, self.build(self.root / 'second.zip'))
        self.assertIn('already exists', self.build(ok=False))
        self.stage(digest)
        self.assertEqual(set(CORE), {p.relative_to(self.dest).as_posix()
                                    for p in self.dest.rglob('*') if p.is_file()})
        self.assertEqual((self.dest / 'index.php').read_text(), 'index.php')
        self.assertEqual((self.live / 'index.php').read_text(), 'old')
        self.assertIn('already exists', self.stage(digest, ok=False))

    def test_tampering_and_protected_webroot(self):
        digest = self.build()
        (self.root / 'alias').symlink_to(self.live, target_is_directory=True)
        self.assertIn('must be separate', self.stage(digest, self.root / 'alias' / 'new', ok=False))
        with self.bundle.open('ab') as stream:
            stream.write(b'tampered')
        self.assertIn('SHA-256 mismatch', self.stage(digest, ok=False))
        self.assertFalse(self.dest.exists())
        self.assertFalse((self.live / 'new').exists())

    def test_reject_unsafe_archive_even_with_matching_hash(self):
        self.build()
        entry = zipfile.ZipInfo('assets/link')
        entry.create_system = 3
        entry.external_attr = (stat.S_IFLNK | 0o777) << 16
        with zipfile.ZipFile(self.bundle, 'a') as archive:
            archive.writestr(entry, 'index.php')
        digest = hashlib.sha256(self.bundle.read_bytes()).hexdigest()
        self.assertIn('invalid release archive entry', self.stage(digest, ok=False))
        self.assertFalse(self.dest.exists())

    def test_reject_source_symlink(self):
        (self.source / 'app/link.php').symlink_to(self.live / 'index.php')
        self.assertIn('expected a regular', self.build(ok=False))
        self.assertFalse(self.bundle.exists())


if __name__ == '__main__':
    unittest.main()
