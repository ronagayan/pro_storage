import { useState } from 'preact/hooks';
import { type AppState, type Product, api, errMsg, navigate, refreshState, todayIso, upload } from '../core';
import { Dot, Field, Link, NumInput, Page, toast, toastError } from '../ui';
import { spoolsPerCarton } from '../intake/parse';
import { type ReadProgress, readPackingList } from '../intake/pdf';

interface Row { id: number; material: string; color: string; spools: number | ''; cartons: number | ''; weightG: number | ''; diameter: number | ''; more: boolean }
interface PalletDraft { id: number; doc: string; label: string; page: number; ocr: boolean; totalSpools: number | null; totalCartons: number | null; rows: Row[]; skip: boolean }

type Suggestion =
  | { kind: 'product'; score: number; product: Product }
  | { kind: 'woo'; score: number; woo_product_id: number; woo_variation_id: number; name: string; stock_status: string | null };
interface MatchResult { auto: Product | null; via: 'alias' | 'exact' | null; suggestions: Suggestion[] }
type Decision =
  | { type: 'product'; product: Product }
  | { type: 'woo'; woo_product_id: number; woo_variation_id: number; name: string }
  | { type: 'new' }
  | { type: 'not_on_site' };
interface MatchItem { key: string; material: string; color: string; weightG: number; diameter: number; cartons: number; pallets: string[]; result: MatchResult; decision: Decision | null }

let seq = 1;
const norm = (s: string) => s.trim().replace(/\s+/g, ' ').toUpperCase();

/** Shipment intake from the supplier's packing-list PDF: upload → review → match → save. */
export function IntakeScreen({ state }: { state: AppState }) {
  const [step, setStep] = useState<'upload' | 'review' | 'match'>('upload');
  const [brandId, setBrandId] = useState(state.brands[0]?.id ?? 0);
  const brand = state.brands.find((b) => b.id === brandId);
  const [date, setDate] = useState(todayIso());
  const [weight, setWeight] = useState<number | ''>(brand?.default_weight_g ?? 1000);
  const [diameter, setDiameter] = useState<number | ''>(brand?.default_diameter_mm ?? 1.75);
  const [file, setFile] = useState<File | null>(null);
  const [progress, setProgress] = useState<ReadProgress | null>(null);
  const [pallets, setPallets] = useState<PalletDraft[]>([]);
  const [emptyPages, setEmptyPages] = useState<number[]>([]);
  const [items, setItems] = useState<MatchItem[]>([]);
  const [busy, setBusy] = useState(false);

  const pickBrand = (id: number) => {
    setBrandId(id);
    const b = state.brands.find((x) => x.id === id);
    if (b) {
      setWeight(b.default_weight_g);
      setDiameter(b.default_diameter_mm);
    }
  };

  // ---------- step 1: read the PDF ----------
  const read = async () => {
    if (!file) return toastError('בחרו קובץ PDF.');
    if (weight === '' || diameter === '') return toastError('מלאו משקל וקוטר ברירת מחדל.');
    setBusy(true);
    try {
      const res = await readPackingList(file, setProgress);
      if (res.pallets.length === 0) {
        toastError('לא נמצאו טבלאות משטח בקובץ. אפשר לקלוט את המשלוח ידנית.');
        return;
      }
      setPallets(res.pallets.map((p) => ({
        id: seq++, doc: p.docNumber, label: p.label, page: p.page, ocr: p.source === 'ocr',
        totalSpools: p.totalSpools, totalCartons: p.totalCartons, skip: false,
        rows: p.lines.map((l) => ({ id: seq++, material: l.material, color: l.color, spools: l.spools ?? '', cartons: l.cartons ?? '', weightG: l.weightG ?? '', diameter: '', more: l.weightG !== null })),
      })));
      setEmptyPages(res.emptyPages);
      setStep('review');
      window.scrollTo(0, 0);
    } catch (e) {
      toastError('קריאת ה-PDF נכשלה: ' + errMsg(e));
    } finally {
      setBusy(false);
      setProgress(null);
    }
  };

  // ---------- step 2: review ----------
  const updPallet = (id: number, fn: (p: PalletDraft) => PalletDraft) => setPallets((ps) => ps.map((p) => (p.id === id ? fn(p) : p)));
  const updRow = (pid: number, rid: number, patch: Partial<Row>) =>
    updPallet(pid, (p) => ({ ...p, rows: p.rows.map((r) => (r.id === rid ? { ...r, ...patch } : r)) }));

  const used = pallets.filter((p) => !p.skip);
  const rowProblem = (r: Row): string | null => {
    if (!r.material.trim() || !r.color.trim()) return 'חסר חומר או צבע';
    if (!r.spools || !r.cartons) return 'חסרה כמות';
    if (spoolsPerCarton(r.spools, r.cartons) === null) return `${r.spools} סלילים לא מתחלקים ב-${r.cartons} קרטונים`;
    return null;
  };
  const sums = (p: PalletDraft) => ({
    spools: p.rows.reduce((a, r) => a + (Number(r.spools) || 0), 0),
    cartons: p.rows.reduce((a, r) => a + (Number(r.cartons) || 0), 0),
  });
  const totalsOk = (p: PalletDraft) => {
    const s = sums(p);
    return p.totalSpools === null || (s.spools === p.totalSpools && s.cartons === p.totalCartons);
  };
  const problems = used.reduce((n, p) => n + p.rows.filter((r) => rowProblem(r)).length, 0);
  const mismatches = used.filter((p) => !totalsOk(p)).length;

  const toMatching = async () => {
    if (used.length === 0) return toastError('לא נשארו משטחים לקליטה.');
    const docs = used.map((p) => p.doc.trim());
    if (docs.some((d) => !d)) return toastError('לכל משטח צריך מספר.');
    if (new Set(docs).size !== docs.length) return toastError('יש שני משטחים עם אותו מספר.');
    if (used.some((p) => p.rows.length === 0)) return toastError('יש משטח בלי שורות. הסירו אותו או דלגו עליו.');
    if (problems > 0) return toastError(`יש ${problems} שורות לתיקון (מסומנות באדום).`);
    setBusy(true);
    try {
      // One decision per distinct product text, even when it appears on several pallets.
      const map = new Map<string, MatchItem>();
      for (const p of used) {
        for (const r of p.rows) {
          const w = r.weightG === '' ? Number(weight) : r.weightG;
          const d = r.diameter === '' ? Number(diameter) : r.diameter;
          const key = `${norm(r.material)}|${norm(r.color)}|${w}|${d}`;
          const it = map.get(key) ?? { key, material: norm(r.material), color: norm(r.color), weightG: w, diameter: d, cartons: 0, pallets: [], result: { auto: null, via: null, suggestions: [] }, decision: null };
          it.cartons += Number(r.cartons);
          if (!it.pallets.includes(p.doc)) it.pallets.push(p.doc);
          map.set(key, it);
        }
      }
      const list = [...map.values()];
      const res = await api<{ items: MatchResult[] }>('/match', {
        brand_id: brandId,
        rows: list.map((i) => ({ material: i.material, color: i.color, weight_g: i.weightG, diameter_mm: i.diameter })),
      });
      // Keep earlier decisions when coming back from a review fix.
      const previous = new Map(items.map((i) => [i.key, i.decision]));
      setItems(list.map((i, idx) => {
        const result = res.items[idx];
        return { ...i, result, decision: result.auto ? { type: 'product', product: result.auto } : previous.get(i.key) ?? null };
      }));
      setStep('match');
      window.scrollTo(0, 0);
    } catch (e) {
      toastError(errMsg(e));
    } finally {
      setBusy(false);
    }
  };

  // ---------- step 3: matching + save ----------
  const decide = (key: string, decision: Decision | null) => setItems((list) => list.map((i) => (i.key === key ? { ...i, decision } : i)));
  const undecided = items.filter((i) => !i.decision);
  const autoCount = items.filter((i) => i.result.auto && i.decision?.type === 'product' && i.decision.product.id === i.result.auto.id).length;

  const save = async () => {
    if (undecided.length > 0) return toastError(`נשארו ${undecided.length} מוצרים בלי החלטה.`);
    setBusy(true);
    try {
      const byKey = new Map(items.map((i) => [i.key, i]));
      const payload = used.map((p) => ({
        doc_number: p.doc.trim(),
        lines: p.rows.map((r) => {
          const w = r.weightG === '' ? Number(weight) : r.weightG;
          const d = r.diameter === '' ? Number(diameter) : r.diameter;
          const dec = byKey.get(`${norm(r.material)}|${norm(r.color)}|${w}|${d}`)!.decision!;
          return {
            material: norm(r.material), color: norm(r.color), cartons: r.cartons,
            spools_per_carton: spoolsPerCarton(Number(r.spools), Number(r.cartons)),
            weight_g: w, diameter_mm: d,
            alias_text: `${norm(r.material)} ${norm(r.color)}`,
            ...(dec.type === 'product' ? { product_id: dec.product.id }
              : dec.type === 'woo' ? { woo_product_id: dec.woo_product_id, woo_variation_id: dec.woo_variation_id }
              : dec.type === 'not_on_site' ? { not_on_site: true } : {}),
          };
        }),
      }));
      const res = await api<{ shipment_id: number }>('/shipments', {
        source: 'pdf', brand_id: brandId, arrival_date: date, default_weight_g: weight, default_diameter_mm: diameter, pallets: payload,
      });
      let pdfSaved = true;
      if (file) {
        const form = new FormData();
        form.append('pdf', file);
        try { await upload(`/shipments/${res.shipment_id}/pdf`, form); } catch { pdfSaved = false; }
      }
      await refreshState();
      toast(`נקלטו ${payload.length} משטחים. עכשיו סרקו תגית פנויה לכל אחד.` + (pdfSaved ? '' : ' (קובץ ה-PDF לא נשמר בשרת)'), { ms: 7000 });
      navigate('/', true);
    } catch (e) {
      toastError(errMsg(e));
      setBusy(false);
    }
  };

  // ---------- render ----------
  if (step === 'upload') {
    return (
      <Page title="קליטת משלוח מ-PDF" back="/">
        <Steps at={1} />
        <section class="card">
          <div class="grid-2">
            <Field label="מותג">
              <select class="input" value={brandId} onChange={(e) => pickBrand(Number(e.currentTarget.value))}>
                {state.brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
            </Field>
            <Field label="תאריך הגעה"><input class="input" type="date" value={date} onInput={(e) => setDate(e.currentTarget.value)} /></Field>
            <Field label="משקל סליל (גרם)"><NumInput value={weight} onChange={setWeight} min={1} /></Field>
            <Field label='קוטר (מ"מ)'><NumInput value={diameter} onChange={setDiameter} step="0.05" /></Field>
          </div>
          <p class="muted small">מותג חדש מוסיפים ב<Link href="/settings">הגדרות</Link>. משקל וקוטר אפשר לשנות לכל שורה בשלב הבא.</p>
        </section>
        <section class="card">
          <Field label="רשימת האריזה (PDF)" hint="עמוד אחד = משטח אחד. הקובץ נקרא במכשיר; עמוד סרוק ייקרא ב-OCR.">
            <input class="input input-file" type="file" accept="application/pdf,.pdf" onChange={(e) => setFile(e.currentTarget.files?.[0] ?? null)} />
          </Field>
          {progress && (
            <p class="notice" role="status">
              קורא עמוד {progress.page} מתוך {progress.pages}{progress.ocr && ' · OCR (לוקח יותר זמן)'}
            </p>
          )}
          <button class="btn btn-primary btn-block btn-big" disabled={busy || !file || !brandId} onClick={read}>{busy ? 'קורא…' : 'קרא את הקובץ'}</button>
        </section>
        <p class="center"><Link href="/shipment/new">אין PDF? קליטה ידנית</Link></p>
      </Page>
    );
  }

  if (step === 'review') {
    return (
      <Page title="בדיקת המשלוח" back="/">
        <Steps at={2} />
        <p class="review-summary">
          <b>{used.length}</b> משטחים · <b>{used.reduce((a, p) => a + sums(p).cartons, 0)}</b> קרטונים
          {mismatches > 0 && <span class="badge badge-blocked">{mismatches} לא תואמים לסה״כ</span>}
          {problems > 0 && <span class="badge badge-blocked">{problems} שורות לתיקון</span>}
        </p>
        {emptyPages.length > 0 && <p class="notice">בעמודים {emptyPages.join(', ')} לא נמצאה טבלה — הם לא נקלטו.</p>}

        {pallets.map((p) => {
          const s = sums(p);
          const ok = totalsOk(p);
          return (
            <section class={`card${p.skip ? ' card-skipped' : ''}`} key={p.id}>
              <div class="ship-pallet-head">
                <Field label="משטח מס׳">
                  <input class="input input-doc" dir="ltr" maxLength={16} value={p.doc} disabled={p.skip} onInput={(e) => updPallet(p.id, (x) => ({ ...x, doc: e.currentTarget.value }))} />
                </Field>
                <span class="muted small">עמוד {p.page} · <span dir="ltr">{p.label}</span>{p.ocr && <> · <span class="badge badge-forklift">OCR — בדקו היטב</span></>}</span>
                <label class="skip-toggle"><input type="checkbox" checked={p.skip} onChange={(e) => updPallet(p.id, (x) => ({ ...x, skip: e.currentTarget.checked }))} /> דלג</label>
              </div>
              {!p.skip && (
                <>
                  <div class={`totals ${ok ? 'totals-ok' : 'totals-bad'}`} role="status">
                    {p.totalSpools === null
                      ? <>לא נמצאה שורת סה״כ במסמך · בשורות: {s.spools} סלילים, {s.cartons} קרטונים</>
                      : ok
                        ? <>✓ תואם לסה״כ במסמך: {s.spools} סלילים · {s.cartons} קרטונים</>
                        : <>✕ לא תואם · בשורות: {s.spools} / {s.cartons} · במסמך: {p.totalSpools} / {p.totalCartons} (סלילים / קרטונים)</>}
                  </div>
                  {p.rows.map((r) => {
                    const problem = rowProblem(r);
                    const spc = r.spools && r.cartons ? spoolsPerCarton(r.spools, r.cartons) : null;
                    return (
                      <div class={`rv-row${problem ? ' rv-bad' : ''}`} key={r.id}>
                        <input class="input rv-mat" dir="ltr" aria-label="חומר" value={r.material} onInput={(e) => updRow(p.id, r.id, { material: e.currentTarget.value })} />
                        <input class="input rv-col" dir="ltr" aria-label="צבע" value={r.color} onInput={(e) => updRow(p.id, r.id, { color: e.currentTarget.value })} />
                        <label class="mini rv-sp"><span>סלילים</span><NumInput value={r.spools} onChange={(v) => updRow(p.id, r.id, { spools: v })} min={1} /></label>
                        <label class="mini rv-ct"><span>קרטונים</span><NumInput value={r.cartons} onChange={(v) => updRow(p.id, r.id, { cartons: v })} min={1} /></label>
                        <div class="rv-info">
                          {problem ? <span class="rv-problem">{problem}</span> : <span>{spc} בקרטון</span>}
                          <button class="link-btn" onClick={() => updRow(p.id, r.id, { more: !r.more })}>{r.more ? 'פחות' : 'משקל / קוטר'}</button>
                          <button class="link-btn rv-del" onClick={() => updPallet(p.id, (x) => ({ ...x, rows: x.rows.filter((y) => y.id !== r.id) }))}>הסר</button>
                        </div>
                        {r.more && (
                          <div class="rv-more">
                            <label class="mini"><span>משקל (גרם) — ריק = {weight}</span><NumInput value={r.weightG} onChange={(v) => updRow(p.id, r.id, { weightG: v })} min={1} /></label>
                            <label class="mini"><span>קוטר (מ"מ) — ריק = {diameter}</span><NumInput value={r.diameter} onChange={(v) => updRow(p.id, r.id, { diameter: v })} step="0.05" /></label>
                          </div>
                        )}
                      </div>
                    );
                  })}
                  <button class="btn btn-block" onClick={() => updPallet(p.id, (x) => ({ ...x, rows: [...x.rows, { id: seq++, material: '', color: '', spools: '', cartons: '', weightG: '', diameter: '', more: false }] }))}>+ שורה</button>
                </>
              )}
            </section>
          );
        })}
        <div class="sticky-actions">
          <button class="btn" onClick={() => setStep('upload')}>חזרה</button>
          <button class="btn btn-primary btn-big" disabled={busy} onClick={toMatching}>{busy ? 'מתאים…' : 'המשך להתאמת מוצרים'}</button>
        </div>
      </Page>
    );
  }

  return (
    <Page title="התאמת מוצרים" back="/">
      <Steps at={3} />
      <p class="review-summary">
        <b>{items.length}</b> מוצרים · <span class="badge badge-ok">{autoCount} הותאמו אוטומטית</span>
        {undecided.length > 0 && <span class="badge badge-forklift">{undecided.length} להחלטה</span>}
      </p>
      {undecided.length > 1 && (
        <button class="btn btn-block" onClick={() => setItems((list) => list.map((i) => (i.decision ? i : { ...i, decision: { type: 'new' } })))}>
          כל ה-{undecided.length} שנשארו ← מוצר חדש
        </button>
      )}

      {items.filter((i) => !i.result.auto).map((i) => (
        <section class={`card match${i.decision ? ' match-done' : ''}`} key={i.key}>
          <div class="match-head">
            <div class="line-name" dir="ltr">{i.material} <b>{i.color}</b></div>
            <div class="line-meta"><span>{i.cartons} קרטונים</span><span>·</span><span>משטח {i.pallets.join(', ')}</span><span>·</span><span dir="ltr">{i.weightG}g · {i.diameter}mm</span></div>
          </div>
          <div class="choices" role="radiogroup" aria-label={`${i.material} ${i.color}`}>
            {i.result.suggestions.map((s, idx) => {
              const on = s.kind === 'product'
                ? i.decision?.type === 'product' && i.decision.product.id === s.product.id
                : i.decision?.type === 'woo' && i.decision.woo_product_id === s.woo_product_id && i.decision.woo_variation_id === s.woo_variation_id;
              return (
                <button key={idx} role="radio" aria-checked={on} class={`choice${on ? ' on' : ''}`}
                  onClick={() => decide(i.key, s.kind === 'product' ? { type: 'product', product: s.product } : { type: 'woo', woo_product_id: s.woo_product_id, woo_variation_id: s.woo_variation_id, name: s.name })}>
                  {s.kind === 'product' ? <Dot hex={s.product.display_hex} /> : <span class="badge badge-receiving">אתר</span>}
                  <span class="pick-text" dir="ltr">
                    <b>{s.kind === 'product' ? `${s.product.material} ${s.product.color}` : s.name}</b>
                    <small>{s.kind === 'product' ? `${s.product.weight_g}g · ${s.product.diameter_mm}mm${s.product.cell ? ' · ' + s.product.cell : ''}` : s.stock_status ?? ''}</small>
                  </span>
                  <span class="score">{Math.round(s.score * 100)}%</span>
                </button>
              );
            })}
            <button role="radio" aria-checked={i.decision?.type === 'new'} class={`choice${i.decision?.type === 'new' ? ' on' : ''}`} onClick={() => decide(i.key, { type: 'new' })}>
              <span class="pick-text"><b>מוצר חדש</b><small>ייווצר בשם שבמסמך; קישור לאתר בשלב הסנכרון</small></span>
            </button>
            <button role="radio" aria-checked={i.decision?.type === 'not_on_site'} class={`choice${i.decision?.type === 'not_on_site' ? ' on' : ''}`} onClick={() => decide(i.key, { type: 'not_on_site' })}>
              <span class="pick-text"><b>לא באתר</b><small>מוצר חדש שלא נמכר בחנות</small></span>
            </button>
          </div>
        </section>
      ))}

      {autoCount > 0 && (
        <details class="card">
          <summary>הותאמו אוטומטית ({autoCount})</summary>
          <ul class="plain-list">
            {items.filter((i) => i.result.auto).map((i) => (
              <li class="row" key={i.key}>
                <span class="pick-text" dir="ltr"><b>{i.material} {i.color}</b><small>→ {i.result.auto!.material} {i.result.auto!.color}{i.result.via === 'alias' ? ' (alias)' : ''}</small></span>
                <span class="muted small">{i.cartons} קרטונים</span>
              </li>
            ))}
          </ul>
        </details>
      )}

      <div class="sticky-actions">
        <button class="btn" onClick={() => setStep('review')}>חזרה</button>
        <button class="btn btn-primary btn-big" disabled={busy || undecided.length > 0} onClick={save}>{busy ? 'שומר…' : `שמור ${used.length} משטחים`}</button>
      </div>
    </Page>
  );
}

function Steps({ at }: { at: number }) {
  return (
    <ol class="steps" aria-label="שלבים">
      {['קובץ', 'בדיקה', 'התאמה'].map((s, i) => (
        <li key={s} class={i + 1 === at ? 'on' : i + 1 < at ? 'done' : ''} aria-current={i + 1 === at ? 'step' : undefined}>{i + 1}. {s}</li>
      ))}
    </ol>
  );
}
