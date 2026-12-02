"""Reconstruct and syntax-check the scoped candidate, without DB access."""
from pathlib import Path
import hashlib
import io
import json
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / '.codex-artifacts/support-center-release-20261202'
manifest = json.loads((OUT / 'manifest.json').read_text(encoding='utf-8'))
candidate = Path(tempfile.mkdtemp(prefix='candidate-', dir=OUT))
archive = subprocess.check_output(['git', '-C', str(ROOT), 'archive', '--format=zip', manifest['source_commit']])
with zipfile.ZipFile(io.BytesIO(archive)) as source:
    for name in source.namelist():
        assert (candidate / name).resolve().is_relative_to(candidate.resolve())
    source.extractall(candidate)
for entry in manifest['files']:
    target = candidate / entry['path']
    if target.exists():
        target.write_bytes(target.read_bytes().replace(b'\r\n', b'\n'))
subprocess.run(['git', '-C', str(candidate), 'init', '--quiet'], check=True)
subprocess.run(['git', '-C', str(candidate), 'config', 'core.autocrlf', 'false'], check=True)
subprocess.run(['git', '-C', str(candidate), 'apply', '--check', str(OUT / 'support-center.patch')], check=True)
subprocess.run(['git', '-C', str(candidate), 'apply', str(OUT / 'support-center.patch')], check=True)
for entry in manifest['files']:
    target = candidate / entry['path']
    assert hashlib.sha256(target.read_bytes()).hexdigest() == entry['candidate_sha256'], entry['path']
    if target.suffix == '.php':
        subprocess.run(['php', '-l', str(target)], check=True, stdout=subprocess.DEVNULL)
result = {'source_commit': manifest['source_commit'], 'candidate': str(candidate),
          'patch_applies_to_base': True, 'scoped_hashes_match': True, 'scoped_php_syntax': 'passed',
          'database_access': 'none', 'deployment_approved': False}
(OUT / 'verification.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps(result, indent=2))
