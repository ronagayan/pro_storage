import { render } from 'preact';
import { useEffect } from 'preact/hooks';
import './styles.css';
import { appState, loadSession, refreshState, session, usePath } from './core';
import { ErrorBox, Link, Overlays, Page, Spinner } from './ui';
import { HomeScreen, JournalScreen, LoginScreen, SearchScreen, SettingsScreen, TagScreen } from './screens/basic';
import { MapScreen } from './screens/MapScreen';
import { PalletScreen } from './screens/PalletScreen';
import { ShipmentScreen } from './screens/ShipmentScreen';
import { IntakeScreen } from './screens/IntakeScreen';

function Nav({ path }: { path: string }) {
  const items: [string, string, string][] = [
    ['/', 'בית', 'M4 11l8-7 8 7v9h-5v-6H9v6H4z'],
    ['/map', 'מפה', 'M4 20V5h5v4h6V5h5v15h-5v-6H9v6z'],
    ['/journal', 'יומן', 'M6 4h12v16H6zM9 8h6M9 12h6M9 16h4'],
    ['/settings', 'הגדרות', 'M5 7h14M5 12h14M5 17h14'],
  ];
  return (
    <nav class="bottom-nav" aria-label="ניווט ראשי">
      {items.map(([href, label, d]) => (
        <Link key={href} href={href} class={`nav-item${path === href ? ' on' : ''}`}>
          <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true"><path d={d} fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
          <span>{label}</span>
        </Link>
      ))}
    </nav>
  );
}

function App() {
  const s = session.use();
  const state = appState.use();
  const full = usePath();
  const [path, search = ''] = full.split('?');
  const params = new URLSearchParams(search);

  useEffect(() => { void loadSession(); }, []);
  // Fresh state on login and on every navigation: another device may have moved things.
  useEffect(() => {
    if (s.status === 'in') void refreshState().catch(() => {});
  }, [s.status, path]);
  useEffect(() => {
    const onVisible = () => {
      if (document.visibilityState === 'visible' && session.get().status === 'in') void refreshState().catch(() => {});
    };
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, []);

  if (s.status === 'loading') return <Spinner />;
  if (s.status === 'error') return <ErrorBox message={s.message ?? 'שגיאה'} onRetry={() => loadSession()} />;
  // Not paired: only the login screen, on every URL (including /t/{n}). After pairing the URL is still there.
  if (s.status === 'out') return <LoginScreen />;
  if (!state) return <Spinner />;

  let screen;
  let m: RegExpMatchArray | null;
  if (path === '/') screen = <HomeScreen state={state} />;
  else if ((m = path.match(/^\/t\/(\d+)$/))) screen = <TagScreen n={Number(m[1])} state={state} />;
  else if ((m = path.match(/^\/pallet\/(\d+)$/))) screen = <PalletScreen key={m[1]} id={Number(m[1])} state={state} place={params.get('place') === '1'} />;
  else if (path === '/map') screen = <MapScreen state={state} />;
  else if (path === '/shipment/new') screen = <ShipmentScreen state={state} />;
  else if (path === '/shipment/pdf') screen = <IntakeScreen state={state} />;
  else if (path === '/journal') screen = <JournalScreen params={params} />;
  else if (path === '/search') screen = <SearchScreen query={params.get('q') ?? ''} />;
  else if (path === '/settings') screen = <SettingsScreen state={state} />;
  else screen = <Page title="לא נמצא" back="/"><p class="empty">הדף לא קיים. <Link href="/">לדף הבית</Link></p></Page>;

  return (
    <>
      {screen}
      <Nav path={path} />
    </>
  );
}

render(<><App /><Overlays /></>, document.getElementById('app')!);

if ('serviceWorker' in navigator && import.meta.env.PROD) {
  window.addEventListener('load', () => void navigator.serviceWorker.register('/sw.js'));
}
