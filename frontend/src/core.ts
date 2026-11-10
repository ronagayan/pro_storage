import { useEffect, useState } from 'preact/hooks';

// ---------- types ----------
export interface Tag { id: number; color_name: string; color_hex: string; sub_number: number; label: string; pallet_id?: number | null }
export interface Access { score: number; key: 'ok' | 'receiving' | 'forklift' | 'blocked'; label: string }
export interface Pallet {
  id: number; name: string; doc_number: string; brand_id: number; brand: string; arrival_date: string;
  status: 'waiting_tag' | 'active' | 'archived'; tag: Tag | null; slot_id: string | null; slot_name: string | null;
  access: Access | null; cartons_total: number; lines_count: number;
}
export interface Line {
  id: number; product_id: number; material: string; color: string; display_hex: string | null;
  weight_g: number; diameter_mm: number; cartons: number; spools_per_carton: number; shelf_count: number; cell: string | null;
}
export interface PalletDetail extends Pallet { lines: Line[] }
export interface Segment { id: number; is_corner: boolean; map_col: number; map_row: number }
export interface Slot { id: string; segment_id: number; level: 'B' | 'T'; pos: string; name: string }
export interface Brand { id: number; name: string; default_weight_g: number; default_diameter_mm: number }
export interface AppState {
  segments: Segment[]; slots: Slot[]; tags: Tag[]; pallets: Pallet[]; brands: Brand[];
  settings: Record<string, string | null>; replenish_count: number;
}
export interface Product {
  id: number; brand_id: number; brand: string; material: string; color: string; weight_g: number; diameter_mm: number;
  display_hex: string | null; shelf_count: number; cell: string | null; not_on_site: boolean;
}
export interface Movement {
  id: number; ts: string; device: string | null; type: string;
  product: { id: number; label: string; display_hex: string | null } | null;
  from_pallet: PalletRef | null; to_pallet: PalletRef | null; swapped_pallet: PalletRef | null;
  from_slot: string | null; to_slot: string | null; from_slot_name: string; to_slot_name: string;
  tag: { id: number; label: string; color_hex: string } | null;
  qty: number; unit: string | null; spools: number | null;
  is_undo: boolean; undone: boolean; undoable: boolean; flagged: boolean; note: string | null;
}
export interface PalletRef { id: number; name: string; tag: Tag | null; status: string }
export interface RemoveResult {
  dest: string; spools: number; cell: string | null; movement_id: number; pallet_empty: boolean; to_pallet: Pallet | null;
}

// ---------- tiny store ----------
type Listener = () => void;
function createStore<T>(initial: T) {
  let value = initial;
  const listeners = new Set<Listener>();
  return {
    get: () => value,
    set(v: T) { value = v; listeners.forEach((l) => l()); },
    use(): T {
      const [, tick] = useState(0);
      useEffect(() => {
        const l = () => tick((n) => n + 1);
        listeners.add(l);
        return () => { listeners.delete(l); };
      }, []);
      return value;
    },
  };
}

export const session = createStore<{ status: 'loading' | 'out' | 'in' | 'error'; device?: { id: number; name: string }; message?: string }>({ status: 'loading' });
export const appState = createStore<AppState | null>(null);

// ---------- API ----------
let csrf = '';

export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public data: Record<string, unknown>) {
    super(message);
  }
}

export async function api<T = unknown>(path: string, body?: unknown): Promise<T> {
  let res: Response;
  try {
    res = await fetch('/api' + path, {
      method: body === undefined ? 'GET' : 'POST',
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'stock-app',
        ...(body === undefined ? {} : { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError(0, 'network', 'אין חיבור לשרת. בדקו את ה-Wi-Fi ונסו שוב.', {});
  }
  let data: Record<string, unknown> = {};
  try { data = await res.json(); } catch { /* non-JSON error page */ }
  if (!res.ok) {
    if (res.status === 401 && path !== '/pair') session.set({ status: 'out' });
    throw new ApiError(res.status, String(data.error ?? 'error'), String(data.message ?? 'שגיאה. נסו שוב.'), data);
  }
  return data as T;
}

/** multipart upload (the browser sets the Content-Type boundary itself) */
export async function upload<T = unknown>(path: string, form: FormData): Promise<T> {
  const res = await fetch('/api' + path, {
    method: 'POST', credentials: 'same-origin', body: form,
    headers: { 'X-Requested-With': 'stock-app', 'X-CSRF-Token': csrf },
  });
  let data: Record<string, unknown> = {};
  try { data = await res.json(); } catch { /* non-JSON error page */ }
  if (!res.ok) throw new ApiError(res.status, String(data.error ?? 'error'), String(data.message ?? 'שגיאה. נסו שוב.'), data);
  return data as T;
}

interface Me { paired: boolean; device?: { id: number; name: string }; csrf?: string }

function applyMe(me: Me) {
  if (me.paired && me.device) {
    csrf = me.csrf ?? '';
    session.set({ status: 'in', device: me.device });
  } else {
    session.set({ status: 'out' });
  }
}

export async function loadSession() {
  try {
    applyMe(await api<Me>('/me'));
  } catch (e) {
    session.set({ status: 'error', message: e instanceof Error ? e.message : 'שגיאה' });
  }
}

export async function pair(password: string, name: string) {
  applyMe(await api<Me>('/pair', { password, name }));
}

export async function refreshState(): Promise<AppState> {
  const s = await api<AppState>('/state');
  appState.set(s);
  return s;
}

// ---------- router ----------
const path = createStore(location.pathname + location.search);
window.addEventListener('popstate', () => path.set(location.pathname + location.search));

export function navigate(to: string, replace = false) {
  if (to === location.pathname + location.search) return;
  if (replace) history.replaceState(null, '', to); else history.pushState(null, '', to);
  path.set(to);
  window.scrollTo(0, 0);
}
export const usePath = () => path.use();

// ---------- helpers ----------
/** Readable ink on a tag / filament color. */
export function inkOn(hex: string | null | undefined): string {
  if (!hex || !/^#[0-9a-f]{6}$/i.test(hex)) return '#1b1d1a';
  const n = parseInt(hex.slice(1), 16);
  const lum = (0.299 * (n >> 16) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255)) / 255;
  return lum > 0.6 ? '#1b1d1a' : '#ffffff';
}

export function fmtTime(iso: string): string {
  const d = new Date(iso);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${pad(d.getDate())}.${pad(d.getMonth() + 1)} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function todayIso(): string {
  const d = new Date();
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}

export const errMsg = (e: unknown) => (e instanceof Error ? e.message : 'שגיאה. נסו שוב.');

export const RECEIVING = 'קליטה';
export const POS_NAME: Record<string, string> = {
  FR: 'קדמי ימין', FL: 'קדמי שמאל', BR: 'אחורי ימין', BL: 'אחורי שמאל', R: 'ימין', M: 'אמצע', L: 'שמאל',
};

/** A back slot is blocked when the front slot on the same side is occupied. */
export function isBlockedSlot(slotId: string, occupied: Set<string>): boolean {
  const [seg, level, pos] = slotId.split('-');
  return level === 'B' && pos[0] === 'B' && occupied.has(`${seg}-B-F${pos[1]}`);
}
