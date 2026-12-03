import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import {spawnSync} from 'node:child_process';

const component = process.argv[2];
if (!['frontend', 'backend'].includes(component)) throw Error('Componente inválido');
const sha = spawnSync('git', ['rev-parse', 'HEAD'], {encoding: 'utf8'}).stdout.trim();
if (!/^[0-9a-f]{40}$/.test(sha) || sha !== process.env.GITHUB_SHA) throw Error('Commit inesperado');
const stage = fs.mkdtempSync(path.join(os.tmpdir(), 'tonito-package-'));
function copy(source, relative) {
  const stat = fs.lstatSync(source);
  if (stat.isSymbolicLink() || relative.split('/').some(p => p.startsWith('.'))) return;
  if (stat.isDirectory()) {
    for (const entry of fs.readdirSync(source)) copy(path.join(source, entry), relative ? `${relative}/${entry}` : entry);
  } else if (stat.isFile()) {
    const target = path.join(stage, relative);
    fs.mkdirSync(path.dirname(target), {recursive: true});
    fs.copyFileSync(source, target);
  }
}
try {
  if (component === 'frontend') copy('build/frontend/browser', '');
  else for (const relative of ['app', 'config', 'database', 'resources', 'routes', 'vendor',
    'artisan', 'composer.json', 'composer.lock', 'bootstrap/app.php', 'bootstrap/providers.php', 'public/index.php'])
    copy(relative, relative);
  fs.writeFileSync(path.join(stage, 'tonito-release.json'), JSON.stringify({component, sha}));
  fs.mkdirSync('release', {recursive: true});
  const out = path.resolve('release/tonito.tar.gz');
  const tar = spawnSync('tar', ['-czf', out, '-C', stage, '.'], {stdio: 'inherit'});
  if (tar.status !== 0) throw Error('No se pudo crear el paquete');
  console.log(`Paquete preparado para ${component}, commit ${sha}.`);
} finally { fs.rmSync(stage, {recursive: true, force: true}); }
