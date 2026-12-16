import '../css/app.css';

import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import { ESPERA_GLOBO, TooltipProvider } from './components/ui/tooltip';
import { initializeTheme } from './hooks/use-appearance';
import { iniciarModalidad } from './lib/modalidad';
import { iniciarSesion } from './lib/sesion';

declare global {
    const route: typeof routeFn;
}

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx')),
    setup({ el, App, props }) {
        // La sesión vigente: el código de seguridad de cada envío y qué hacer con «Atrás» (ver lib/sesion.ts)
        iniciarSesion(props.initialPage);
        // Teclado o mouse: el borde de foco de menús y listas es solo para teclado (ver lib/modalidad.ts)
        iniciarModalidad();
        const root = createRoot(el);

        // Los globos de ayuda funcionan en toda página, tenga o no menú lateral. Esta espera rige donde no hay menú: con
        // él manda la del menú (sin espera, para sus íconos), así que los que no deben saltar apenas pasa el mouse fijan
        // la suya (p. ej. los botones de cada fila, en components/admin/acciones.tsx)
        root.render(
            <TooltipProvider delayDuration={ESPERA_GLOBO}>
                <App {...props} />
            </TooltipProvider>,
        );
    },
    progress: {
        // ≥3:1 sobre el fondo claro, el oscuro y el azul del menú
        color: '#4a74c9',
    },
});

/*
 * Navegación accesible sin recarga: al cambiar de página (no al filtrar en la misma),
 * se anuncia el título y el foco pasa al contenido principal.
 */
let rutaAnterior = window.location.pathname;
let componenteAnterior: string | null = null;
function alCambiarDePagina(pagina: { url: string; component: string }) {
    const ruta = new URL(pagina.url, window.location.origin).pathname;
    const mismaPantalla = pagina.component === componenteAnterior;
    componenteAnterior = pagina.component;
    if (ruta === rutaAnterior) return;
    rutaAnterior = ruta;

    window.setTimeout(() => {
        const anunciador = document.getElementById('anunciador-ruta');
        if (anunciador) anunciador.textContent = document.title;

        // Si la página ya puso el foco en un campo (autoFocus), se respeta
        if (document.activeElement !== document.body && document.activeElement !== null) return;

        // En una vista maestro-detalle (la cola de auditoría) el foco va al detalle que cambió, no al inicio
        const detalle = mismaPantalla ? document.querySelector<HTMLElement>('[data-foco-navegacion]') : null;
        if (detalle) detalle.focus();
        else document.getElementById('contenido')?.focus({ preventScroll: true });
    }, 120);
}
router.on('navigate', (evento) => alCambiarDePagina(evento.detail.page));
// Las visitas que reemplazan la entrada del historial (ingresar, una página pedida de nuevo al volver con «Atrás»)
// no emiten "navigate"; si cambiaron de página, se anuncia igual
router.on('success', (evento) => alCambiarDePagina(evento.detail.page));

// This will set light / dark mode on load...
initializeTheme();
