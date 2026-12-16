<?php

namespace App\Services;

use App\Models\Asignacion;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Todo lo del carnet que sale del servidor: los datos para dibujarlo (lo ve la administración y cada persona el
 * suyo), lo que se muestra al escanear su QR y la entrega de la foto y del certificado de ARL. El carnet se
 * dibuja en el navegador (resources/js/lib/carnet.ts).
 */
class Carnet
{
    /**
     * @param  string|null  $foto  dirección por la que quien mira puede ver la foto
     * @param  User|null  $visor  quien mira (por defecto, quien entró): solo ve el lugar de las asignaciones que le tocan
     */
    public static function datos(User $usuario, ?string $foto, ?string $arl = null, ?User $visor = null): array
    {
        $ve = self::queVe($usuario, $visor ?? auth()->user());

        return [
            'id' => $usuario->id,
            'nombres' => $usuario->nombres ?: Str::before($usuario->name, ' '),
            'apellidos' => trim(implode(' ', array_filter([$usuario->primer_apellido, $usuario->segundo_apellido])))
                ?: Str::after($usuario->name, ' '),
            'nombreCompleto' => $usuario->name,
            'cedula' => $usuario->cedula,
            // El cargo de los lugares que quien mira ve
            ...self::cargo($usuario, $usuario->vigentes()->filter($ve)),
            // Donde el diseño traía el correo
            'rh' => $usuario->rh,
            'eps' => $usuario->eps,
            'entidadArl' => $usuario->arl_entidad,
            // No va en el carnet: con él se busca a la persona en Usuarios para completarle lo que falte
            'email' => $usuario->email,
            // Sus líneas de servicio van abajo en el carnet (la empresa no: cambia de cliente)
            'asignaciones' => self::asignaciones($usuario, $ve),
            'foto' => $foto,
            'arl' => $arl,
            'activo' => $usuario->activo,
            // Lo que se lee al escanear el QR
            'qr' => route('carnet.verificar', $usuario->carnet_codigo),
        ];
    }

    /**
     * Lo que ve quien escanea el QR (página pública, p. ej. la portería de un cliente): lo mismo que dice el carnet
     * (quién es, su cargo, su cédula, su RH, su EPS, su ARL y su línea, sin la empresa) más su certificado de ARL. Si
     * la persona ya no está activa solo se dice que el carnet no es vigente: no se muestran sus datos.
     *
     * El cargo es el general, el de su registro: quien escanea no ve ninguna operación, y los cargos de cada lugar
     * dirían en cuántas trabaja y qué hace en cada una (p. ej. que coordina en otra empresa).
     */
    public static function verificacion(User $usuario): array
    {
        if (! $usuario->activo) {
            return ['vigente' => false, 'nombre' => $usuario->name];
        }

        $codigo = $usuario->carnet_codigo;

        return [
            'vigente' => true,
            'nombre' => $usuario->name,
            'cedula' => $usuario->cedula,
            'cargo' => $usuario->cargoGeneral(),
            // Lo mismo que el carnet: sin el correo ni la empresa
            'rh' => $usuario->rh,
            'eps' => $usuario->eps,
            'entidadArl' => $usuario->arl_entidad,
            // Las líneas de servicio que hace hoy, sin repetir
            'lineas' => $usuario->vigentes()->flatMap(fn (Asignacion $a) => $a->lineas->pluck('nombre'))->unique()->values()->all(),
            'foto' => $usuario->foto_path ? route('carnet.foto', ['codigo' => $codigo, 'v' => self::version($usuario->foto_path)]) : null,
            'arl' => $usuario->arl_path ? [
                'url' => route('carnet.arl', ['codigo' => $codigo, 'v' => self::version($usuario->arl_path)]),
                'pdf' => self::esPdf($usuario->arl_path),
                'subida' => $usuario->arl_subida_en?->toIso8601String(),
            ] : null,
        ];
    }

    /**
     * Qué asignaciones de la persona ve quien mira: la persona y quien lo ve todo, todas; quien gestiona una parte, las
     * de lo que gestiona (no se entera de las otras empresas donde trabaja la persona ni de lo que hace allí).
     *
     * @return Closure(Asignacion): bool
     */
    private static function queVe(User $usuario, ?User $visor): Closure
    {
        $veTodo = $visor === null || $visor->is($usuario) || $visor->sinLimites();

        return fn (Asignacion $a) => $veTodo || $visor->veAsignacion($a);
    }

    /**
     * Sus asignaciones vigentes: empresa (o toda la línea), sede, sucursal, líneas y fin. Todas cuentan para el carnet
     * (sus líneas), pero el lugar solo va si quien mira ve esa asignación.
     *
     * @param  Closure(Asignacion): bool  $ve
     * @return list<array{empresa: string|null, sede: string|null, sucursal: string|null, lineas: list<string>, hasta: string|null}>
     */
    private static function asignaciones(User $usuario, Closure $ve): array
    {
        return $usuario->vigentes()->map(function (Asignacion $a) use ($ve) {
            $suya = $ve($a);

            return [
                'empresa' => $suya ? $a->empresa?->nombre : null,
                'sede' => $suya ? $a->sede?->nombre : null,
                'sucursal' => $suya ? $a->sucursal?->nombre : null,
                'lineas' => $a->lineas->pluck('nombre')->all(),
                'hasta' => $a->fecha_fin?->toDateString(),
            ];
        })->values()->all();
    }

    /**
     * El cargo del carnet: el de cada lugar donde trabaja hoy que quien mira ve (el de la asignación o, si no tiene, el
     * suyo), sin repetir. Quien coordina en una empresa y es auxiliar en otra lleva los dos ("Coordinadora · Auxiliar
     * logística") en su propio carnet; quien gestiona solo una de ellas ve el de la suya. Sin ninguno, su cargo general
     * (o su rol, si no tiene uno escrito: usuarios de antes de que fuera obligatorio; `tieneCargo` avisa que falta).
     *
     * @param  EloquentCollection<int, Asignacion>  $asignaciones
     * @return array{cargo: string, tieneCargo: bool}
     */
    private static function cargo(User $usuario, EloquentCollection $asignaciones): array
    {
        $cargos = $asignaciones->map(fn (Asignacion $a) => $a->cargoEfectivo($usuario))->unique()->values();

        return [
            'cargo' => $cargos->isEmpty() ? $usuario->cargoGeneral() : $cargos->implode(' · '),
            'tieneCargo' => filled($usuario->cargo) || ($asignaciones->isNotEmpty() && $asignaciones->every(fn (Asignacion $a) => filled($a->cargo))),
        ];
    }

    /** La versión en la dirección evita que el navegador muestre el archivo anterior tras reemplazarlo. */
    public static function version(?string $ruta): string
    {
        return substr(md5((string) $ruta), 0, 8);
    }

    public static function esPdf(?string $ruta): bool
    {
        return Str::lower(pathinfo((string) $ruta, PATHINFO_EXTENSION)) === 'pdf';
    }

    public static function respuestaFoto(User $usuario): StreamedResponse
    {
        return self::respuestaArchivo($usuario->foto_path, 'foto-'.Str::slug($usuario->name));
    }

    public static function respuestaArl(User $usuario): StreamedResponse
    {
        return self::respuestaArchivo($usuario->arl_path, 'arl-'.Str::slug($usuario->name));
    }

    /** Un archivo privado (nunca tiene dirección pública): se abre en el navegador, sin indexarse. */
    private static function respuestaArchivo(?string $ruta, string $nombre): StreamedResponse
    {
        abort_unless($ruta && Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, $nombre.'.'.pathinfo($ruta, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
