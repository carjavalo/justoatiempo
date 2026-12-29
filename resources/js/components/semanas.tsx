import { ChevronLeft, ChevronRight } from '@/components/iconos';
import { RangoFechas } from '@/components/rango-fechas';
import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';

export type Semana = [string, string];
export interface SemanasVecinas {
    anterior: Semana;
    siguiente: Semana | null;
}

interface Props {
    semanas: SemanasVecinas;
    desde: string;
    hasta: string;
    primera: string | null;
    /** La dirección de la página en otra semana. */
    url: (semana: Semana) => string;
    onAplicar: (desde: string, hasta: string) => void;
}

/** Las fechas de un corte: se elige cualquier rango o se pasa a la semana anterior o siguiente. */
export function Semanas({ semanas, desde, hasta, primera, url, onAplicar }: Props) {
    const flecha = (semana: Semana, nombre: string, Icono: typeof ChevronLeft) => (
        <Button asChild variant="outline" size="icon" className="size-10 rounded-lg">
            <Link href={url(semana)} preserveScroll aria-label={nombre}>
                <Icono className="size-4" aria-hidden="true" />
            </Link>
        </Button>
    );

    return (
        <div className="flex flex-wrap items-center gap-2">
            {flecha(semanas.anterior, 'Semana anterior', ChevronLeft)}
            <RangoFechas desde={desde} hasta={hasta} activo primera={primera} onAplicar={onAplicar} />
            {semanas.siguiente && flecha(semanas.siguiente, 'Semana siguiente', ChevronRight)}
        </div>
    );
}
