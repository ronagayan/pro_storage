// Copies the self-hosted OCR runtime (Tesseract.js worker, WASM core, English data) into
// public/vendor/ocr. Run once after `npm install`:  npm run vendor
// These files are committed so the server needs no CDN and no Node.
import { copyFileSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';

const out = resolve(process.cwd(), '../public/vendor/ocr');
mkdirSync(out, { recursive: true });
const files = [
  ['node_modules/tesseract.js/dist/worker.min.js', 'worker.min.js'],
  ['node_modules/tesseract.js-core/tesseract-core-simd-lstm.wasm.js', 'tesseract-core-simd-lstm.wasm.js'],
  ['node_modules/tesseract.js-core/tesseract-core-lstm.wasm.js', 'tesseract-core-lstm.wasm.js'],
  ['node_modules/@tesseract.js-data/eng/4.0.0_best_int/eng.traineddata.gz', 'eng.traineddata.gz'],
];
for (const [from, to] of files) {
  copyFileSync(resolve(process.cwd(), from), resolve(out, to));
  console.log('copied', to);
}
