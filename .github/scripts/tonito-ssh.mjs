import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {spawn, spawnSync} from 'node:child_process';

const [operation, value] = process.argv.slice(2);
const component = process.env.TONITO_COMPONENT;
const host = process.env.TONITO_SSH_HOST;
const user = process.env.TONITO_SSH_USER;
const release = `${process.env.GITHUB_RUN_ID}-${process.env.GITHUB_RUN_ATTEMPT}`;
if (!['frontend', 'backend'].includes(component) || host !== '200.141.26.233' || user !== `tonito-deploy-${component}`)
  throw Error('Configuración de despliegue inválida');
if (!['check', 'deploy', 'rollback'].includes(operation)) throw Error('Operación inválida');
if (operation === 'deploy' && !/^[0-9]{1,20}-[0-9]{1,5}$/.test(release)) throw Error('Identificador inválido');
if (operation === 'rollback' && !/^[0-9]{1,20}-[0-9]{1,5}$/.test(value || '')) throw Error('Respaldo inválido');
const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'tonito-actions-'));
fs.chmodSync(temp, 0o700);
const identity = path.join(temp, 'identity');
fs.writeFileSync(identity, `${process.env.TONITO_DEPLOY_SSH_KEY?.trim()}\n`, {mode: 0o600});
const knownHosts = path.resolve('.github/deploy/known_hosts');
const connection = path.join(temp, 'ssh.sock');
const reusable = operation === 'deploy';
const sshOptions = ['-T', '-i', identity,
  '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'PasswordAuthentication=no',
  '-o', 'KbdInteractiveAuthentication=no', '-o', 'StrictHostKeyChecking=yes',
  '-o', `UserKnownHostsFile=${knownHosts}`, '-o', 'GlobalKnownHostsFile=/dev/null',
  '-o', 'ConnectTimeout=20', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3',
  '-o', 'LogLevel=ERROR'];
const destination = `${user}@${host}`;
if (reusable) sshOptions.push('-o', 'ControlMaster=auto', '-o', 'ControlPersist=30s', '-S', connection);

async function ssh(command, inputFile) {
  return await new Promise((resolve, reject) => {
    const child = spawn('ssh', [...sshOptions, destination, command], {stdio: ['pipe', 'pipe', 'pipe']});
    let output = '', error = '';
    child.stdout.on('data', b => { output += b; });
    child.stderr.on('data', b => { error += b; });
    child.on('error', reject);
    let input;
    if (inputFile) {
      input = fs.createReadStream(inputFile);
      input.on('error', () => { child.kill(); reject(Error('No se pudo leer el paquete')); });
      child.stdin.on('error', () => {});
      input.pipe(child.stdin);
    } else child.stdin.end();
    child.on('close', code => {
      input?.destroy();
      if (code !== 0) return reject(Error(`Falló SSH durante ${command.split(' ')[0]} (${code}). ${error.slice(0, 500)}`));
      try { resolve(JSON.parse(output)); } catch { reject(Error('Respuesta SSH inesperada')); }
    });
  });
}
try {
  let result;
  if (operation === 'check') {
    result = await ssh('check');
    if (!result.ok || result.mode !== 'read-only' || result.component !== component) throw Error('Prueba de identidad inválida');
  } else if (operation === 'deploy') {
    await ssh('check');
    await ssh(`upload ${release}`, value);
    result = await ssh(`deploy ${release}`);
  } else result = await ssh(`rollback ${value}`);
  console.log(JSON.stringify(result, null, 2));
  if (process.env.GITHUB_STEP_SUMMARY) fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY,
    `## Toñito · ${component}\n\nOperación: **${operation}**\n\n\`\`\`json\n${JSON.stringify(result, null, 2)}\n\`\`\`\n\n` +
    (operation === 'check' ? 'Prueba de lectura: no publica código ni ejecuta migraciones.\n' : 'Conserva el identificador `backup` para una reversión manual. No se ejecutaron migraciones.\n'));
} finally {
  if (reusable && fs.existsSync(connection)) {
    spawnSync('ssh', ['-S', connection, '-O', 'exit', destination], {stdio: 'ignore', timeout: 3000});
  }
  fs.rmSync(temp, {recursive: true, force: true});
}
