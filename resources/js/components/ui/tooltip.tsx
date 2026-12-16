import * as TooltipPrimitive from '@radix-ui/react-tooltip';
import * as React from 'react';

import { cn } from '@/lib/utils';

/**
 * Espera del globo al pasar el mouse (la del proveedor de la raíz, en app.tsx, y la de los botones de las filas): al
 * recorrer una columna de botones no salta uno tras otro. El menú lateral no espera.
 */
export const ESPERA_GLOBO = 300;

/** Si ya hay un proveedor arriba: el de la raíz (app.tsx) o el del menú lateral. */
const HayProveedor = React.createContext(false);

/** Comparte la espera entre globos: al pasar de un botón al vecino, el segundo se abre sin esperar. */
function TooltipProvider(props: React.ComponentProps<typeof TooltipPrimitive.Provider>) {
    return (
        <HayProveedor.Provider value={true}>
            <TooltipPrimitive.Provider {...props} />
        </HayProveedor.Provider>
    );
}

/** Sin proveedor arriba (p. ej. al generar la página en el servidor), el globo trae el suyo: nunca falla. */
function Tooltip(props: React.ComponentProps<typeof TooltipPrimitive.Root>) {
    const globo = <TooltipPrimitive.Root {...props} />;
    return React.useContext(HayProveedor) ? globo : <TooltipPrimitive.Provider>{globo}</TooltipPrimitive.Provider>;
}

const TooltipTrigger = TooltipPrimitive.Trigger;

// En un portal: un contenedor con transform o backdrop-blur (paneles animados, barras fijas) no lo recorta ni lo tapa
const TooltipContent = React.forwardRef<
    React.ElementRef<typeof TooltipPrimitive.Content>,
    React.ComponentPropsWithoutRef<typeof TooltipPrimitive.Content>
>(({ className, sideOffset = 4, ...props }, ref) => (
    <TooltipPrimitive.Portal>
        <TooltipPrimitive.Content
            ref={ref}
            sideOffset={sideOffset}
            className={cn(
                'z-50 overflow-hidden rounded-md border bg-popover px-3 py-1.5 text-sm text-popover-foreground shadow-md animate-in fade-in-0 zoom-in-95 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95 data-[side=bottom]:slide-in-from-top-2 data-[side=left]:slide-in-from-right-2 data-[side=right]:slide-in-from-left-2 data-[side=top]:slide-in-from-bottom-2',
                className,
            )}
            {...props}
        />
    </TooltipPrimitive.Portal>
));
TooltipContent.displayName = TooltipPrimitive.Content.displayName;

export { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger };
