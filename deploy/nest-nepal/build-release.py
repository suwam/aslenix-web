"""Build the ZIP used to update the existing Nest Nepal installation."""

import os
from pathlib import Path
import shutil
import subprocess
import tempfile
from zipfile import ZIP_DEFLATED, ZipFile


DEPLOY = Path(__file__).resolve().parent
PROJECT = DEPLOY.parent.parent
RELEASE = PROJECT / 'Aslenix_NestNepal_Deploy.zip'


def main():
    npm = shutil.which('npm.cmd' if os.name == 'nt' else 'npm')
    if npm is None:
        raise SystemExit('Install Node.js with npm and run npm ci from the project folder.')

    env = {
        **os.environ,
        'VITE_SUPABASE_URL': 'https://wqimtugzzzebwvmjpkpj.supabase.co',
        'VITE_SUPABASE_PUBLISHABLE_KEY': 'sb_publishable_ASLENIX_DEPLOY_CONFIGURATION_PLACEHOLDER',
    }
    subprocess.run([npm, 'run', 'build'], cwd=PROJECT, env=env, check=True)

    dist = PROJECT / 'dist'
    assets = sorted((dist / 'assets').iterdir())
    if not (dist / 'index.html').is_file() or not assets or any(not asset.is_file() for asset in assets):
        raise SystemExit('The frontend build has no valid index and assets.')

    source = [DEPLOY / 'deploy.sh']
    source += sorted((DEPLOY / 'integration').glob('*.php'))
    source += [DEPLOY / 'integration' / 'prepare-build.py']
    source += sorted((DEPLOY / 'runtime').glob('*.php'))

    with tempfile.TemporaryDirectory(prefix='aslenix-release-', dir=PROJECT) as temp:
        pending = Path(temp) / RELEASE.name
        with ZipFile(pending, 'w', compression=ZIP_DEFLATED) as bundle:
            for path in source:
                contents = path.read_bytes().replace(b'\r\n', b'\n')
                bundle.writestr(path.relative_to(DEPLOY).as_posix(), contents)
            bundle.write(dist / 'index.html', 'web/index.html')
            for asset in assets:
                bundle.write(asset, 'web/assets/' + asset.name)
        with ZipFile(pending) as bundle:
            if bundle.testzip() is not None:
                raise SystemExit('The Nest Nepal deployment ZIP failed verification.')
        pending.replace(RELEASE)
    print(RELEASE)


if __name__ == '__main__':
    main()
