"""Build a source ZIP in the release checkout, then smoke-test the packaged tests offline."""
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
TESTS = 'vereinsverwaltung/tests/'
PRICE = TESTS + 'native-assignment-prices.php'
LOADER = TESTS + 'support/identity-six-catalog-pricing.php'
FIXTURE = TESTS + 'fixtures/identity-six-catalog-pricing.php'
UPGRADE = TESTS + 'support/upgrade-prior-package.php'
MANIFEST = 'distribution/source-files.json'
# Match command lines and argument vectors, also when the arguments span several lines.
HISTORY = re.compile(
    r"""\bgit(?:\.exe)?\b[\s'",]+(?:show|archive|cat-file|rev-parse|checkout|restore|diff|log)\b"""
    r"""[^;]{0,400}?\b[0-9a-f]{7,64}\b""", re.I)


def scan(name, source):
    if HISTORY.search(source):
        raise ValueError('Fixed Git history dependency in packaged test: ' + name)


def smoke(root):
    if (root / '.git').exists():
        raise ValueError('A Git checkout cannot prove ZIP portability')
    entries = {item['path']: item for item in json.loads((root / MANIFEST).read_bytes())['files']}
    for name in (PRICE, LOADER, FIXTURE, UPGRADE):
        data = (root / name).read_bytes().replace(b'\r\n', b'\n')
        if hashlib.sha256(data).hexdigest() != entries[name]['sha256'] or len(data) != entries[name]['bytes']:
            raise ValueError('Wrong test fixture or inventory: ' + name)
    for path in (root / TESTS).rglob('*'):
        if path.suffix in {'.php', '.py', '.sh', '.js', '.cjs', '.mjs', '.ts', '.ps1'} and path.is_file():
            scan(path.relative_to(root).as_posix(), path.read_text(encoding='utf-8'))
    if "require __DIR__.'/support/identity-six-catalog-pricing.php';" not in (root / PRICE).read_text():
        raise ValueError('The price test must use the historical reference')
    php = shutil.which('php')
    if not php:
        raise RuntimeError('PHP CLI required for the offline ZIP test')
    subprocess.run([php, '-n', '-d', 'allow_url_fopen=0', '-d',
                    'disable_functions=exec,proc_open,popen,shell_exec,system,passthru',
                    '-r', r"""require $argv[1]; exit(method_exists(Kulturhus\Verein\PriorCatalogPricing::class, 'quote') ? 0 : 1);""",
                    LOADER], env={'PATH': '', 'LD_LIBRARY_PATH': os.environ.get('LD_LIBRARY_PATH', '')},
                   cwd=root, check=True)


def check():
    for example in ["git show deadbeef^:old.php", "proc_open(['git', 'archive',\n '--format=tar', '0123456789abcdef'])"]:
        try:
            scan('broken-example.php', example)
        except ValueError:
            continue
        raise AssertionError('Historical reference was not rejected')
    scan('provenance.py', "['git', 'rev-parse', 'HEAD']")
    if not (ROOT / '.git').exists():
        smoke(ROOT)
        return
    with tempfile.TemporaryDirectory(prefix='dvm-zip-') as tmp:
        archive = Path(tmp) / 'source.zip'
        target = Path(tmp) / 'unpacked'
        # Use the same tracked tree as the release, including export exclusions.
        subprocess.run(['git', 'archive', '--format=zip', '-0', '-o', archive, 'HEAD'], cwd=ROOT, check=True)
        with zipfile.ZipFile(archive) as source:
            for name in source.namelist():
                if name.startswith(TESTS) or name == MANIFEST:
                    source.extract(name, target)
        smoke(target)


if __name__ == '__main__':
    check()
    print('Offline source ZIP fixture and history checks passed')
