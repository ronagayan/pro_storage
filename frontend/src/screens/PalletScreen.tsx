import { useEffect, useState } from 'preact/hooks';
import {
  type AppState, type Line, type PalletDetail, type Product, type RemoveResult,
  api, errMsg, navigate, refreshState,
} from '../core';
import { AccessBadge, Dot, ErrorBox, Field, Link, NumInput, Page, Sheet, Spinner, TagChip, confirmDialog, toast, toastError, useLoad } from '../ui';
import { SlotPicker } from '../warehouse';

const PENDING_KEY = 'stock.pendingRedirect';

/** A carton waiting for "scan the target pallet's tag" (see TagScreen). */
export function takePendingRedirect(): { movementId: number; fromPalletId: number; label: string } | null {
  try {
    const raw = localStorage.getItem(PENDING_KEY);
    localStorage.removeItem(PENDING_KEY);
    if (!raw) return null;
    const v = JSON.parse(raw);
    return Date.now() - v.at < 120000 ? v : null;
  } catch {
    return null;
  }
}

export function PalletScreen({ id, state, place }: { id: number; state: AppState; place: boolean }) {
  const { data: pallet, error, reload } = useLoad<PalletDetail>(() => api(`/pallets/${id}`), [id]);
  const [picker, setPicker] = useState(place);
  const [busyLine, setBusyLine] = useState<number | null>(null);
  const [redirect, setRedirect] = useState<{ movementId: number; line: Line } | null>(null);
  const [adding, setAdding] = useState(false);
  const [editSpc, setEditSpc] = useState<Line | null>(null);

  // The slot picker and the map change the pallet through the shared state: keep the detail in sync.
  const summary = state.pallets.find((p) => p.id === id);
  useEffect(() => {
    if (pallet && summary && (summary.slot_id !== pallet.slot_id || summary.status !== pallet.status)) void reload();
  }, [summary?.slot_id, summary?.status]);

  if (error) return <Page title="משטח" back="/"><ErrorBox message={error} onRetry={reload} /></Page>;
  if (!pallet) return <Page title="משטח" back="/"><Spinner /></Page>;

  const archived = pallet.status === 'archived';
  const refresh = async () => {
    await Promise.all([reload(), refreshState()]);
  };

  const offerRelease = async () => {
    if (pallet.status !== 'active') return;
    if (!(await confirmDialog('המשטח התרוקן. לשחרר את התגית?', 'כן, שחרר', 'לא עכשיו'))) return;
    try {
      await api(`/pallets/${pallet.id}/release`, {});
      await refreshState();
      toast(`התגית ${pallet.tag?.label ?? ''} שוחררה והמקום התפנה`);
      navigate('/', true);
    } catch (e) {
      toastError(errMsg(e));
    }
  };

  const removeCarton = async (line: Line) => {
    if (busyLine !== null) return;
    setBusyLine(line.id);
    try {
      const r = await api<RemoveResult>(`/lines/${line.id}/remove-carton`, { dest: 'shelf' });
      await refresh();
      toast(r.cell ? `נוספו ${r.spools} לתא ${r.cell}` : `נוספו ${r.spools} למדף · ממתין לשיבוץ תא`, {
        action: { label: 'שנה יעד', run: () => setRedirect({ movementId: r.movement_id, line }) },
      });
      if (r.pallet_empty) await offerRelease();
    } catch (e) {
      toastError(errMsg(e));
    } finally {
      setBusyLine(null);
    }
  };

  const addCarton = async (line: Line) => {
    if (busyLine !== null) return;
    setBusyLine(line.id);
    try {
      await api(`/lines/${line.id}/add-carton`, {});
      await refresh();
      toast('נוסף קרטון למשטח');
    } catch (e) {
      toastError(errMsg(e));
    } finally {
      setBusyLine(null);
    }
  };

  const doRedirect = async (dest: 'wholesale' | 'pallet', toPalletId?: number) => {
    if (!redirect) return;
    try {
      const r = await api<RemoveResult>(`/movements/${redirect.movementId}/redirect`, { dest, to_pallet_id: toPalletId });
      setRedirect(null);
      await refresh();
      toast(dest === 'wholesale' ? 'הקרטון נרשם כסיטונאי' : `הקרטון עבר ל${r.to_pallet?.tag?.label ?? r.to_pallet?.name ?? 'משטח אחר'}`);
      if (r.pallet_empty) await offerRelease();
    } catch (e) {
      toastError(errMsg(e));
    }
  };

  const others = state.pallets.filter((p) => p.id !== pallet.id);

  return (
    <Page title="משטח" back="/">
      <section class="pallet-head">
        <TagChip tag={pallet.tag} size="xl" />
        <div class="pallet-head-text">
          <div class="pallet-tag-label">
            {pallet.tag ? pallet.tag.label : archived ? 'בארכיון' : 'ממתין לתגית'}
          </div>
          <div class="pallet-name">{pallet.name}</div>
          <div class="pallet-total"><b>{pallet.cartons_total}</b> קרטונים</div>
        </div>
      </section>

      {pallet.status === 'active' && (
        <section class="place-row">
          <div>
            <div class="place-name">{pallet.slot_name}</div>
            <AccessBadge access={pallet.access} />
          </div>
          <button class="btn" onClick={() => setPicker(true)}>העבר מקום</button>
        </section>
      )}
      {pallet.status === 'waiting_tag' && <p class="notice">כדי להפעיל את המשטח: סרקו תגית פנויה ובחרו אותו.</p>}
      {archived && <p class="notice">המשטח בארכיון (התגית שוחררה). אפשר לבטל את השחרור מהיומן.</p>}

      <ul class="lines">
        {pallet.lines.map((l) => (
          <li key={l.id} class={`line${l.cartons === 0 ? ' line-empty' : ''}`}>
            <div class="line-main">
              <Dot hex={l.display_hex} />
              <div class="line-text">
                <div class="line-name" dir="ltr">{l.material} <b>{l.color}</b></div>
                <div class="line-meta">
                  <button class="link-btn" disabled={archived} onClick={() => setEditSpc(l)}>{l.spools_per_carton} בקרטון</button>
                  <span>·</span>
                  <span>{l.cell ? <>תא <b dir="ltr">{l.cell}</b></> : 'אין תא'}</span>
                  <span>·</span>
                  <span>{l.shelf_count} במדף</span>
                </div>
              </div>
              <div class="line-count" aria-label={`${l.cartons} קרטונים`}>{l.cartons}</div>
            </div>
            {!archived && (
              <div class="line-actions">
                <button class="btn btn-primary btn-big" disabled={l.cartons === 0 || busyLine !== null} onClick={() => removeCarton(l)}>
                  <span dir="ltr">−1</span>&nbsp;קרטון
                </button>
                <button class="btn btn-big btn-plus" disabled={busyLine !== null} onClick={() => addCarton(l)} aria-label="החזר קרטון למשטח">
                  <span dir="ltr">+1</span>
                </button>
              </div>
            )}
          </li>
        ))}
      </ul>
      {pallet.lines.length === 0 && <p class="empty">אין מוצרים במשטח.</p>}

      {!archived && <button class="btn btn-block" onClick={() => setAdding(true)}>+ הוסף מוצר למשטח</button>}
      {pallet.status === 'active' && pallet.cartons_total === 0 && (
        <button class="btn btn-block" onClick={offerRelease}>שחרר את התגית</button>
      )}
      <p class="center"><Link href={`/journal?pallet_id=${pallet.id}`}>יומן המשטח</Link></p>

      {picker && summary && summary.status === 'active' && <SlotPicker state={state} pallet={summary} onClose={() => { setPicker(false); if (place) navigate(`/pallet/${id}`, true); }} />}

      {redirect && (
        <Sheet title="שנה יעד לקרטון" onClose={() => setRedirect(null)}>
          <p class="muted" dir="ltr" style={{ textAlign: 'right' }}>{redirect.line.material} {redirect.line.color}</p>
          <button class="btn btn-block btn-big" onClick={() => doRedirect('wholesale')}>סיטונאי (יוצא מהמלאי)</button>
          <h3>משטח אחר</h3>
          {others.length === 0 && <p class="muted">אין משטחים אחרים.</p>}
          <ul class="pick-list">
            {others.map((p) => (
              <li key={p.id}>
                <button class="pick-row" onClick={() => doRedirect('pallet', p.id)}>
                  <TagChip tag={p.tag} size="md" />
                  <span class="pick-text"><b>{p.tag?.label ?? 'ממתין לתגית'}</b><small>{p.name}</small></span>
                </button>
              </li>
            ))}
          </ul>
          <button
            class="btn btn-block"
            onClick={() => {
              localStorage.setItem(PENDING_KEY, JSON.stringify({ movementId: redirect.movementId, fromPalletId: pallet.id, label: `${redirect.line.material} ${redirect.line.color}`, at: Date.now() }));
              setRedirect(null);
              toast('סרקו עכשיו את התגית של משטח היעד (תוך 2 דקות)', { ms: 8000 });
            }}
          >
            או: סרוק את התגית של משטח היעד
          </button>
        </Sheet>
      )}

      {adding && <AddLineSheet pallet={pallet} onClose={() => setAdding(false)} onDone={async () => { setAdding(false); await refresh(); }} />}

      {editSpc && (
        <SpcSheet line={editSpc} onClose={() => setEditSpc(null)} onDone={async () => { setEditSpc(null); await reload(); }} />
      )}
    </Page>
  );
}

function SpcSheet({ line, onClose, onDone }: { line: Line; onClose: () => void; onDone: () => void }) {
  const [v, setV] = useState<number | ''>(line.spools_per_carton);
  const save = async () => {
    if (v === '' || v < 1) return;
    try {
      await api(`/lines/${line.id}/spools`, { spools_per_carton: v });
      onDone();
    } catch (e) {
      toastError(errMsg(e));
    }
  };
  return (
    <Sheet title="סלילים בקרטון" onClose={onClose}>
      <p class="muted" dir="ltr" style={{ textAlign: 'right' }}>{line.material} {line.color}</p>
      <Field label="כמה סלילים בכל קרטון?"><NumInput value={v} onChange={setV} min={1} /></Field>
      <button class="btn btn-primary btn-block btn-big" onClick={save}>שמור</button>
    </Sheet>
  );
}

function AddLineSheet({ pallet, onClose, onDone }: { pallet: PalletDetail; onClose: () => void; onDone: () => void }) {
  const [q, setQ] = useState('');
  const [results, setResults] = useState<Product[]>([]);
  const [product, setProduct] = useState<Product | null>(null);
  const [isNew, setIsNew] = useState(false);
  const [material, setMaterial] = useState('');
  const [color, setColor] = useState('');
  const [cartons, setCartons] = useState<number | ''>(1);
  const [spc, setSpc] = useState<number | ''>(pallet.lines[0]?.spools_per_carton ?? 8);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const t = setTimeout(() => {
      api<{ items: Product[] }>(`/products?brand_id=${pallet.brand_id}&q=${encodeURIComponent(q)}`)
        .then((r) => setResults(r.items))
        .catch(() => setResults([]));
    }, 200);
    return () => clearTimeout(t);
  }, [q]);

  const save = async () => {
    if (cartons === '' || cartons < 1 || spc === '' || spc < 1) return toastError('מלאו כמות קרטונים וסלילים בקרטון.');
    if (isNew && (!material.trim() || !color.trim())) return toastError('מלאו חומר וצבע.');
    setBusy(true);
    try {
      await api(`/pallets/${pallet.id}/lines`, isNew
        ? { material, color, cartons, spools_per_carton: spc }
        : { product_id: product!.id, cartons, spools_per_carton: spc });
      toast('המוצר נוסף למשטח');
      onDone();
    } catch (e) {
      toastError(errMsg(e));
      setBusy(false);
    }
  };

  const chosen = product !== null || isNew;
  return (
    <Sheet title="הוסף מוצר למשטח" onClose={onClose} full>
      {!chosen && (
        <>
          <input class="input" type="search" placeholder={`חיפוש במוצרי ${pallet.brand}…`} value={q} onInput={(e) => setQ(e.currentTarget.value)} dir="auto" />
          <ul class="pick-list">
            {results.map((p) => (
              <li key={p.id}>
                <button class="pick-row" onClick={() => setProduct(p)}>
                  <Dot hex={p.display_hex} />
                  <span class="pick-text" dir="ltr"><b>{p.material} {p.color}</b><small>{p.weight_g}g · {p.diameter_mm}mm</small></span>
                </button>
              </li>
            ))}
          </ul>
          <button class="btn btn-block" onClick={() => setIsNew(true)}>+ מוצר חדש (חומר וצבע)</button>
        </>
      )}
      {chosen && (
        <>
          {product && <p class="chosen" dir="ltr"><Dot hex={product.display_hex} /> {product.material} <b>{product.color}</b></p>}
          {isNew && (
            <div class="grid-2">
              <Field label="חומר"><input class="input" dir="ltr" placeholder="PLA PLUS" value={material} onInput={(e) => setMaterial(e.currentTarget.value)} /></Field>
              <Field label="צבע"><input class="input" dir="ltr" placeholder="SMURF BLUE" value={color} onInput={(e) => setColor(e.currentTarget.value)} /></Field>
            </div>
          )}
          <div class="grid-2">
            <Field label="קרטונים"><NumInput value={cartons} onChange={setCartons} min={1} /></Field>
            <Field label="סלילים בקרטון"><NumInput value={spc} onChange={setSpc} min={1} /></Field>
          </div>
          <button class="btn btn-primary btn-block btn-big" disabled={busy} onClick={save}>הוסף</button>
          <button class="btn btn-block" onClick={() => { setProduct(null); setIsNew(false); }}>בחר מוצר אחר</button>
        </>
      )}
    </Sheet>
  );
}
