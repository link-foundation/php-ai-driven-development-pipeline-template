const assert = require('node:assert/strict');
const fs = require('node:fs');
const { createRequire } = require('node:module');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { test } = require('node:test');
const {
  ElectronInstaller,
  readMetadata,
} = require('electron-installer-common');
const windows = createRequire(require.resolve('electron-winstaller'));
const asar = windows('@electron/asar');

function workspace(t) {
  const dir = fs.mkdtempSync(join(tmpdir(), 'installer-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  return dir;
}

test('installer graph excludes deprecated registry releases', () => {
  const { packages } = require('../package-lock.json');
  assert.deepEqual(
    Object.keys(packages).filter((key) => packages[key].deprecated),
    []
  );
});

test('both installers read an ASAR discovered inside an app bundle', async (t) => {
  const src = workspace(t);
  const resources = join(src, 'Demo.app', 'Contents', 'Resources');
  fs.mkdirSync(resources, { recursive: true });
  const app = join(src, 'app');
  fs.mkdirSync(app);
  const metadata = { name: 'demo', version: '1.0.0' };
  fs.writeFileSync(join(app, 'package.json'), JSON.stringify(metadata));
  const archive = join(resources, 'app.asar');
  await asar.createPackage(app, archive);
  assert.deepEqual(
    JSON.parse(asar.extractFile(archive, 'package.json')),
    metadata
  );
  assert.deepEqual(await readMetadata({ src, logger() {} }), metadata);
});

test('Linux installers find and move the matching package', async (t) => {
  const dir = workspace(t);
  for (const ext of ['deb', 'rpm']) {
    const installer = new ElectronInstaller({});
    const name = `demo.${ext}`;
    fs.writeFileSync(join(dir, name), 'demo');
    installer.packagePattern = join(dir, `*.${ext}`);
    installer.options = {
      dest: join(dir, 'out'),
      rename: (dest, file) => join(dest, file),
    };
    await installer.movePackage();
    assert.deepEqual(installer.options.packagePaths, [join(dir, 'out', name)]);
  }
});

test('temp cleans literal paths synchronously and asynchronously', async (t) => {
  const temp = windows('temp').track();
  const dir = workspace(t);
  for (const sync of [true, false]) {
    const folder = temp.mkdirSync({ dir, prefix: '[abc]' });
    const file = temp.openSync({ dir, prefix: '[abc]' });
    fs.closeSync(file.fd);
    const sibling = file.path.replace('[abc]', 'a');
    fs.writeFileSync(sibling, 'keep');
    fs.writeFileSync(join(folder, 'item'), 'delete');
    if (sync) {
      temp.cleanupSync();
    } else {
      await temp.cleanup();
    }
    assert.equal(fs.existsSync(folder), false);
    assert.equal(fs.existsSync(file.path), false);
    assert.equal(fs.readFileSync(sibling, 'utf8'), 'keep');
  }
});
