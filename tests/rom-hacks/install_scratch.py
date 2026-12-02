#!/usr/bin/env python3
"""Minimal scratch board for tests/rom-hacks/run.php (SQLite + activated MyShowcase)."""
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..'))
sys.path.insert(0, os.path.join(REPO, 'tests', 'json-sync', 'http'))

import board  # noqa: E402

def main():
    scratch = sys.argv[1]
    mybb = sys.argv[2]
    port = int(os.environ.get('MYSHOWCASE_ROM_HACKS_PORT', '0')) or 18160 + (abs(hash(scratch)) % 500)
    os.makedirs(scratch, exist_ok=True)
    os.environ['MYSHOWCASE_PLUGIN_UPLOAD'] = os.path.join(REPO, 'Upload')
    ctx = board.make_board('sqlite', mybb, scratch, port, 'real', None, dbname='myshowcase_rom_hacks')
    board.activate(ctx)
    creds = {'url': ctx.url, 'user': ctx.user, 'admin': ctx.password}
    open(os.path.join(scratch, 'users.json'), 'w').write(json.dumps(creds, indent=2))
    print('scratch ready', ctx.board)

if __name__ == '__main__':
    main()