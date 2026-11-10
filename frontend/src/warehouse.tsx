import { useState } from 'preact/hooks';
import { type AppState, type Pallet, ApiError, POS_NAME, RECEIVING, api, errMsg, isBlockedSlot, refreshState } from './core';
import { Sheet, TagChip, confirmDialog, toast, toastError } from './ui';

/**
 * Place / move a pallet. Asks before swapping with the pallet standing in the target slot.
 * Every move is a journal movement, so the success toast offers an undo.
 */
export async function movePallet(pallet: Pallet, slotId: string | null): Promise<boolean> {
  if (pallet.slot_id === slotId) return false;
  const send = (swap: boolean) =>
    api<{ movement_id: number | null; swapped_pallet_id: number | null }>(`/pallets/${pallet.id}/move`, { slot_id: slotId, swap });
  try {
    let res;
    try {
      res = await send(false);
    } catch (e) {
      if (!(e instanceof ApiError) || e.code !== 'slot_occupied') throw e;
      if (!(await confirmDialog(e.message, 'להחליף', 'ביטול'))) return false;
      res = await send(true);
    }
    const state = await refreshState();
    const name = slotId ? state.slots.find((s) => s.id === slotId)?.name ?? slotId : RECEIVING;
    const mid = res.movement_id;
    toast(`${pallet.tag?.label ?? 'המשטח'} ← ${name}`, {
      action: mid
        ? {
            label: 'בטל',
            run: async () => {
              try {
                await api(`/movements/${mid}/undo`, {});
                await refreshState();
                toast('ההעברה בוטלה');
              } catch (err) {
                toastError(errMsg(err));
              }
            },
          }
        : undefined,
    });
    return true;
  } catch (e) {
    toastError(errMsg(e));
    return false;
  }
}

/** One segment as seen standing in the aisle facing it: overhead rack on top, back row, front row. */
export function SegmentSketch(props: {
  state: AppState;
  segmentId: number;
  currentSlot?: string | null;
  onPick: (slotId: string) => void;
}) {
  const { state, segmentId } = props;
  const bySlot = new Map(state.pallets.filter((p) => p.slot_id).map((p) => [p.slot_id as string, p]));
  const occupied = new Set(bySlot.keys());
  const seg = state.segments.find((s) => s.id === segmentId)!;
  const cell = (pos: string, level: 'B' | 'T') => {
    const id = `${segmentId}-${level}-${pos}`;
    const p = bySlot.get(id);
    const here = props.currentSlot === id;
    const blocked = isBlockedSlot(id, occupied);
    return (
      <button
        key={id}
        class={`sk-slot${level === 'T' ? ' sk-top' : ''}${p ? ' sk-occupied' : ''}${here ? ' sk-here' : ''}${blocked ? ' sk-blocked' : ''}`}
        disabled={here}
        onClick={() => props.onPick(id)}
      >
        <span class="sk-pos">{POS_NAME[pos]}</span>
        {here ? <span class="sk-state">כאן עכשיו</span> : p ? <TagChip tag={p.tag} size="md" showLabel /> : <span class="sk-state sk-free">פנוי</span>}
        {blocked && !here && <span class="sk-note">חסום מלפנים</span>}
      </button>
    );
  };
  return (
    <div class="sketch" dir="ltr">
      <div class="sk-caption">עליון · מלגזה</div>
      <div class={`sk-row sk-row-${seg.is_corner ? 3 : 2}`}>{(seg.is_corner ? ['L', 'M', 'R'] : ['L', 'R']).map((p) => cell(p, 'T'))}</div>
      <div class="sk-caption">תחתון · אחורי (צמוד לקיר)</div>
      <div class="sk-row sk-row-2">{['BL', 'BR'].map((p) => cell(p, 'B'))}</div>
      <div class="sk-caption">תחתון · קדמי (פונה למעבר)</div>
      <div class="sk-row sk-row-2">{['FL', 'FR'].map((p) => cell(p, 'B'))}</div>
      <div class="sk-aisle">▲ אתם עומדים כאן, במעבר</div>
    </div>
  );
}

/** "איפה הוא עומד?" — segment chips 1–7 (+ free count) and קליטה, then the segment sketch. */
export function SlotPicker(props: { state: AppState; pallet: Pallet; onClose: () => void; title?: string }) {
  const { state, pallet } = props;
  const [segment, setSegment] = useState<number | null>(pallet.slot_id ? Number(pallet.slot_id.split('-')[0]) : null);
  const [busy, setBusy] = useState(false);
  const occupied = new Set(state.pallets.filter((p) => p.slot_id).map((p) => p.slot_id as string));
  const freeIn = (segId: number) => state.slots.filter((s) => s.segment_id === segId && !occupied.has(s.id)).length;

  const pick = async (slotId: string | null) => {
    if (busy) return;
    if (slotId === pallet.slot_id) return props.onClose();
    setBusy(true);
    const ok = await movePallet(pallet, slotId);
    setBusy(false);
    if (ok) props.onClose();
  };

  return (
    <Sheet title={props.title ?? 'איפה הוא עומד?'} onClose={props.onClose} full>
      <div class="picker-pallet">
        <TagChip tag={pallet.tag} size="md" showLabel />
        <span class="muted">{pallet.name}</span>
      </div>
      <div class="seg-chips" role="tablist" aria-label="מקטע">
        {state.segments.map((s) => (
          <button key={s.id} role="tab" aria-selected={segment === s.id} class={`seg-chip${segment === s.id ? ' on' : ''}`} onClick={() => setSegment(s.id)}>
            <b>{s.id}</b>
            <small>{freeIn(s.id)} פנויים</small>
          </button>
        ))}
        <button class={`seg-chip seg-chip-rcv${pallet.slot_id === null ? ' here' : ''}`} disabled={busy} onClick={() => pick(null)}>
          <b>{RECEIVING}</b>
          <small>{pallet.slot_id === null ? 'כאן עכשיו' : 'ליד הכניסה'}</small>
        </button>
      </div>
      {segment === null ? (
        <p class="muted center">בחרו מקטע, או השאירו בקליטה.</p>
      ) : (
        <SegmentSketch state={state} segmentId={segment} currentSlot={pallet.slot_id} onPick={pick} />
      )}
    </Sheet>
  );
}
