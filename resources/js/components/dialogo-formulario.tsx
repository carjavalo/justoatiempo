import { AvisoBorrador } from '@/components/aviso-borrador';
import { BotonEnviar } from '@/components/boton-enviar';
import { ArrowLeft } from '@/components/iconos';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { type FormEvent, type ReactNode } from 'react';

interface Props {
    titulo: string;
    descripcion: ReactNode;
    onCerrar: () => void;
    onEnviar: (e: FormEvent) => void;
    procesando: boolean;
    textoEnviar: string;
    /**
     * El borrador del formulario (useBorradorAlAbrir): lo escrito se conserva al cerrar, así que el botón es "Volver";
     * si abrió con lo de antes, lo dice y ofrece empezar de nuevo.
     */
    borrador?: { recuperado: boolean; descartar: () => void };
    /** Ancho máximo del diálogo (clase de Tailwind). */
    ancho?: string;
    /**
     * El botón que lo abrió (p. ej. `e.currentTarget` de "Editar"): recibe el foco al cerrar. Sin él, vuelve al que
     * tenía el foco al abrir (ver components/ui/dialog.tsx).
     */
    focoAlCerrar?: HTMLElement | null;
    children: ReactNode;
}

/**
 * Diálogo con un formulario corto: título, descripción, sus campos y los botones para volver (o cancelar) y enviar.
 * El formulario debe ignorar el envío mientras `procesando`: el botón queda aria-disabled para no soltar el foco.
 */
export function DialogoFormulario({
    titulo,
    descripcion,
    onCerrar,
    onEnviar,
    procesando,
    textoEnviar,
    borrador,
    ancho = 'max-w-lg',
    focoAlCerrar,
    children,
}: Props) {
    return (
        <Dialog open onOpenChange={(v) => !v && onCerrar()}>
            <DialogContent className={cn('max-h-[92vh] overflow-y-auto rounded-2xl', ancho)} focoAlCerrar={focoAlCerrar}>
                <form onSubmit={onEnviar} noValidate className="grid gap-4">
                    <DialogHeader className="text-left">
                        <DialogTitle className="text-lg font-extrabold">{titulo}</DialogTitle>
                        <DialogDescription>{descripcion}</DialogDescription>
                    </DialogHeader>
                    {borrador?.recuperado && <AvisoBorrador onDescartar={borrador.descartar} className="rounded-lg px-3 py-2" />}
                    {children}
                    <DialogFooter className="gap-2 sm:gap-0">
                        <Button type="button" variant="outline" onClick={onCerrar} className="rounded-lg">
                            {borrador ? (
                                <>
                                    <ArrowLeft className="size-4" aria-hidden="true" />
                                    Volver
                                </>
                            ) : (
                                'Cancelar'
                            )}
                        </Button>
                        <BotonEnviar procesando={procesando} textoProcesando="Guardando…" className="rounded-lg">
                            {textoEnviar}
                        </BotonEnviar>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
