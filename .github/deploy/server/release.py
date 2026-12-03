#!/usr/bin/python3
"""Root-owned release broker; application code only runs as www-data.

No shell evaluation, arbitrary commands, env uploads or automatic migrations.
"""
import fcntl
import hashlib
import io
import json
import os
import pwd
import re
import secrets
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile
import urllib.error
import urllib.request
from pathlib import Path, PurePosixPath
from contextlib import contextmanager

ROOT = Path('/var/www/tonito')
STATE = Path('/var/lib/tonito-actions/state')
BACKUPS = Path('/var/backups/tonito/actions')
WEB = pwd.getpwnam('www-data')

def checked_path(root, relative):
    parts = PurePosixPath(relative).parts
    if not parts or relative.startswith('/') or any(p in ('', '.', '..') for p in parts):
        raise ValueError('Ruta inválida')
    current = root
    for part in parts:
        current = current / part
        if current.is_symlink():
            raise ValueError('No se permiten enlaces en el destino')
    if not current.resolve().is_relative_to(root.resolve()):
        raise ValueError('Ruta fuera del destino')
    return current

def allowed(component, name):
    p = PurePosixPath(name)
    if any(x.startswith('.') for x in p.parts) or '\\' in name:
        return False
    if component == 'frontend':
        return p.suffix.lower() in {'.html', '.js', '.json', '.webmanifest', '.css', '.txt', '.ico', '.png', '.jpg', '.jpeg', '.webp', '.svg', '.gif', '.woff', '.woff2', '.ttf', '.mp3', '.wav', '.map'}
    if name in ('artisan', 'composer.json', 'composer.lock', 'bootstrap/app.php', 'bootstrap/providers.php', 'public/index.php'):
        return True
    return p.parts[0] in ('app', 'config', 'database', 'resources', 'routes', 'vendor')

def run_as_web(args):
    # Output may contain application configuration: never forward it to Actions.
    result = subprocess.run(['/usr/sbin/runuser', '-u', 'www-data', '--'] + args,
                            cwd=ROOT / 'backend', stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=180)
    if result.returncode:
        raise RuntimeError('Falló un paso Laravel; revisar el registro privado del servidor.')

@contextmanager
def parent_fd(root, relative, create=False):
    # openat + O_NOFOLLOW prevents symlink replacement races in writable app dirs.
    checked_path(root, relative)
    parts = PurePosixPath(relative).parts
    directory = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        for part in parts[:-1]:
            created = False
            if create:
                try:
                    os.mkdir(part, 0o755, dir_fd=directory)
                    created = True
                except FileExistsError:
                    pass
            child = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=directory)
            if created:
                os.fchown(child, WEB.pw_uid, WEB.pw_gid)
                os.fchmod(child, 0o755)
            os.close(directory)
            directory = child
        yield directory, parts[-1]
    finally:
        os.close(directory)

def read_previous(root, relative):
    try:
        with parent_fd(root, relative) as (directory, name):
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory)
            with os.fdopen(fd, 'rb') as stream:
                info = os.fstat(stream.fileno())
                if not stat.S_ISREG(info.st_mode):
                    raise ValueError('El destino no es regular')
                return info, stream.read()
    except FileNotFoundError:
        return None

def safe_unlink(root, relative):
    try:
        with parent_fd(root, relative) as (directory, name):
            os.unlink(name, dir_fd=directory)
    except FileNotFoundError:
        pass

def atomic_put(root, relative, data, uid=WEB.pw_uid, gid=WEB.pw_gid, mode=0o644):
    with parent_fd(root, relative, create=True) as (directory, name):
        temp = '.tonito-release-' + secrets.token_hex(12)
        fd = os.open(temp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=directory)
        try:
            with os.fdopen(fd, 'wb') as out:
                out.write(data)
                os.fchmod(out.fileno(), mode)
                os.fchown(out.fileno(), uid, gid)
            os.rename(temp, name, src_dir_fd=directory, dst_dir_fd=directory)
        finally:
            try:
                os.unlink(temp, dir_fd=directory)
            except FileNotFoundError:
                pass

def health():
    # Public, read-only probes. No production account, token or order is needed.
    for url, expected in [('https://tonitorestaurante.tech/login', 200),
                          ('https://tonitorestaurante.tech/api/me', 401)]:
        try:
            status = urllib.request.urlopen(urllib.request.Request(url, headers={'Accept': 'application/json'}), timeout=20).status
        except urllib.error.HTTPError as error:
            status = error.code
        if status != expected:
            raise RuntimeError('La comprobación HTTP no devolvió el estado esperado')

def restore(component, release):
    directory = BACKUPS / component / release
    metadata = json.loads((directory / 'manifest.json').read_text())
    root = ROOT / component
    with tarfile.open(directory / 'files.tar.gz', 'r:gz') as archive:
        for entry in metadata['files']:
            if entry['existed']:
                atomic_put(root, entry['path'], archive.extractfile(entry['path']).read(),
                           entry['uid'], entry['gid'], entry['mode'])
            else:
                safe_unlink(root, entry['path'])
    if component == 'backend':
        run_as_web(['php', 'artisan', 'optimize:clear'])
        subprocess.run(['systemctl', 'reload', 'php8.5-fpm'], check=True)
    status = STATE / (component + '.json')
    previous = metadata.get('previous_status')
    if previous is None:
        status.unlink(missing_ok=True)
    else:
        status.write_text(previous)
    health()
    return {'restored': True, 'component': component, 'backup': release}

def deploy(component, release):
    root = ROOT / component
    incoming = Path('/var/lib/tonito-actions') / component / 'incoming' / (release + '.tar.gz')
    fd = os.open(incoming, os.O_RDONLY | os.O_NOFOLLOW)
    with os.fdopen(fd, 'rb') as stream:
        if not stat.S_ISREG(os.fstat(stream.fileno()).st_mode):
            raise ValueError('Paquete inválido')
        payload = stream.read(120 * 1024 * 1024 + 1)
    if len(payload) > 120 * 1024 * 1024:
        raise ValueError('Paquete demasiado grande')
    files = {}
    total = 0
    with tarfile.open(fileobj=io.BytesIO(payload), mode='r:gz') as archive:
        for member in archive.getmembers():
            name = member.name.removeprefix('./')
            if name in ('', '.') and member.isdir():
                continue
            checked_path(root, name)
            if member.isdir():
                continue
            if not member.isfile() or name in files or (name != 'tonito-release.json' and not allowed(component, name)):
                raise ValueError('Archivo no autorizado en el paquete')
            total += member.size
            if total > 500 * 1024 * 1024 or len(files) >= 30000:
                raise ValueError('Paquete fuera de límites')
            files[name] = archive.extractfile(member).read()
    marker = json.loads(files.pop('tonito-release.json'))
    if marker.get('component') != component or not re.fullmatch('[0-9a-f]{40}', marker.get('sha', '')):
        raise ValueError('Identidad del paquete inválida')
    if component == 'frontend':
        if not all(x in files for x in ('index.html', 'ngsw.json')):
            raise ValueError('Frontend incompleto')
        manifest = json.loads(files['ngsw.json'])
        for name, digest in manifest['hashTable'].items():
            if not name.startswith('/') or name[1:] not in files or hashlib.sha1(files[name[1:]]).hexdigest() != digest:
                raise ValueError('Manifiesto PWA no coincide')
    elif not all(x in files for x in ('artisan', 'composer.json', 'composer.lock', 'vendor/autoload.php', 'public/index.php')):
        raise ValueError('Backend incompleto')
    directory = BACKUPS / component / release
    directory.mkdir(mode=0o700, parents=True, exist_ok=False)
    status = STATE / (component + '.json')
    entries = []
    with tarfile.open(directory / 'files.tar.gz', 'w:gz') as backup:
        for name in files:
            previous = read_previous(root, name)
            entry = {'path': name, 'existed': previous is not None}
            if previous is not None:
                info, data = previous
                entry.update(uid=info.st_uid, gid=info.st_gid, mode=stat.S_IMODE(info.st_mode))
                member = tarfile.TarInfo(name)
                member.size, member.mode, member.uid, member.gid = len(data), entry['mode'], entry['uid'], entry['gid']
                backup.addfile(member, io.BytesIO(data))
            entries.append(entry)
    metadata = {'files': entries, 'sha': marker['sha'], 'previous_status': status.read_text() if status.exists() else None}
    (directory / 'manifest.json').write_text(json.dumps(metadata))
    try:
        # Entry points last: keep old frontend chunks for tabs still running the previous version.
        order = sorted(files, key=lambda x: (x in ('index.html', 'ngsw.json'), x == 'ngsw.json', x))
        for name in order:
            atomic_put(root, name, files[name])
        if component == 'backend':
            run_as_web(['php', 'artisan', 'optimize:clear'])
            subprocess.run(['systemctl', 'reload', 'php8.5-fpm'], check=True)
        health()
        result = {'deployed': True, 'component': component, 'release': release, 'sha': marker['sha'], 'backup': release, 'migrations': 'not-run'}
        status.write_text(json.dumps(result))
        return result
    except Exception:
        restore(component, release)
        raise

def main():
    if os.geteuid() != 0 or len(sys.argv) != 4:
        raise ValueError('Invocación inválida')
    component, action, release = sys.argv[1:]
    if component not in ('frontend', 'backend') or action not in ('deploy', 'rollback') or not re.fullmatch(r'[0-9]{1,20}-[0-9]{1,5}', release):
        raise ValueError('Argumentos no autorizados')
    if os.environ.get('SUDO_USER') != 'tonito-deploy-' + component:
        raise ValueError('Identidad de despliegue incorrecta')
    os.umask(0o077)
    with open('/var/lock/tonito-actions-release.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        print(json.dumps(deploy(component, release) if action == 'deploy' else restore(component, release)))

if __name__ == '__main__':
    try:
        main()
    except Exception:
        # No tracebacks or application configuration in public Actions logs.
        print('No se completó la operación. Revisar el servidor; no ejecutar migraciones automáticamente.', file=sys.stderr)
        sys.exit(1)
