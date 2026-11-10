/**
 * Packing-list parser. Pure: it works on positioned text fragments, so the same code
 * handles the pdf.js text layer and Tesseract OCR words.
 *
 * Supplier format, one page = one pallet:
 *   Item No. | Description of goods (MATERIAL | COLOR) | Qty (spools) | Ctn No.
 *   a label in the left margin ("Pallet04", or "Loose cartons") and a "TOTAL:" row.
 */

export interface Frag { str: string; x: number; y: number; w: number; h: number }

export interface ParsedLine {
  material: string;
  color: string;
  /** null when the number could not be read (OCR) */
  spools: number | null;
  cartons: number | null;
  /** kg found in the text ("PLA PLUS 5KG"): a per-row weight override */
  weightG: number | null;
}

export interface ParsedPallet {
  page: number;
  label: string;        // as printed: "Pallet04", "Loose cartons"
  docNumber: string;    // "04", "LOOSE"
  lines: ParsedLine[];
  totalSpools: number | null;
  totalCartons: number | null;
  source: 'text' | 'ocr';
}

/** Words that extend a material name; used only when the column gap is not usable. */
const MATERIAL_WORDS = new Set([
  'PLUS', '+', 'SILK', 'MATTE', 'MARBLE', 'CARBON', 'CORE', 'CF', 'GF', 'PRO', 'HS', 'LW', 'WOOD', 'METAL',
  'GLOW', 'TOUGH', 'BASIC', 'HIGH', 'SPEED', 'LITE', 'AERO', 'RAPID',
]);
const MATERIAL_HEAD = /^(PLA|PETG?|PCTG|PC|PA|PP|PVA|PVB|ABS|ASA|TPU|TPE|HIPS|NYLON|PEEK)(?:[^A-Z][\w+-]*)?$/;
const PALLET_RE = /pa[l1i]{2}et/i;
const isMaterialHead = (s: string) => MATERIAL_HEAD.test(s.trim().split(/\s+/)[0].toUpperCase());
/** a number cell, possibly with OCR look-alikes, but with at least one real digit */
const isNumLike = (s: string) => /^[\dOolI|SB.,]{1,6}$/.test(s.trim()) && /\d/.test(s);

/** OCR confuses these inside numbers. */
function toInt(s: string): number | null {
  const t = s.trim().replace(/[Oo]/g, '0').replace(/[lI|]/g, '1').replace(/S/g, '5').replace(/B/g, '8').replace(/[.,]$/, '');
  return /^\d{1,5}$/.test(t) ? Number(t) : null;
}

const isPureInt = (s: string) => /^\d{1,5}$/.test(s.trim());

function groupLines(frags: Frag[]): Frag[][] {
  const items = frags
    .filter((f) => f.str.trim() !== '')
    .sort((a, b) => a.y + a.h / 2 - (b.y + b.h / 2));
  const lines: { cy: number; items: Frag[] }[] = [];
  for (const f of items) {
    const cy = f.y + f.h / 2;
    const last = lines[lines.length - 1];
    if (last && Math.abs(cy - last.cy) <= Math.max(f.h, 6) * 0.6) {
      last.items.push(f);
      last.cy = (last.cy * (last.items.length - 1) + cy) / last.items.length;
    } else {
      lines.push({ cy, items: [f] });
    }
  }
  return lines.map((l) => l.items.sort((a, b) => a.x - b.x));
}

function splitByVocabulary(words: string[]): [string, string] {
  let i = 0;
  if (words.length > 1 && MATERIAL_HEAD.test(words[0].toUpperCase())) {
    i = 1;
    while (i < words.length - 1 && (MATERIAL_WORDS.has(words[i].toUpperCase()) || /^\d+KG$/i.test(words[i]))) i++;
  } else {
    i = Math.max(1, Math.floor(words.length / 2));
  }
  return [words.slice(0, i).join(' '), words.slice(i).join(' ')];
}

/** Material and color are separate, centered table cells: the widest horizontal gap separates them. */
function splitDescription(mid: Frag[]): [string, string] {
  // A fragment may itself hold both cells separated by a run of spaces.
  const parts: Frag[] = [];
  for (const f of mid) {
    const chunks = f.str.trim().split(/\s{3,}/);
    if (chunks.length === 1) {
      parts.push(f);
    } else {
      const cw = f.w / Math.max(1, f.str.length);
      let offset = 0;
      for (const c of chunks) {
        const at = f.str.indexOf(c, offset);
        parts.push({ str: c, x: f.x + at * cw, y: f.y, w: c.length * cw, h: f.h });
        offset = at + c.length;
      }
    }
  }
  // pdf.js emits hyphens as separate fragments: "ASA - CFRP - CF" -> "ASA-CFRP-CF".
  const clean = (s: string) => s.replace(/\s+/g, ' ').replace(/ ?- ?/g, '-').trim();
  if (parts.length === 1) return splitByVocabulary(clean(parts[0].str).split(' '));

  let best = -1;
  let bestGap = 0;
  const gaps: number[] = [];
  for (let i = 0; i < parts.length - 1; i++) {
    const gap = parts[i + 1].x - (parts[i].x + parts[i].w);
    gaps.push(gap);
    if (gap > bestGap) {
      bestGap = gap;
      best = i;
    }
  }
  const h = Math.max(...parts.map((p) => p.h), 6);
  const second = [...gaps].sort((a, b) => b - a)[1] ?? 0;
  // Clear winner: a gap wider than a line height and well above any word space.
  if (best >= 0 && bestGap > h * 1.2 && bestGap > second * 1.6) {
    return [clean(parts.slice(0, best + 1).map((p) => p.str).join(' ')), clean(parts.slice(best + 1).map((p) => p.str).join(' '))];
  }
  return splitByVocabulary(clean(parts.map((p) => p.str).join(' ')).split(' '));
}

function extractWeight(material: string): { material: string; weightG: number | null } {
  const m = material.match(/\b(\d+(?:\.\d+)?)\s*KG\b/i);
  if (!m) return { material, weightG: null };
  return { material: material.replace(m[0], '').replace(/\s+/g, ' ').trim(), weightG: Math.round(Number(m[1]) * 1000) };
}

export function parsePage(frags: Frag[], page: number, source: 'text' | 'ocr'): ParsedPallet | null {
  const lines = groupLines(frags);
  const out: ParsedPallet = { page, label: '', docNumber: '', lines: [], totalSpools: null, totalCartons: null, source };
  const labelBits: string[] = [];

  for (const line of lines) {
    const text = line.map((f) => f.str).join(' ').replace(/\s+/g, ' ').trim();

    const pal = text.match(/pa[l1i]{2}et\s*[-_#.]?\s*([0-9OIl]{1,3})/i);
    if (pal && !out.label) {
      const n = toInt(pal[1]);
      out.label = `Pallet${String(n ?? pal[1]).padStart(2, '0')}`;
      out.docNumber = String(n ?? pal[1]).padStart(2, '0');
    }

    if (/t[o0]tal/i.test(text)) {
      const nums = line.flatMap((f) => f.str.trim().split(/\s+/)).map(toInt).filter((n): n is number => n !== null);
      if (nums.length >= 2) {
        out.totalSpools = nums[nums.length - 2];
        out.totalCartons = nums[nums.length - 1];
      }
      continue;
    }
    if (/description|qty|spools\)|ctn\s*no|[il]tem\s*no/i.test(text)) continue;

    // Split fragments that carry several whitespace-separated numbers at the row's end ("64 8").
    const cells: Frag[] = [];
    for (const f of line) {
      const m = f.str.trim().match(/^(\d{1,5})\s+(\d{1,5})$/);
      if (m) {
        cells.push({ ...f, str: m[1], w: f.w / 2 }, { ...f, str: m[2], x: f.x + f.w / 2, w: f.w / 2 });
      } else {
        cells.push(f);
      }
    }
    if (cells.length < 3) {
      // The margin label can sit on a line of its own ("cartons", under "Loose").
      if (cells.length <= 2 && !cells.some((c) => isPureInt(c.str)) && /^[A-Za-z ]{3,20}$/.test(text) && cells[0].x < 140) labelBits.push(text);
      continue;
    }
    // Up to two numbers close the row. OCR may garble one: the row is then kept with empty
    // quantities (flagged in the review) rather than silently dropped.
    let tail = cells.length;
    const nums: (number | null)[] = [];
    while (nums.length < 2 && tail > 1 && isNumLike(cells[tail - 1].str)) {
      nums.unshift(toInt(cells[tail - 1].str));
      tail--;
    }
    let body = cells.slice(0, tail);

    // Leading margin label fragments ("Pallet04", "Loose") come before the item number.
    const firstInt = body.findIndex((c) => isPureInt(c.str));
    if (firstInt > 0 && firstInt < body.length - 1) {
      const lead = body.slice(0, firstInt).map((c) => c.str.trim()).join(' ');
      if (!PALLET_RE.test(lead)) labelBits.push(lead);
      body = body.slice(firstInt);
    }
    if (body.length > 1 && toInt(body[0].str) !== null && body[0].str.trim().length <= 3) body = body.slice(1); // item no.
    // A misread item number ("J", "S$") or a label is still in front: start at the material.
    const headAt = body.findIndex((c) => isMaterialHead(c.str));
    if (headAt > 0 && headAt <= 3) {
      for (const c of body.slice(0, headAt)) {
        const t = c.str.trim();
        if (!PALLET_RE.test(t) && /^[A-Za-z]{4,}$/.test(t) && c.x < 140) labelBits.push(t);
      }
      body = body.slice(headAt);
    }
    if (body.length === 0) continue;

    const complete = nums.length === 2 && nums[0] !== null && nums[1] !== null;
    if (!complete) {
      if (!body.some((c) => isMaterialHead(c.str))) continue; // not a data row at all
      while (body.length > 2 && body[body.length - 1].str.trim().length <= 2) body = body.slice(0, -1); // number debris
    }

    const [rawMaterial, color] = splitDescription(body);
    if (!rawMaterial || !color || !/[A-Za-z]/.test(rawMaterial)) continue;
    const { material, weightG } = extractWeight(rawMaterial.toUpperCase());
    out.lines.push({
      material, color: color.toUpperCase(), weightG,
      spools: complete ? nums[0] : null,
      cartons: complete ? nums[1] : null,
    });
  }

  if (out.lines.length === 0) return null;
  if (!out.label) {
    out.label = labelBits.join(' ').replace(/\s+/g, ' ').trim() || `Page ${page}`;
    out.docNumber = labelBits.length ? labelBits[0].toUpperCase().slice(0, 16) : `P${page}`;
  }
  return out;
}


/** spools / cartons must be a whole number: partial cartons are not tracked. */
export function spoolsPerCarton(spools: number, cartons: number): number | null {
  if (!cartons || !spools || spools % cartons !== 0) return null;
  return spools / cartons;
}
