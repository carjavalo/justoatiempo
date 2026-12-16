import { cn } from '@/lib/utils';
import { type MouseEvent } from 'react';

// El primer campo del formulario: un control escribible, la opción marcada de un grupo o un Selector
const PRIMER_CAMPO = [
    'input:not([type=hidden]):not([type=radio]):not([type=checkbox]):not([disabled])',
    'input[type=radio]:checked',
    'textarea:not([disabled])',
    '[role=combobox]:not([disabled])',
].join(', ');

/**
 * El formulario abrió con lo que se estaba escribiendo sin guardar (useBorrador): se dice, para que nadie lo tome por
 * guardado, y se ofrece empezar de nuevo con los datos del registro. Al empezar de nuevo el aviso se va, así que el
 * foco pasa al primer campo del formulario en vez de perderse.
 */
export function AvisoBorrador({ onDescartar, className }: { onDescartar: () => void; className?: string }) {
    const descartar = (e: MouseEvent<HTMLButtonElement>) => {
        const formulario = e.currentTarget.closest('form');
        onDescartar();
        window.requestAnimationFrame(() => formulario?.querySelector<HTMLElement>(PRIMER_CAMPO)?.focus());
    };

    return (
        <div className={cn('bg-secondary/60 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-xs', className)}>
            <p>Sigue lo que estabas escribiendo sin guardar.</p>
            <button
                type="button"
                onClick={descartar}
                // Con aire a los lados para el anillo del foco; el margen negativo deja el texto alineado al borde
                className="text-primary focus-visible:ring-ring -mx-2 -my-1 min-h-8 rounded-sm px-2 font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-hidden"
            >
                Empezar de nuevo
            </button>
        </div>
    );
}
