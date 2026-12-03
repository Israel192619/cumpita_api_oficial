#!/usr/bin/python3
"""Forced SSH command. The deploy identities never receive a shell or SFTP."""
import hashlib
import json
import os
import re
import subprocess
import sys
from pathlib import Path

component = sys.argv[1] if len(sys.argv) == 2 else ''
if component not in ('frontend', 'backend'):
    sys.exit(64)
command = os.environ.get('SSH_ORIGINAL_COMMAND', '')
home = Path('/var/lib/tonito-actions') / component
if command == 'check':
    target = Path('/var/www/tonito') / component / ('index.html' if component == 'frontend' else 'app/Http/Controllers/DashboardController.php')
    print(json.dumps({'ok': True, 'component': component, 'identity': os.getuid(),
                      'file_sha256': hashlib.sha256(target.read_bytes()).hexdigest(),
                      'protocol': 1, 'mode': 'read-only'}))
    sys.exit(0)
match = re.fullmatch(r'(upload|deploy|rollback) ([0-9]{1,20}-[0-9]{1,5})', command)
if not match:
    print('Operación SSH no permitida.', file=sys.stderr)
    sys.exit(64)
action, release = match.groups()
if action == 'upload':
    target = home / 'incoming' / (release + '.tar.gz')
    # Exclusive create: never follow a link or overwrite another release.
    fd = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    total = 0
    try:
        with os.fdopen(fd, 'wb') as out:
            while True:
                block = sys.stdin.buffer.read(1024 * 1024)
                if not block:
                    break
                total += len(block)
                if total > 120 * 1024 * 1024:
                    raise ValueError('Paquete demasiado grande')
                out.write(block)
        print(json.dumps({'uploaded': True, 'component': component, 'release': release, 'bytes': total}))
    except Exception:
        target.unlink(missing_ok=True)
        raise
else:
    sys.exit(subprocess.call(['/usr/bin/sudo', '-n', '/usr/local/sbin/tonito-actions-release', component, action, release]))
