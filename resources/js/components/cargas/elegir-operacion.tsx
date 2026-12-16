import { Campo } from '@/components/admin/campo';
import { Selector } from '@/components/selector';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { useState } from 'react';

/** Las operaciones a las que puede subir un archivo; `completa` dice si puede elegir toda la empresa o toda la sede. */
export interface OpcionesOperacion {
    /** Si puede subirlo para todas las operaciones (solo quien las ve todas). */
    todas: boolean;
    empresas: {
        id: number;
        nombre: string;
        completa: boolean;
        sedes: { id: number; nombre: string; completa: boolean; sucursales: { id: number; nombre: string }[] }[];
    }[];
}

/** Lo elegido en cada nivel: '' sin elegir, TODAS el nivel completo, o el id. */
export interface Operacion {
    empresa: string;
    sede: string;
    sucursal: string;
}

const TODAS = 'todas';
const SIN_ELEGIR: Operacion = { empresa: '', sede: '', sucursal: '' };
const CLAVE = 'cargas.operacion';

/**
 * Deja solo lo que se puede elegir y completa lo que no admite otra opción: una sola empresa o sede, o la sucursal
 * (es opcional: sin elegirla es toda la sede, si la ve completa).
 */
function ajustar(o: Operacion, opciones: OpcionesOperacion): Operacion {
    const { empresas } = opciones;
    let empresa = o.empresa === TODAS ? (opciones.todas ? TODAS : '') : empresas.some((e) => String(e.id) === o.empresa) ? o.empresa : '';
    if (empresa === '' && !opciones.todas && empresas.length === 1) empresa = String(empresas[0].id);
    const e = empresas.find((x) => String(x.id) === empresa);
    if (!e) return { empresa, sede: '', sucursal: '' };

    let sede = o.sede === TODAS ? (e.completa ? TODAS : '') : e.sedes.some((s) => String(s.id) === o.sede) ? o.sede : '';
    if (sede === '' && !e.completa && e.sedes.length === 1) sede = String(e.sedes[0].id);
    const s = e.sedes.find((x) => String(x.id) === sede);
    if (!s) return { empresa, sede, sucursal: '' };

    let sucursal = o.sucursal === TODAS ? (s.completa ? TODAS : '') : s.sucursales.some((u) => String(u.id) === o.sucursal) ? o.sucursal : '';
    if (sucursal === '') sucursal = s.completa ? TODAS : s.sucursales.length === 1 ? String(s.sucursales[0].id) : '';
    return { empresa, sede, sucursal };
}

function recordada(): Operacion {
    try {
        const o = JSON.parse(localStorage.getItem(CLAVE) ?? 'null');
        return o && typeof o.empresa === 'string' && typeof o.sede === 'string' && typeof o.sucursal === 'string' ? o : SIN_ELEGIR;
    } catch {
        return SIN_ELEGIR;
    }
}

function recordar(o: Operacion) {
    try {
        localStorage.setItem(CLAVE, JSON.stringify(o));
    } catch {
        // Sin almacenamiento (navegación privada): la próxima vez se elige de nuevo
    }
}

/** Si ya se puede subir: todas las operaciones, toda una empresa o una sede (con su sucursal, si hace falta). */
export function operacionLista(o: Operacion): boolean {
    return o.empresa === TODAS || o.sede === TODAS || (o.sede !== '' && o.sucursal !== '');
}

/** El id del primer selector que falta elegir (el de la empresa, la sede o la sucursal), para llevar allí el foco. */
export function primerCampoSinElegir(o: Operacion): 'empresa_id' | 'sede_id' | 'sucursal_id' {
    if (o.empresa === '') return 'empresa_id';
    return o.empresa !== TODAS && o.sede === '' ? 'sede_id' : 'sucursal_id';
}

/** Lo que se envía con el archivo: vacío es "todas" en ese nivel. */
export function datosOperacion(o: Operacion): { empresa_id: string; sede_id: string; sucursal_id: string } {
    const id = (v: string) => (v === TODAS ? '' : v);
    return {
        empresa_id: id(o.empresa),
        sede_id: o.empresa === TODAS ? '' : id(o.sede),
        sucursal_id: o.empresa === TODAS || o.sede === TODAS ? '' : id(o.sucursal),
    };
}

/** La operación elegida, la última de este equipo si aún se puede elegir (quien sube cada día suele subir la misma). */
export function useOperacion(opciones: OpcionesOperacion | null): [Operacion, (o: Operacion) => void] {
    const [operacion, setOperacion] = useState(() => (opciones ? ajustar(recordada(), opciones) : SIN_ELEGIR));
    const cambiar = (o: Operacion) => {
        const ajustada = opciones ? ajustar(o, opciones) : o;
        setOperacion(ajustada);
        recordar(ajustada);
    };
    return [operacion, cambiar];
}

/**
 * Empresa → sede → sucursal del archivo de Drivin: solo se importan sus filas y solo se muestra su personal. Cada nivel
 * se habilita al elegir el anterior; "todas" solo aparece donde quien sube ve el nivel completo.
 */
export function ElegirOperacion({
    opciones,
    valor,
    onCambio,
    errores,
    disabled,
}: {
    opciones: OpcionesOperacion;
    valor: Operacion;
    onCambio: (o: Operacion) => void;
    errores: Record<string, string | undefined>;
    disabled?: boolean;
}) {
    useFocoPrimerError(errores, ['empresa_id', 'sede_id', 'sucursal_id']);

    const empresa = opciones.empresas.find((e) => String(e.id) === valor.empresa);
    const sede = empresa?.sedes.find((s) => String(s.id) === valor.sede);
    const todasLasEmpresas = valor.empresa === TODAS;
    const todaLaSede = valor.sede === TODAS;

    return (
        <fieldset>
            <legend className="text-sm font-semibold">¿De qué operación es el archivo?</legend>
            <p id="operacion-ayuda" className="text-muted-foreground mt-1 text-xs text-pretty">
                Solo se importan sus filas y solo se muestra su personal. Las filas de otras operaciones se cuentan, sin mostrarlas.
            </p>
            <div className="mt-3 grid gap-x-4 gap-y-3 sm:grid-cols-3">
                <Campo id="empresa_id" etiqueta="Empresa" requerido error={errores.empresa_id}>
                    <Selector
                        {...propsCampo('empresa_id', errores.empresa_id, 'operacion-ayuda')}
                        valor={valor.empresa}
                        disabled={disabled}
                        placeholder="Elige la empresa"
                        onCambio={(v) => onCambio({ empresa: v, sede: '', sucursal: '' })}
                        opciones={[
                            ...(opciones.todas ? [{ valor: TODAS, texto: 'Todas las operaciones' }] : []),
                            ...opciones.empresas.map((e) => ({ valor: String(e.id), texto: e.nombre })),
                        ]}
                    />
                </Campo>

                <Campo id="sede_id" etiqueta="Sede" requerido={!todasLasEmpresas} error={errores.sede_id}>
                    <Selector
                        {...propsCampo('sede_id', errores.sede_id)}
                        valor={todasLasEmpresas ? '' : valor.sede}
                        disabled={disabled || !empresa}
                        placeholder={todasLasEmpresas ? 'Todas las sedes' : empresa ? 'Elige la sede' : 'Elige primero la empresa'}
                        onCambio={(v) => onCambio({ ...valor, sede: v, sucursal: '' })}
                        opciones={[
                            ...(empresa?.completa ? [{ valor: TODAS, texto: `Todas las sedes de ${empresa.nombre}` }] : []),
                            ...(empresa?.sedes ?? []).map((s) => ({ valor: String(s.id), texto: s.nombre })),
                        ]}
                    />
                </Campo>

                <Campo id="sucursal_id" etiqueta="Sucursal" requerido={!!sede && !sede.completa} error={errores.sucursal_id}>
                    <Selector
                        {...propsCampo('sucursal_id', errores.sucursal_id)}
                        valor={todasLasEmpresas || todaLaSede ? '' : valor.sucursal}
                        disabled={disabled || !sede}
                        placeholder={todasLasEmpresas || todaLaSede ? 'Todas las sucursales' : sede ? 'Elige la sucursal' : 'Elige primero la sede'}
                        onCambio={(v) => onCambio({ ...valor, sucursal: v })}
                        opciones={[
                            ...(sede?.completa ? [{ valor: TODAS, texto: 'Todas las sucursales' }] : []),
                            ...(sede?.sucursales ?? []).map((u) => ({ valor: String(u.id), texto: u.nombre })),
                        ]}
                    />
                </Campo>
            </div>
        </fieldset>
    );
}
