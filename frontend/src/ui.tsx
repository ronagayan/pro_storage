import type { ComponentChildren, JSX } from 'preact';
import { useEffect, useState } from 'preact/hooks';
import { type Access, type Tag, inkOn, navigate } from './core';

// ---------- link ----------
export function Link(props: { href: string; class?: string; children: ComponentChildren; 'aria-label'?: string }) {
  return (
    <a
      href={props.href}
      class={props.class}
      aria-label={props['aria-label']}
      onClick={(e) => {
        if (e.metaKey || e.ctrlKey || e.shiftKey) return;
        e.preventDefault();
        navigate(props.href);
      }}
    >
      {props.children}
    </a>
  );
}

// ---------- tag chip ----------
export function TagChip({ tag, size = 'md', showLabel = false }: { tag: Pick<Tag, 'color_hex' | 'sub_number' | 'label'> | null; size?: 'sm' | 'md' | 'lg' | 'xl'; showLabel?: boolean }) {
  if (!tag) return <span class={`tag tag-${size} tag-none`} aria-label="ללא תגית">?</span>;
  return (
    <span class="tag-wrap">
      <span class={`tag tag-${size}`} style={{ background: tag.color_hex, color: inkOn(tag.color_hex) }} aria-label={tag.label}>
        {tag.sub_number}
      </span>
      {showLabel && <span class="tag-label">{tag.label}</span>}
    </span>
  );
}

export function AccessBadge({ access }: { access: Access | null }) {
  if (!access) return null;
  return <span class={`badge badge-${access.key}`}>{access.label}</span>;
}

export function Dot({ hex }: { hex: string | null }) {
  return <span class={`dot${hex ? '' : ' dot-none'}`} style={hex ? { background: hex } : undefined} />;
}

// ---------- page frame ----------
export function Page(props: { title: string; back?: string | true; actions?: ComponentChildren; children: ComponentChildren; wide?: boolean }) {
  return (
    <div class={`page${props.wide ? ' page-wide' : ''}`}>
      <header class="topbar">
        {props.back && (
          <button
            class="icon-btn"
            aria-label="חזרה"
            onClick={() => (props.back === true || history.length > 1 ? history.back() : navigate(props.back as string))}
          >
            <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true"><path d="M9 5l7 7-7 7" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" /></svg>
          </button>
        )}
        <h1>{props.title}</h1>
        <div class="topbar-actions">{props.actions}</div>
      </header>
      <main>{props.children}</main>
    </div>
  );
}

export function Spinner({ label = 'טוען…' }: { label?: string }) {
  return <div class="spinner" role="status">{label}</div>;
}

export function ErrorBox({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <div class="error-box" role="alert">
      <p>{message}</p>
      {onRetry && <button class="btn" onClick={onRetry}>נסו שוב</button>}
    </div>
  );
}

// ---------- bottom sheet ----------
export function Sheet(props: { title: string; onClose: () => void; children: ComponentChildren; full?: boolean }) {
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && props.onClose();
    document.addEventListener('keydown', onKey);
    document.body.classList.add('no-scroll');
    return () => {
      document.removeEventListener('keydown', onKey);
      document.body.classList.remove('no-scroll');
    };
  }, []);
  return (
    <div class="overlay" onClick={(e) => e.target === e.currentTarget && props.onClose()}>
      <div class={`sheet${props.full ? ' sheet-full' : ''}`} role="dialog" aria-modal="true" aria-label={props.title}>
        <div class="sheet-head">
          <h2>{props.title}</h2>
          <button class="icon-btn" aria-label="סגירה" onClick={props.onClose}>
            <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" /></svg>
          </button>
        </div>
        <div class="sheet-body">{props.children}</div>
      </div>
    </div>
  );
}

// ---------- toasts + confirm (imperative) ----------
interface Toast { id: number; text: string; kind: 'ok' | 'error'; action?: { label: string; run: () => void } }
interface Confirm { text: string; yes: string; no: string; resolve: (v: boolean) => void }

let toasts: Toast[] = [];
let confirmState: Confirm | null = null;
let rerender: () => void = () => {};
let seq = 1;

export function toast(text: string, opts: { kind?: 'ok' | 'error'; action?: Toast['action']; ms?: number } = {}) {
  const t: Toast = { id: seq++, text, kind: opts.kind ?? 'ok', action: opts.action };
  toasts = [...toasts.slice(-2), t];
  rerender();
  setTimeout(() => dismiss(t.id), opts.ms ?? (opts.action ? 9000 : 4000));
}
export const toastError = (text: string) => toast(text, { kind: 'error', ms: 6000 });

function dismiss(id: number) {
  toasts = toasts.filter((t) => t.id !== id);
  rerender();
}

export function confirmDialog(text: string, yes = 'כן', no = 'לא'): Promise<boolean> {
  return new Promise((resolve) => {
    confirmState = { text, yes, no, resolve };
    rerender();
  });
}

export function Overlays() {
  const [, tick] = useState(0);
  useEffect(() => {
    rerender = () => tick((n) => n + 1);
    return () => { rerender = () => {}; };
  }, []);
  const answer = (v: boolean) => {
    confirmState?.resolve(v);
    confirmState = null;
    rerender();
  };
  return (
    <>
      <div class="toasts" aria-live="polite">
        {toasts.map((t) => (
          <div key={t.id} class={`toast toast-${t.kind}`}>
            <span>{t.text}</span>
            {t.action && (
              <button class="toast-action" onClick={() => { dismiss(t.id); t.action!.run(); }}>{t.action.label}</button>
            )}
          </div>
        ))}
      </div>
      {confirmState && (
        <div class="overlay overlay-center">
          <div class="dialog" role="alertdialog" aria-modal="true">
            <p>{confirmState.text}</p>
            <div class="dialog-actions">
              <button class="btn btn-primary" onClick={() => answer(true)}>{confirmState.yes}</button>
              <button class="btn" onClick={() => answer(false)}>{confirmState.no}</button>
            </div>
          </div>
        </div>
      )}
    </>
  );
}

// ---------- form bits ----------
export function Field(props: { label: string; children: ComponentChildren; hint?: string }) {
  return (
    <label class="field">
      <span class="field-label">{props.label}</span>
      {props.children}
      {props.hint && <span class="field-hint">{props.hint}</span>}
    </label>
  );
}

export function NumInput(props: { value: number | ''; onChange: (v: number | '') => void; min?: number; step?: string; 'aria-label'?: string; class?: string }) {
  const onInput: JSX.GenericEventHandler<HTMLInputElement> = (e) => {
    const v = e.currentTarget.value;
    props.onChange(v === '' ? '' : Number(v));
  };
  return (
    <input
      class={`input input-num ${props.class ?? ''}`}
      type="number"
      inputMode={props.step ? 'decimal' : 'numeric'}
      min={props.min ?? 0}
      step={props.step ?? '1'}
      value={props.value}
      aria-label={props['aria-label']}
      onInput={onInput}
    />
  );
}

/** Load data for a screen; reload() refetches without flashing the spinner. */
export function useLoad<T>(fn: () => Promise<T>, deps: unknown[]) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState('');
  const load = () => fn().then((d) => { setData(d); setError(''); }).catch((e) => setError(e instanceof Error ? e.message : 'שגיאה'));
  useEffect(() => {
    setData(null);
    void load();
  }, deps);
  return { data, error, reload: load, setData };
}
