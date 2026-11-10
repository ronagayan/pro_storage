import { useState } from 'preact/hooks';
import { type AppState, api, errMsg, navigate, refreshState, todayIso } from '../core';
import { Field, NumInput, Page, toast, toastError } from '../ui';

interface LineDraft { material: string; color: string; cartons: number | ''; spools: number | '' }
interface PalletDraft { doc: string; lines: LineDraft[] }

const emptyLine = (): LineDraft => ({ material: '', color: '', cartons: '', spools: '' });
const pad2 = (n: number) => String(n).padStart(2, '0');

/** Manual shipment (no PDF): type the pallets and their lines. The PDF intake arrives in stage 2. */
export function ShipmentScreen({ state }: { state: AppState }) {
  const [brandId, setBrandId] = useState(state.brands[0]?.id ?? 0);
  const [date, setDate] = useState(todayIso());
  const brand = state.brands.find((b) => b.id === brandId);
  const [weight, setWeight] = useState<number | ''>(brand?.default_weight_g ?? 1000);
  const [diameter, setDiameter] = useState<number | ''>(brand?.default_diameter_mm ?? 1.75);
  const [pallets, setPallets] = useState<PalletDraft[]>([{ doc: '01', lines: [emptyLine()] }]);
  const [busy, setBusy] = useState(false);

  const pickBrand = (id: number) => {
    setBrandId(id);
    const b = state.brands.find((x) => x.id === id);
    if (b) {
      setWeight(b.default_weight_g);
      setDiameter(b.default_diameter_mm);
    }
  };

  const update = (pi: number, fn: (p: PalletDraft) => PalletDraft) => setPallets(pallets.map((p, i) => (i === pi ? fn(p) : p)));
  const setLine = (pi: number, li: number, patch: Partial<LineDraft>) =>
    update(pi, (p) => ({ ...p, lines: p.lines.map((l, i) => (i === li ? { ...l, ...patch } : l)) }));

  const save = async () => {
    const payload = pallets.map((p) => ({
      doc_number: p.doc.trim(),
      lines: p.lines
        .filter((l) => l.material.trim() || l.color.trim() || l.cartons !== '')
        .map((l) => ({ material: l.material, color: l.color, cartons: l.cartons, spools_per_carton: l.spools })),
    }));
    for (const p of payload) {
      if (!p.doc_number) return toastError('לכל משטח צריך מספר.');
      if (p.lines.length === 0) return toastError(`במשטח ${p.doc_number} אין שורות.`);
      for (const l of p.lines) {
        if (!l.material.trim() || !l.color.trim() || !l.cartons || !l.spools_per_carton) {
          return toastError(`במשטח ${p.doc_number}: מלאו חומר, צבע, קרטונים וסלילים בקרטון בכל שורה.`);
        }
      }
    }
    setBusy(true);
    try {
      await api('/shipments', {
        brand_id: brandId, arrival_date: date, default_weight_g: weight, default_diameter_mm: diameter, pallets: payload,
      });
      await refreshState();
      toast(`נקלטו ${payload.length} משטחים. עכשיו סרקו תגית פנויה לכל אחד.`, { ms: 6000 });
      navigate('/', true);
    } catch (e) {
      toastError(errMsg(e));
      setBusy(false);
    }
  };

  return (
    <Page title="קליטת משלוח ידנית" back="/">
      <section class="card">
        <div class="grid-2">
          <Field label="מותג">
            <select class="input" value={brandId} onChange={(e) => pickBrand(Number(e.currentTarget.value))}>
              {state.brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </Field>
          <Field label="תאריך הגעה">
            <input class="input" type="date" value={date} onInput={(e) => setDate(e.currentTarget.value)} />
          </Field>
          <Field label="משקל סליל (גרם)"><NumInput value={weight} onChange={setWeight} min={1} /></Field>
          <Field label='קוטר (מ"מ)'><NumInput value={diameter} onChange={setDiameter} step="0.05" /></Field>
        </div>
        <p class="muted small">מותג חדש מוסיפים בהגדרות.</p>
      </section>

      {pallets.map((p, pi) => {
        const total = p.lines.reduce((s, l) => s + (Number(l.cartons) || 0), 0);
        return (
          <section class="card" key={pi}>
            <div class="ship-pallet-head">
              <Field label="משטח מס׳">
                <input class="input input-doc" dir="ltr" inputMode="numeric" maxLength={16} value={p.doc} onInput={(e) => update(pi, (x) => ({ ...x, doc: e.currentTarget.value }))} />
              </Field>
              <span class="muted">{total} קרטונים</span>
              {pallets.length > 1 && <button class="btn" onClick={() => setPallets(pallets.filter((_, i) => i !== pi))}>הסר משטח</button>}
            </div>
            {p.lines.map((l, li) => (
              <div class="ship-line" key={li}>
                <input class="input sl-mat" dir="ltr" placeholder="חומר · PLA PLUS" aria-label="חומר" value={l.material} onInput={(e) => setLine(pi, li, { material: e.currentTarget.value })} />
                <input class="input sl-col" dir="ltr" placeholder="צבע · SMURF BLUE" aria-label="צבע" value={l.color} onInput={(e) => setLine(pi, li, { color: e.currentTarget.value })} />
                <label class="mini sl-ctn"><span>קרטונים</span><NumInput value={l.cartons} onChange={(v) => setLine(pi, li, { cartons: v })} min={1} /></label>
                <label class="mini sl-spc"><span>סלילים בקרטון</span><NumInput value={l.spools} onChange={(v) => setLine(pi, li, { spools: v })} min={1} /></label>
                <button class="icon-btn ship-del" aria-label="הסר שורה" disabled={p.lines.length === 1} onClick={() => update(pi, (x) => ({ ...x, lines: x.lines.filter((_, i) => i !== li) }))}>✕</button>
              </div>
            ))}
            <button
              class="btn btn-block"
              onClick={() => update(pi, (x) => ({ ...x, lines: [...x.lines, { ...emptyLine(), spools: x.lines[x.lines.length - 1]?.spools ?? '' }] }))}
            >
              + שורה
            </button>
          </section>
        );
      })}

      <button
        class="btn btn-block"
        onClick={() => {
          const last = Number(pallets[pallets.length - 1].doc);
          setPallets([...pallets, { doc: Number.isFinite(last) ? pad2(last + 1) : '', lines: [emptyLine()] }]);
        }}
      >
        + משטח נוסף
      </button>
      <button class="btn btn-primary btn-block btn-big" disabled={busy || !brandId} onClick={save}>{busy ? 'שומר…' : 'שמור משלוח'}</button>
    </Page>
  );
}
