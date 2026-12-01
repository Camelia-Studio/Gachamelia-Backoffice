/*
 * Bascule de thème Clair / Sombre / Système, commune à la vitrine et au backoffice.
 *
 * Le thème est porté par <html data-site-theme> (vitrine) ou <html data-backoffice-theme> (backoffice),
 * posé avant le rendu par templates/partials/theme_init.html.twig. Le choix est mémorisé sous une seule
 * clé : changer de thème sur la vitrine le change aussi dans le backoffice, et inversement.
 */
const STORAGE_KEY = 'gachamelia.theme';
const root = document.documentElement;
const datasetKey = 'backofficeTheme' in root.dataset ? 'backofficeTheme' : 'siteTheme';
const toggles = document.querySelectorAll('[data-theme-toggle]');
const systems = document.querySelectorAll('[data-theme-system]');
const preference = window.matchMedia('(prefers-color-scheme: dark)');
const valid = (value) => ['light', 'dark', 'system'].includes(value) ? value : 'system';
let changing = false;

if (toggles.length && systems.length) {
    const current = () => root.dataset[datasetKey];
    const isDark = () => current() === 'dark' || (current() === 'system' && preference.matches);
    function syncControls() {
        const dark = isDark();
        const label = dark ? 'Activer le thème clair' : 'Activer le thème sombre';
        toggles.forEach((toggle) => {
            toggle.dataset.dark = String(dark);
            toggle.setAttribute('aria-label', label);
            toggle.title = label;
            toggle.disabled = changing;
        });
        systems.forEach((system) => {
            system.setAttribute('aria-pressed', String(current() === 'system'));
            system.disabled = changing;
        });
    }
    function applyTheme(theme, remember = true) {
        root.dataset[datasetKey] = valid(theme);
        if (remember) {
            try { localStorage.setItem(STORAGE_KEY, current()); } catch { /* Le choix fonctionne aussi sans stockage. */ }
        }
        syncControls();
    }
    function changeTheme(theme, origin) {
        if (changing || theme === current()) return;
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || !document.startViewTransition || (theme === 'system' && isDark() === preference.matches)) {
            applyTheme(theme);
            return;
        }
        const rect = origin.getBoundingClientRect();
        const x = rect.left + rect.width / 2;
        const y = rect.top + rect.height / 2;
        const radius = Math.hypot(Math.max(x, innerWidth - x), Math.max(y, innerHeight - y));
        changing = true;
        syncControls();
        const transition = document.startViewTransition(() => applyTheme(theme));
        transition.ready.then(() => root.animate({
            clipPath: [`circle(0px at ${x}px ${y}px)`, `circle(${radius}px at ${x}px ${y}px)`],
        }, { duration: 450, easing: 'cubic-bezier(0.16, 1, 0.3, 1)', pseudoElement: '::view-transition-new(root)' })).catch(() => { /* Le thème s’applique aussi si l’animation est interrompue. */ });
        transition.finished.finally(() => { changing = false; syncControls(); }).catch(() => {});
    }
    toggles.forEach((toggle) => toggle.addEventListener('click', () => changeTheme(isDark() ? 'light' : 'dark', toggle)));
    systems.forEach((system) => system.addEventListener('click', () => changeTheme('system', system)));
    preference.addEventListener('change', syncControls);
    window.addEventListener('storage', (event) => {
        if (event.key === STORAGE_KEY || event.key === null) applyTheme(event.newValue, false);
    });
    syncControls();
}
