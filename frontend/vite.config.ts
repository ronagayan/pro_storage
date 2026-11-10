import { defineConfig, type Plugin } from 'vite';
import preact from '@preact/preset-vite';
import { rmSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const outDir = resolve(process.cwd(), '../public');

/** public/ also holds PHP files, so only the hashed assets folder is wiped; sw.js gets a build id. */
function stockBuild(): Plugin {
  return {
    name: 'stock-build',
    apply: 'build',
    buildStart() {
      rmSync(resolve(outDir, 'assets'), { recursive: true, force: true });
    },
    closeBundle() {
      const sw = resolve(outDir, 'sw.js');
      writeFileSync(sw, readFileSync(sw, 'utf8').replace('__BUILD__', Date.now().toString(36)));
    },
  };
}

export default defineConfig({
  plugins: [preact(), stockBuild()],
  publicDir: 'static',
  build: { outDir, emptyOutDir: false, target: 'es2019' },
  server: { proxy: { '/api': 'http://127.0.0.1:8080' } },
});
