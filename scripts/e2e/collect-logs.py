"""Only diagnostics from disposable stands; never upload .env, dumps or backups."""
import os
import pathlib
import re
import subprocess

root = pathlib.Path(os.environ['RUNNER_TEMP'])
out = pathlib.Path('e2e-diagnostics')
out.mkdir(exist_ok=True)
paths = list(root.glob('*-http.log')) + list(root.glob('*-install.log'))
for site in ('e2e-current', 'e2e-previous'):
    paths += list((root / site / 'storage/logs').glob('*.log'))
for i, path in enumerate(paths):
    text = path.read_text(encoding='utf-8', errors='replace')
    text = re.sub(r'(?i)(bearer\s+)\S+', r'\1[redacted]', text)
    text = re.sub(r'(?i)((?:password|token|secret|app_key)["\s:=]+)[^\s,"}]+', r'\1[redacted]', text)
    for secret in ('rootpass', 'installerpass', 'adminpass123'):
        text = text.replace(secret, '[redacted]')
    (out / f'{i}-{path.name}').write_text(text, encoding='utf-8')
(out / 'source.txt').write_text(subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True), encoding='utf-8')
for name in ('current-full', 'current-update', 'previous'):
    manifest = root / name / 'manifest.json'
    if manifest.is_file():
        (out / f'{name}-manifest.json').write_bytes(manifest.read_bytes())
