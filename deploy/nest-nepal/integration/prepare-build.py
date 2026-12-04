from html.parser import HTMLParser
from pathlib import Path
import json
import re
import sys


class Entry(HTMLParser):
    source = None

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        src = attrs.get('src') or ''
        if tag == 'script' and attrs.get('type') == 'module' and re.fullmatch(r'/assets/[\w.-]+\.js', src):
            self.source = src.lstrip('/')


config, release = map(Path, sys.argv[1:])
config = json.loads(config.read_text())
scripts = Entry()
scripts.feed((release / 'index.html').read_text(encoding='utf-8'))
if not scripts.source or not (release / scripts.source).is_file():
    raise SystemExit('The Aslenix frontend entry file is missing.')
key = config.get('publishable_key') or ''
placeholder = b'sb_publishable_ASLENIX_DEPLOY_CONFIGURATION_PLACEHOLDER'
if re.fullmatch(r'sb_publishable_[A-Za-z0-9_-]{12,}', key):
    found = []
    for asset in (release / 'assets').glob('*.js'):
        data = asset.read_bytes()
        if placeholder in data:
            found.append((asset, data))
    if len(found) != 1:
        raise SystemExit('The Aslenix frontend package is incomplete.')
    asset, data = found[0]
    asset.write_bytes(data.replace(placeholder, key.encode('ascii')))
print(scripts.source)
