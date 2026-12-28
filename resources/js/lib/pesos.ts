const enteros = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 0 });
const exactos = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 4 });

/** "$135.627": redondeado al peso. */
export const pesos = (n: number) => `$${enteros.format(n)}`;

/** Con sus decimales, si los tiene: "$6.476,05" (así vienen algunas tarifas). */
export const pesosExactos = (n: number) => `$${exactos.format(n)}`;

/** Un número para escribirlo en un campo: "6.476,05". */
export const comoNumero = (n: number) => exactos.format(n);

/**
 * Lo que se escribe como valor en pesos, venga como en Colombia ("135.627", "6.476,05") o copiado de Excel ("135,627",
 * "6,476.05"). Un separador con grupos de tres cifras es de miles; el último con otra cantidad de cifras, el decimal.
 * Null si no es un número.
 */
export function leerPesos(texto: string): number | null {
    const limpio = texto.replace(/[$\s]/g, '');
    if (/^\d{1,3}([.,])\d{3}(?:\1\d{3})*$/.test(limpio)) return Number(limpio.replace(/[.,]/g, ''));
    const partes = /^(\d+|\d{1,3}(?:([.,])\d{3})+)(?:([.,])(\d+))?$/.exec(limpio);
    if (!partes || (partes[2] && partes[2] === partes[3])) return null;
    return Number(`${partes[1].replace(/[.,]/g, '')}.${partes[4] ?? '0'}`);
}

/** Un porcentaje: "3", "3,5" o "3.5". */
export function leerPorcentaje(texto: string): number | null {
    const limpio = texto.replace(/[%\s]/g, '').replace(',', '.');
    return /^\d+(\.\d+)?$/.test(limpio) ? Number(limpio) : null;
}
