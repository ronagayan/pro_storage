import { useRef, useState } from 'preact/hooks';
import { type AppState, type Pallet, RECEIVING, isBlockedSlot, navigate } from '../core';
import { Link, Page, Sheet, TagChip, AccessBadge } from '../ui';
import { SegmentSketch, movePallet } from '../warehouse';

const RCV = 'RECEIVING';

/** Which way the aisle-side observer faces, from the segment's place in the ∩. */
function facing(col: number, row: number): 'north' | 'east' | 'west' {
  if (row === 0) return 'north';
  return col === 0 ? 'west' : 'east';
}

/**
 * Slot order on the drawing (the map is physical, so it is laid out LTR; entrance at the bottom).
 * north: wall on top      rows: overhead / back / front, columns: left | right
 * east:  wall on the right  columns: front | back | overhead, rows: left (top) / right (bottom)
 * west:  wall on the left   columns: overhead | back | front, rows: right (top) / left (bottom)
 */
function layout(dir: 'north' | 'east' | 'west', corner: boolean): { cls: string; cells: [string, 'B' | 'T'][] } {
  if (dir === 'north') {
    const top: [string, 'B' | 'T'][] = (corner ? ['L', 'M', 'R'] : ['L', 'R']).map((p) => [p, 'T']);
    return { cls: `seg-north${corner ? ' seg-corner' : ''}`, cells: [...top, ['BL', 'B'], ['BR', 'B'], ['FL', 'B'], ['FR', 'B']] };
  }
  if (dir === 'east') {
    return { cls: 'seg-east', cells: [['FL', 'B'], ['BL', 'B'], ['L', 'T'], ['FR', 'B'], ['BR', 'B'], ['R', 'T']] };
  }
  return { cls: 'seg-west', cells: [['R', 'T'], ['BR', 'B'], ['FR', 'B'], ['L', 'T'], ['BL', 'B'], ['FL', 'B']] };
}

export function MapScreen({ state }: { state: AppState }) {
  const [selected, setSelected] = useState<number | null>(null);
  const [zoomSeg, setZoomSeg] = useState<number | null>(null);
  const [ghost, setGhost] = useState<{ x: number; y: number; pallet: Pallet } | null>(null);
  const [over, setOver] = useState<string | null>(null);
  const drag = useRef<{ id: number; x: number; y: number; active: boolean } | null>(null);

  const active = state.pallets.filter((p) => p.status === 'active');
  const bySlot = new Map(active.filter((p) => p.slot_id).map((p) => [p.slot_id as string, p]));
  const occupied = new Set(bySlot.keys());
  const receiving = active.filter((p) => !p.slot_id);
  const selectedPallet = active.find((p) => p.id === selected) ?? null;

  const drop = async (pallet: Pallet, target: string) => {
    setSelected(null);
    await movePallet(pallet, target === RCV ? null : target);
  };

  const targetAt = (x: number, y: number): string | null =>
    (document.elementFromPoint(x, y)?.closest('[data-slot]') as HTMLElement | null)?.dataset.slot ?? null;

  // Pointer-based drag: works with touch and mouse (HTML5 drag & drop does not fire on touch screens).
  const chipHandlers = (p: Pallet) => ({
    onPointerDown: (e: PointerEvent) => {
      if (e.button !== 0) return;
      (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
      drag.current = { id: p.id, x: e.clientX, y: e.clientY, active: false };
    },
    onPointerMove: (e: PointerEvent) => {
      const d = drag.current;
      if (!d || d.id !== p.id) return;
      if (!d.active && Math.hypot(e.clientX - d.x, e.clientY - d.y) < 10) return;
      d.active = true;
      setGhost({ x: e.clientX, y: e.clientY, pallet: p });
      setOver(targetAt(e.clientX, e.clientY));
    },
    onPointerUp: (e: PointerEvent) => {
      const d = drag.current;
      drag.current = null;
      setGhost(null);
      setOver(null);
      if (!d || d.id !== p.id) return;
      if (d.active) {
        const t = targetAt(e.clientX, e.clientY);
        if (t && t !== (p.slot_id ?? RCV)) void drop(p, t);
      } else {
        // Tap = select, then tap a slot. With another pallet already selected, the tap
        // falls through to the slot underneath (which offers a swap).
        if (selected !== null && selected !== p.id) return;
        setSelected(selected === p.id ? null : p.id);
      }
    },
    onPointerCancel: () => {
      drag.current = null;
      setGhost(null);
      setOver(null);
    },
  });

  const chip = (p: Pallet) => (
    <span class={`map-chip${selected === p.id ? ' selected' : ''}${ghost?.pallet.id === p.id ? ' dragging' : ''}`} {...chipHandlers(p)} role="button" aria-label={`${p.tag?.label} · ${p.slot_name}`}>
      <TagChip tag={p.tag} size="sm" />
    </span>
  );

  const onSlotClick = (target: string) => {
    if (selectedPallet && target !== (selectedPallet.slot_id ?? RCV)) void drop(selectedPallet, target);
  };

  const segment = (id: number) => {
    const seg = state.segments.find((s) => s.id === id)!;
    const l = layout(facing(seg.map_col, seg.map_row), seg.is_corner);
    return (
      <div class={`seg ${l.cls}`} key={id}>
        <button class="seg-num" onClick={() => setZoomSeg(id)} aria-label={`מקטע ${id} — תצוגה מוגדלת`}>{id}</button>
        <div class="seg-grid">
          {l.cells.map(([pos, level]) => {
            const slotId = `${id}-${level}-${pos}`;
            const p = bySlot.get(slotId);
            const blocked = isBlockedSlot(slotId, occupied);
            return (
              <div
                key={slotId}
                data-slot={slotId}
                class={`slot${level === 'T' ? ' slot-top' : ''}${blocked ? ' slot-blocked' : ''}${over === slotId ? ' slot-over' : ''}${selectedPallet && !p ? ' slot-target' : ''}${seg.is_corner && level === 'T' ? ' slot-third' : ''}`}
                onClick={() => onSlotClick(slotId)}
              >
                {p && chip(p)}
              </div>
            );
          })}
        </div>
      </div>
    );
  };

  return (
    <Page title="מפת המחסן" back="/" wide>
      <p class="map-count"><b>{occupied.size}</b> מתוך {state.slots.length} מקומות תפוסים{receiving.length > 0 && <> · {receiving.length} בקליטה</>}</p>

      <div class="map" dir="ltr">
        <div class="map-top">{[5, 4, 3].map(segment)}</div>
        <div class="map-body">
          <div class="map-side">{[6, 7].map(segment)}</div>
          <div class="map-center">
            <div class="cabinets" title="מפות הארונות — בשלב 3">
              <span>ארונות</span>
              <b dir="ltr">001–009</b>
            </div>
            <div class={`receiving${over === RCV ? ' slot-over' : ''}${selectedPallet ? ' slot-target' : ''}`} data-slot={RCV} onClick={() => onSlotClick(RCV)}>
              <span class="receiving-title">{RECEIVING}</span>
              <div class="receiving-chips">{receiving.map(chip)}</div>
            </div>
            <div class="entrance">כניסה ▼</div>
          </div>
          <div class="map-side">{[2, 1].map(segment)}</div>
        </div>
      </div>

      <div class="legend">
        <span><i class="lg lg-floor" /> רצפה</span>
        <span><i class="lg lg-top" /> עליון (מלגזה)</span>
        <span><i class="lg lg-blocked" /> חסום מלפנים</span>
      </div>
      <p class="muted small">גררו משטח למקום אחר, או הקישו על משטח ואז על המקום. הקשה על מספר המקטע פותחת אותו בגדול.</p>

      {selectedPallet && (
        <div class="selbar">
          <TagChip tag={selectedPallet.tag} size="md" showLabel />
          <span class="selbar-info">{selectedPallet.slot_name} <AccessBadge access={selectedPallet.access} /></span>
          <button class="btn btn-primary" onClick={() => navigate(`/pallet/${selectedPallet.id}`)}>פתח</button>
          <button class="btn" onClick={() => setSelected(null)}>בטל</button>
        </div>
      )}

      {ghost && (
        <div class="drag-ghost" style={{ left: ghost.x + 'px', top: ghost.y + 'px' }}>
          <TagChip tag={ghost.pallet.tag} size="lg" />
        </div>
      )}

      {zoomSeg !== null && (
        <Sheet title={`מקטע ${zoomSeg}`} onClose={() => setZoomSeg(null)} full>
          {selectedPallet && <p class="muted">הקישו על מקום כדי להעביר אליו את {selectedPallet.tag?.label}.</p>}
          <SegmentSketch
            state={state}
            segmentId={zoomSeg}
            currentSlot={selectedPallet?.slot_id}
            onPick={(slotId) => {
              const there = bySlot.get(slotId);
              if (selectedPallet) {
                setZoomSeg(null);
                void drop(selectedPallet, slotId);
              } else if (there) {
                navigate(`/pallet/${there.id}`);
              }
            }}
          />
          {!selectedPallet && <p class="muted small">הקשה על משטח פותחת אותו.</p>}
        </Sheet>
      )}

      {active.length === 0 && (
        <p class="empty">אין עדיין משטחים פעילים. <Link href="/shipment/new">קליטת משלוח ידנית</Link></p>
      )}
    </Page>
  );
}
