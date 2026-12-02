"""Prepare isolated source copies and QA-only autoloading; never connects to a DB."""
from pathlib import Path
import io
import json
import re
import shutil
import subprocess
import sys
import zipfile

root = Path(__file__).resolve().parents[2]
output = root / '.codex-artifacts/sc-reg-02-20261202'
mode = sys.argv[1]
target = output / mode
if target.exists():
    raise SystemExit('Refusing to overwrite an existing source snapshot.')
if mode == 'head-A':
    archive = io.BytesIO(subprocess.check_output(['git', '-C', str(root), 'archive', '--format=zip', '7878b02502f50d8ae4a51deba4204ef6df094a96']))
elif mode == 'candidate-B':
    archive = output / 'candidate47.zip'
elif re.fullmatch(r'candidate-final(?:-[a-z0-9]+)?', mode):
    archive = root / '.codex-artifacts/support-center-release-20261202/source-candidate.zip'
else:
    raise SystemExit('Unknown source selection.')
with zipfile.ZipFile(archive) as source:
    for name in source.namelist():
        assert (target / name).resolve().is_relative_to(target.resolve())
    source.extractall(target)
backend = target / 'logistics-backend'
vendor = backend / 'vendor'
vendor.mkdir(parents=True)
for directory in (root / 'logistics-backend/vendor').iterdir():
    if directory.is_dir():
        subprocess.run(['cmd', '/c', 'mklink', '/J', str(vendor / directory.name), str(directory)], check=True, stdout=subprocess.DEVNULL)
autoload = """<?php
$loader = require '%s/logistics-backend/vendor/autoload.php';
$loader->setPsr4('App\\\\', [__DIR__.'/../app/']);
$loader->setPsr4('Tests\\\\', [__DIR__.'/../tests/']);
foreach ($loader->getClassMap() as $class => $path) {
    foreach (['App\\\\'=>'app/', 'Tests\\\\'=>'tests/'] as $prefix=>$directory) {
        if (str_starts_with($class,$prefix)) $loader->addClassMap([$class=>__DIR__.'/../'.$directory.str_replace('\\\\','/',substr($class,strlen($prefix))).'.php']);
    }
}
return $loader;
""" % root.as_posix()
(vendor / 'autoload.php').write_text(autoload, encoding='utf-8')
shutil.copyfile(root / 'logistics-backend/.env.testing', backend / '.env.testing')
for directory in ['bootstrap/cache','storage/framework/cache/data','storage/framework/sessions','storage/framework/views','storage/logs','storage/qa/framework/cache/data','storage/qa/framework/sessions','storage/qa/framework/views','storage/qa/logs']:
    (backend / directory).mkdir(parents=True, exist_ok=True)
print(json.dumps({'mode':mode, 'backend':str(backend),'database_access':'none'}))
