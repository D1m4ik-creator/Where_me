const { copyFileSync, mkdirSync } = require('node:fs');
const { resolve } = require('node:path');

const root = resolve(__dirname, '..');
const packagePath = resolve(root, 'node_modules', 'qrcode-generator');
const assetsPath = resolve(root, 'public', 'assets');

mkdirSync(assetsPath, { recursive: true });
copyFileSync(
  resolve(packagePath, 'dist', 'qrcode.js'),
  resolve(assetsPath, 'qrcode-generator.js'),
);
copyFileSync(
  resolve(root, 'licenses', 'qrcode-generator.MIT.txt'),
  resolve(assetsPath, 'qrcode-generator.LICENSE.txt'),
);
