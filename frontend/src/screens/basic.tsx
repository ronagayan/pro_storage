import { useEffect, useState } from 'preact/hooks';
import {
  type AppState, type Movement, type Pallet, type Product, type Tag,
  api, errMsg, fmtTime, navigate, pair, refreshState, session,
} from '../core';
import { AccessBadge, Dot, ErrorBox, Field, Link, NumInput, Page, Spinner, TagChip, confirmDialog, toast, toastError, useLoad } from '../ui';
import { takePendingRedirect } from './PalletScreen';

// ---------- login (device pairing) ----------
export function LoginScreen() {
  const ua = navigator.userAgent;
  const guess = /iPhone|iPad/.test(ua) ? 'אייפון' : /Android/.test(ua) ? 'אנדרואיד' : 'מחשב';
  const [password, setPassword] = useState('');
  const [name, setName] = useState(guess);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const submit = async (e: Event) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    try {
      await pair(password, name);
    } catch (err) {
      setError(errMsg(err));
      setBusy(false);
    }
  };
  return (
    <div class="login">
      <form class="login-card" onSubmit={submit}>
        <img src="/icon.svg" width="64" height="64" alt="" />
        <h1>Promaker Stock</h1>
        <p class="muted">חיבור חד-פעמי של המכשיר. אחרי זה הוא נשאר מחובר עד שמנתקים אותו מההגדרות.</p>
        <Field label="סיסמת האפליקציה">
          <input class="input" type="password" autocomplete="current-password" required value={password} onInput={(e) => setPassword(e.currentTarget.value)} />
        </Field>
        <Field label="שם המכשיר" hint="כך הוא יופיע ביומן וברשימת המכשירים">
          <input class="input" type="text" maxLength={80} value={name} onInput={(e) => setName(e.currentTarget.value)} />
        </Field>
        {error && <p class="form-error" role="alert">{error}</p>}
        <button class="btn btn-primary btn-block btn-big" disabled={busy || !password}>{busy ? 'מתחבר…' : 'חבר את המכשיר'}</button>
      </form>
    </div>
  );
}

// ---------- home ----------
function PalletCard({ p }: { p: Pallet }) {
  return (
    <Link href={`/pallet/${p.id}`} class="pallet-card">
      <TagChip tag={p.tag} size="lg" />
      <span class="pallet-card-text">
        <b>{p.tag?.label ?? 'ממתין לתגית'}</b>
        <small>{p.name}</small>
        {p.status === 'active' && <small class="pallet-card-place">{p.slot_name} <AccessBadge access={p.access} /></small>}
      </span>
      <span class="pallet-card-count"><b>{p.cartons_total}</b><small>קרטונים</small></span>
    </Link>
  );
}

export function HomeScreen({ state }: { state: AppState }) {
  const [q, setQ] = useState('');
  const active = state.pallets.filter((p) => p.status === 'active');
  const waiting = state.pallets.filter((p) => p.status === 'waiting_tag');
  return (
    <Page title="מלאי פילמנט">
      <form class="search-form" onSubmit={(e) => { e.preventDefault(); if (q.trim()) navigate(`/search?q=${encodeURIComponent(q.trim())}`); }}>
        <input class="input" type="search" placeholder="איפה זה? חיפוש חומר / צבע" value={q} onInput={(e) => setQ(e.currentTarget.value)} dir="auto" enterkeyhint="search" />
        <button class="btn btn-primary" aria-label="חפש">חפש</button>
      </form>

      <div class="tiles">
        <div class="tile tile-muted">
          <b>{state.replenish_count}</b>
          <span>תאים להשלמה</span>
          <small>מדפים — שלב 3</small>
        </div>
        <Link href="/map" class="tile">
          <b>{active.filter((p) => p.slot_id).length}<i>/{state.slots.length}</i></b>
          <span>מקומות תפוסים</span>
          <small>למפת המחסן ←</small>
        </Link>
      </div>

      {waiting.length > 0 && (
        <section>
          <h2>ממתינים לתגית <span class="count">{waiting.length}</span></h2>
          <p class="muted small">הדביקו תגית פנויה על המשטח, סרקו אותה ובחרו את המשטח.</p>
          <div class="pallet-list">{waiting.map((p) => <PalletCard key={p.id} p={p} />)}</div>
        </section>
      )}

      <section>
        <h2>משטחים פעילים <span class="count">{active.length}</span></h2>
        {active.length === 0 && <p class="empty">אין משטחים פעילים.</p>}
        <div class="pallet-list">{active.map((p) => <PalletCard key={p.id} p={p} />)}</div>
      </section>

      <Link href="/shipment/pdf" class="btn btn-primary btn-block">+ קליטת משלוח מ-PDF</Link>
      <Link href="/shipment/new" class="btn btn-block">+ קליטת משלוח ידנית</Link>
    </Page>
  );
}

// ---------- /t/{n}: NFC tag ----------
export function TagScreen({ n, state }: { n: number; state: AppState }) {
  const { data: tag, error, reload } = useLoad<Tag>(() => api(`/tags/${n}`), [n]);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!tag?.pallet_id) return;
    // "שנה יעד → scan the target pallet's tag": a carton is waiting for this scan.
    const pending = takePendingRedirect();
    const target = tag.pallet_id;
    if (pending && pending.fromPalletId !== target) {
      void (async () => {
        if (await confirmDialog(`להעביר את הקרטון (${pending.label}) למשטח ${tag.label}?`, 'העבר', 'ביטול')) {
          try {
            await api(`/movements/${pending.movementId}/redirect`, { dest: 'pallet', to_pallet_id: target });
            await refreshState();
            toast(`הקרטון עבר ל${tag.label}`);
          } catch (e) {
            toastError(errMsg(e));
          }
        }
        navigate(`/pallet/${target}`, true);
      })();
    } else {
      navigate(`/pallet/${target}`, true);
    }
  }, [tag?.pallet_id]);

  if (error) return <Page title="תגית" back="/"><ErrorBox message={error} onRetry={reload} /></Page>;
  if (!tag || tag.pallet_id) return <Page title="תגית" back="/"><Spinner /></Page>;

  const waiting = state.pallets.filter((p) => p.status === 'waiting_tag');
  const assign = async (p: Pallet) => {
    if (busy) return;
    setBusy(true);
    try {
      await api(`/tags/${tag.id}/assign`, { pallet_id: p.id });
      await refreshState();
      navigate(`/pallet/${p.id}?place=1`, true); // next: "איפה הוא עומד?"
    } catch (e) {
      toastError(errMsg(e));
      setBusy(false);
      void reload();
    }
  };

  return (
    <Page title="שיוך תגית" back="/">
      <section class="pallet-head">
        <TagChip tag={tag} size="xl" />
        <div class="pallet-head-text">
          <div class="pallet-tag-label">{tag.label}</div>
          <div class="pallet-name">התגית פנויה. לאיזה משטח לשייך אותה?</div>
        </div>
      </section>
      {waiting.length === 0 ? (
        <>
          <p class="empty">אין משטחים שממתינים לתגית.</p>
          <Link href="/shipment/pdf" class="btn btn-primary btn-block">+ קליטת משלוח מ-PDF</Link>
          <Link href="/shipment/new" class="btn btn-block">+ קליטת משלוח ידנית</Link>
        </>
      ) : (
        <ul class="pick-list">
          {waiting.map((p) => (
            <li key={p.id}>
              <button class="pick-row pick-row-big" disabled={busy} onClick={() => assign(p)}>
                <span class="pick-text"><b>{p.name}</b><small>{p.lines_count} מוצרים · {p.cartons_total} קרטונים</small></span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </Page>
  );
}

// ---------- "where is it" search ----------
type Found = Product & { pallets: { pallet: Pallet; cartons: number; spools_per_carton: number }[] };

export function SearchScreen({ query }: { query: string }) {
  const [q, setQ] = useState(query);
  const { data, error, reload } = useLoad<{ items: Found[] }>(() => api(`/search?q=${encodeURIComponent(query)}`), [query]);
  return (
    <Page title="איפה זה?" back="/">
      <form class="search-form" onSubmit={(e) => { e.preventDefault(); navigate(`/search?q=${encodeURIComponent(q.trim())}`, true); }}>
        <input class="input" type="search" value={q} onInput={(e) => setQ(e.currentTarget.value)} dir="auto" placeholder="חומר / צבע / מותג" enterkeyhint="search" />
        <button class="btn btn-primary">חפש</button>
      </form>
      {error && <ErrorBox message={error} onRetry={reload} />}
      {!data && !error && <Spinner />}
      {data && data.items.length === 0 && <p class="empty">לא נמצאו מוצרים.</p>}
      {data?.items.map((p) => (
        <section key={p.id} class="found">
          <div class="found-head">
            <Dot hex={p.display_hex} />
            <div>
              <div class="line-name" dir="ltr">{p.brand} · {p.material} <b>{p.color}</b></div>
              <div class="line-meta">
                <span>{p.cell ? <>תא <b dir="ltr">{p.cell}</b></> : 'אין תא'}</span><span>·</span><span>{p.shelf_count} במדף</span>
              </div>
            </div>
          </div>
          {p.pallets.length === 0 && <p class="muted small">לא נמצא על אף משטח פעיל.</p>}
          {p.pallets.map((x, i) => (
            <Link key={x.pallet.id} href={`/pallet/${x.pallet.id}`} class="found-pallet">
              <TagChip tag={x.pallet.tag} size="md" />
              <span class="pick-text">
                <b>{x.pallet.tag?.label} {i === 0 && p.pallets.length > 1 && <span class="badge badge-ok">מומלץ</span>}</b>
                <small>{x.pallet.slot_name} <AccessBadge access={x.pallet.access} /></small>
              </span>
              <span class="pallet-card-count"><b>{x.cartons}</b><small>קרטונים</small></span>
            </Link>
          ))}
        </section>
      ))}
    </Page>
  );
}

// ---------- journal ----------
const TYPE_LABEL: Record<string, string> = {
  carton_to_shelf: 'קרטון למדף', carton_wholesale: 'קרטון לסיטונאי', carton_to_pallet: 'קרטון למשטח אחר',
  carton_add: 'קרטון נוסף למשטח', line_add: 'מוצר נוסף למשטח', shelf_add_manual: 'תוספת ידנית למדף',
  shelf_set_count: 'ספירת תא', order_completed: 'הזמנה הושלמה', order_reversed: 'הזמנה בוטלה',
  tag_assign: 'שיוך תגית', tag_release: 'שחרור תגית', pallet_move: 'העברת משטח', count_session: 'סבב ספירה',
};

function describe(m: Movement): string {
  const pal = (p: Movement['from_pallet']) => (p ? p.tag?.label ?? p.name : '');
  // Hebrew reads right-to-left, so "from ← to".
  switch (m.type) {
    case 'pallet_move':
      return `${pal(m.to_pallet)}: ${m.from_slot_name} ← ${m.to_slot_name}`
        + (m.swapped_pallet ? ` (החלפה עם ${pal(m.swapped_pallet)})` : '');
    case 'tag_assign':
    case 'tag_release':
      return `${m.tag?.label ?? ''} · ${(m.to_pallet ?? m.from_pallet)?.name ?? ''}`;
    case 'carton_to_pallet':
      return `${m.product?.label ?? ''} · ${pal(m.from_pallet)} ← ${pal(m.to_pallet)}`;
    default: {
      const p = m.from_pallet ?? m.to_pallet;
      const qty = m.unit === 'carton' ? `${Math.abs(m.qty)} קרטון` + (m.spools ? ` (${m.spools} סלילים בקרטון)` : '') : `${Math.abs(m.qty)}`;
      return [m.product?.label, qty, p ? p.name : ''].filter(Boolean).join(' · ');
    }
  }
}

export function JournalScreen({ params }: { params: URLSearchParams }) {
  const type = params.get('type') ?? '';
  const palletId = params.get('pallet_id') ?? '';
  const [items, setItems] = useState<Movement[] | null>(null);
  const [next, setNext] = useState<number | null>(null);
  const [error, setError] = useState('');

  const load = async (before?: number) => {
    try {
      const qs = new URLSearchParams();
      if (type) qs.set('type', type);
      if (palletId) qs.set('pallet_id', palletId);
      if (before) qs.set('before', String(before));
      const r = await api<{ items: Movement[]; next_before: number | null }>(`/movements?${qs}`);
      setItems((prev) => (before && prev ? [...prev, ...r.items] : r.items));
      setNext(r.next_before);
      setError('');
    } catch (e) {
      setError(errMsg(e));
    }
  };
  useEffect(() => { setItems(null); void load(); }, [type, palletId]);

  const undo = async (m: Movement) => {
    if (!(await confirmDialog(`לבטל: ${TYPE_LABEL[m.type]}?`, 'בטל תנועה', 'השאר'))) return;
    try {
      const r = await api<{ flagged: boolean }>(`/movements/${m.id}/undo`, {});
      toast(r.flagged ? 'בוטל. שימו לב: המלאי במדף אופס ל-0' : 'התנועה בוטלה');
      await Promise.all([load(), refreshState()]);
    } catch (e) {
      toastError(errMsg(e));
    }
  };

  const setFilter = (t: string) => {
    const qs = new URLSearchParams();
    if (t) qs.set('type', t);
    if (palletId) qs.set('pallet_id', palletId);
    navigate('/journal' + (qs.toString() ? `?${qs}` : ''), true);
  };

  return (
    <Page title="יומן תנועות" back="/">
      <div class="filters">
        <select class="input" value={type} onChange={(e) => setFilter(e.currentTarget.value)} aria-label="סוג תנועה">
          <option value="">כל הסוגים</option>
          {Object.entries(TYPE_LABEL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </select>
        {palletId && <button class="btn" onClick={() => navigate('/journal' + (type ? `?type=${type}` : ''), true)}>משטח #{palletId} ✕</button>}
      </div>
      {error && <ErrorBox message={error} onRetry={() => load()} />}
      {!items && !error && <Spinner />}
      {items && items.length === 0 && <p class="empty">אין תנועות.</p>}
      <ul class="journal">
        {items?.map((m) => (
          <li key={m.id} class={`jrow${m.undone ? ' jrow-undone' : ''}${m.is_undo ? ' jrow-undo' : ''}`}>
            <div class="jrow-main">
              <div class="jrow-title">
                {m.is_undo && <span class="badge badge-blocked">ביטול</span>} {TYPE_LABEL[m.type] ?? m.type}
                {m.undone && <span class="badge">בוטלה</span>}
                {m.flagged && <span class="badge badge-forklift">לבדיקה</span>}
              </div>
              <div class="jrow-desc">{describe(m)}</div>
              <div class="jrow-meta">{fmtTime(m.ts)} · {m.device ?? 'מערכת'}{m.note && !m.is_undo ? ` · ${m.note}` : ''}</div>
            </div>
            {m.undoable && <button class="btn" onClick={() => undo(m)}>בטל</button>}
          </li>
        ))}
      </ul>
      {next && <button class="btn btn-block" onClick={() => load(next)}>עוד</button>}
    </Page>
  );
}

// ---------- settings ----------
interface Device { id: number; name: string; created_at: string; last_seen: string | null; revoked: boolean; current: boolean }

export function SettingsScreen({ state }: { state: AppState }) {
  const devices = useLoad<{ items: Device[] }>(() => api('/devices'), []);
  const [brand, setBrand] = useState('');
  const [threshold, setThreshold] = useState<number | ''>(Number(state.settings.threshold ?? 3));
  const me = session.use();

  const addBrand = async (e: Event) => {
    e.preventDefault();
    try {
      await api('/brands', { name: brand });
      setBrand('');
      await refreshState();
      toast('המותג נוסף');
    } catch (err) {
      toastError(errMsg(err));
    }
  };
  const revoke = async (d: Device) => {
    if (!(await confirmDialog(d.current ? 'לנתק את המכשיר הזה? תצטרכו סיסמה כדי להתחבר שוב.' : `לנתק את "${d.name}"?`, 'נתק', 'ביטול'))) return;
    try {
      await api(`/devices/${d.id}/revoke`, {});
      if (d.current) session.set({ status: 'out' }); else void devices.reload();
    } catch (err) {
      toastError(errMsg(err));
    }
  };
  const saveThreshold = async () => {
    if (threshold === '') return;
    try {
      await api('/settings', { threshold });
      await refreshState();
      toast('נשמר');
    } catch (err) {
      toastError(errMsg(err));
    }
  };

  return (
    <Page title="הגדרות" back="/">
      <section class="card">
        <h2>מכשירים מחוברים</h2>
        {!devices.data && <Spinner />}
        <ul class="plain-list">
          {devices.data?.items.filter((d) => !d.revoked).map((d) => (
            <li key={d.id} class="row">
              <span class="pick-text"><b>{d.name}{d.current && ' (המכשיר הזה)'}</b><small>נראה לאחרונה: {d.last_seen ? fmtTime(d.last_seen) : '—'}</small></span>
              <button class="btn" onClick={() => revoke(d)}>נתק</button>
            </li>
          ))}
        </ul>
        <p class="muted small">מחובר כ: {me.device?.name}</p>
      </section>

      <section class="card">
        <h2>מותגים</h2>
        <ul class="plain-list">
          {state.brands.map((b) => <li key={b.id} class="row"><span dir="ltr">{b.name}</span><small class="muted">{b.default_weight_g}g · {b.default_diameter_mm}mm</small></li>)}
        </ul>
        <form class="search-form" onSubmit={addBrand}>
          <input class="input" dir="ltr" placeholder="מותג חדש" required maxLength={80} value={brand} onInput={(e) => setBrand(e.currentTarget.value)} />
          <button class="btn">הוסף</button>
        </form>
      </section>

      <section class="card">
        <h2>סף השלמה</h2>
        <p class="muted small">תא עם מספר סלילים קטן או שווה לסף ייכנס לרשימת ההשלמה (שלב 3).</p>
        <div class="search-form">
          <NumInput value={threshold} onChange={setThreshold} aria-label="סף" />
          <button class="btn" onClick={saveThreshold}>שמור</button>
        </div>
      </section>

      <section class="card">
        <h2>בשלבים הבאים</h2>
        <p class="muted small">צבעי תגיות · תזמון התראות · ייצוא לאקסל · הורדת גיבוי</p>
      </section>
    </Page>
  );
}
