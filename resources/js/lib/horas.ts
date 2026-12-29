/**
 * Lo que se escribe como hora, en 24 horas "HH:MM": "1703", "17:03", "17.03", "5:55", "555" o "5:03 pm". Null si no es
 * una hora.
 */
export function leerHora(texto: string): string | null {
    const limpio = texto.trim().toLowerCase().replace(/\s+/g, '').replace(/\./g, ':');
    const partes = /^(\d{1,2}):?(\d{2})?(?::\d{2})?:?([ap])?:?(?:m:?)?$/.exec(limpio);
    if (!partes) return null;
    let horas = Number(partes[1]);
    const minutos = Number(partes[2] ?? 0);
    if (partes[3]) {
        if (horas < 1 || horas > 12) return null;
        horas = (horas % 12) + (partes[3] === 'p' ? 12 : 0);
    }
    if (horas > 23 || minutos > 59) return null;
    return `${String(horas).padStart(2, '0')}:${String(minutos).padStart(2, '0')}`;
}

/** Una hora sin el cero de la izquierda, como en el cuadro: "6:05". */
export const horaCorta = (hora: string) => (leerHora(hora) ?? hora).replace(/^0(?=\d)/, '');

/** Minutos como "4 h 8 min", "4 h" o "13 min". */
export function duracion(minutos: number): string {
    const h = Math.floor(minutos / 60);
    const m = minutos % 60;
    return [h > 0 && `${h.toLocaleString('es-CO')} h`, (m > 0 || h === 0) && `${m} min`].filter(Boolean).join(' ');
}

/** Minutos como en el cuadro: "4:08". */
export const enReloj = (minutos: number) => `${Math.floor(minutos / 60)}:${String(minutos % 60).padStart(2, '0')}`;
