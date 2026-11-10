import { type Frag, type ParsedPallet, parsePage } from './parse';

export interface ReadProgress { page: number; pages: number; ocr: boolean }

const OCR_SCALE = 2.5; // ~180 dpi: enough for the supplier's table font
const OCR_PATH = '/vendor/ocr';

/**
 * Read a packing list in the browser. pdf.js text layer first; a page without one
 * (a scan) is rendered and read with Tesseract.js. One page = one pallet.
 * Both libraries are loaded on demand, so they cost nothing until a PDF is opened.
 */
export async function readPackingList(file: File, onProgress: (p: ReadProgress) => void): Promise<{ pallets: ParsedPallet[]; emptyPages: number[] }> {
  const [pdfjs, worker] = await Promise.all([
    import('pdfjs-dist'),
    import('pdfjs-dist/build/pdf.worker.min.js?url'),
  ]);
  pdfjs.GlobalWorkerOptions.workerSrc = worker.default;

  const doc = await pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()) }).promise;
  const pallets: ParsedPallet[] = [];
  const emptyPages: number[] = [];
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  let ocr: any = null;

  try {
    for (let n = 1; n <= doc.numPages; n++) {
      const page = await doc.getPage(n);
      const vp = page.getViewport({ scale: 1 });
      const tc = await page.getTextContent();
      const frags: Frag[] = [];
      for (const it of tc.items) {
        if (!('str' in it)) continue;
        frags.push({ str: it.str, x: it.transform[4], y: vp.height - it.transform[5] - it.height, w: it.width, h: it.height });
      }
      const hasText = frags.filter((f) => /[A-Za-z]{2}/.test(f.str)).length >= 4;
      onProgress({ page: n, pages: doc.numPages, ocr: !hasText });

      let parsed = hasText ? parsePage(frags, n, 'text') : null;
      if (!parsed && !hasText) {
        if (!ocr) {
          const { createWorker } = await import('tesseract.js');
          ocr = await createWorker('eng', 1, { workerPath: `${OCR_PATH}/worker.min.js`, corePath: OCR_PATH, langPath: OCR_PATH, gzip: true });
          await ocr.setParameters({ preserve_interword_spaces: '1' });
        }
        const view = page.getViewport({ scale: OCR_SCALE });
        const canvas = document.createElement('canvas');
        canvas.width = Math.ceil(view.width);
        canvas.height = Math.ceil(view.height);
        const ctx = canvas.getContext('2d')!;
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        await page.render({ canvasContext: ctx, viewport: view }).promise;
        eraseTableLines(ctx, canvas.width, canvas.height);
        // PSM 4 (one column of text) keeps table rows together; sparse mode is the fallback.
        for (const psm of ['4', '11']) {
          await ocr.setParameters({ tessedit_pageseg_mode: psm });
          const { data } = await ocr.recognize(canvas);
          const words: Frag[] = (data.words ?? []).map((w: { text: string; bbox: { x0: number; y0: number; x1: number; y1: number } }) => ({
            str: w.text.replace(/[|[\]{}_]/g, '').trim(), // leftovers of table borders
            x: w.bbox.x0 / OCR_SCALE, y: w.bbox.y0 / OCR_SCALE,
            w: (w.bbox.x1 - w.bbox.x0) / OCR_SCALE, h: (w.bbox.y1 - w.bbox.y0) / OCR_SCALE,
          }));
          const attempt = parsePage(words, n, 'ocr');
          if (attempt && (!parsed || attempt.lines.length > parsed.lines.length)) parsed = attempt;
          if (parsed && parsed.totalSpools !== null) break;
        }
        canvas.width = canvas.height = 0; // free memory on phones
      }
      if (parsed) pallets.push(parsed); else emptyPages.push(n);
    }
  } finally {
    if (ocr) await ocr.terminate();
    await doc.destroy();
  }
  return { pallets, emptyPages };
}

/**
 * Table borders confuse OCR (cells get read as "|" and "["). Whiten every long dark run:
 * a horizontal or vertical line far longer than any letter stroke.
 */
function eraseTableLines(ctx: CanvasRenderingContext2D, width: number, height: number): void {
  const img = ctx.getImageData(0, 0, width, height);
  const px = img.data;
  const dark = new Uint8Array(width * height);
  for (let i = 0, p = 0; i < dark.length; i++, p += 4) {
    dark[i] = px[p] * 0.299 + px[p + 1] * 0.587 + px[p + 2] * 0.114 < 140 ? 1 : 0;
  }
  const erase = new Uint8Array(width * height);
  const minRun = Math.round(width * 0.04); // ~60px at OCR scale; letters are far shorter
  for (let y = 0; y < height; y++) {
    let start = -1;
    for (let x = 0; x <= width; x++) {
      const d = x < width && dark[y * width + x];
      if (d && start < 0) start = x;
      else if (!d && start >= 0) {
        if (x - start >= minRun) erase.fill(1, y * width + start, y * width + x);
        start = -1;
      }
    }
  }
  for (let x = 0; x < width; x++) {
    let start = -1;
    for (let y = 0; y <= height; y++) {
      const d = y < height && dark[y * width + x];
      if (d && start < 0) start = y;
      else if (!d && start >= 0) {
        if (y - start >= minRun) for (let k = start; k < y; k++) erase[k * width + x] = 1;
        start = -1;
      }
    }
  }
  for (let i = 0, p = 0; i < erase.length; i++, p += 4) {
    if (erase[i]) px[p] = px[p + 1] = px[p + 2] = 255;
  }
  ctx.putImageData(img, 0, 0);
}
