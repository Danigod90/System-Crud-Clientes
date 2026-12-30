<?php

namespace App\Http\Controllers\Secretaria;

use App\Http\Controllers\Controller;
use App\Models\EntradaConNota;
use App\Models\Asesor;
use Illuminate\Http\Request;

class EntradaConNotaController extends Controller
{
    /**
     * Búsqueda en vivo para el modal "Log de Urgencia": organizaciones con
     * asunto_log activo y todavía no entregadas (sin importar si también
     * tienen asunto_tec — ese es justo el caso que este botón resuelve).
     */
    public function buscarLogUrgencia(Request $request)
    {
        $q      = trim((string) $request->get('q', ''));
        $asesor = trim((string) $request->get('asesor', ''));

        $entradas = EntradaConNota::where('asunto_log', true)
            ->where(fn($s) => $s->whereNull('eleccion_suspendida')->orWhere('eleccion_suspendida', false))
            // También se descartan las ya entregadas por otro camino (ej.
            // "Entregar" en Gestión de Log), que marcan log_estado pero no
            // log_impreso_at.
            ->where(fn($s) => $s->whereNull('log_estado')->orWhere('log_estado', 'pendiente'))
            ->when($q !== '', fn($query) =>
                $query->where(function ($sub) use ($q) {
                    $sub->where('nombre_organizacion', 'like', '%' . $q . '%')
                        ->orWhere('codigo_org', 'like', '%' . $q . '%');
                })
            )
            ->when($asesor !== '', fn($query) =>
                $query->where('asesor_asignado', $asesor)
            )
            ->with('detalleTecnico')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(20)
            ->get();

        // Cantidades a precargar (todavía no entregadas): si la org tiene
        // técnica y el asesor ya cargó cuartos/urnas/tintas en los datos
        // técnicos (mat_final_*), se usan esas; si no, las de logística
        // (log_*, que cargó Secretaría o quedaron en 0).
        $cantidad = function ($e, string $campoTec, string $campoLog): int {
            $deTec = $e->asunto_tec ? $e->detalleTecnico?->{$campoTec} : null;
            return (int) ($deTec ?? $e->{$campoLog} ?? 0);
        };

        $resultados = $entradas->map(fn($e) => [
            'id'                  => $e->id,
            'nombre_organizacion' => $e->nombre_organizacion,
            'codigo_org'          => $e->codigo_org,
            'asesor_asignado'     => $e->asesor_asignado ?? '—',
            'fecha_eleccion'      => $e->fecha_eleccion?->format('d/m/Y') ?? '—',
            'fecha_entrada'       => $e->created_at?->format('d/m/Y') ?? '—',
            'asunto_texto'        => $e->asunto_texto,
            'log_urnas'           => $cantidad($e, 'mat_final_urnas', 'log_urnas'),
            'log_cuartos'         => $cantidad($e, 'mat_final_cuartos', 'log_cuartos'),
            'log_tintas'          => $cantidad($e, 'mat_final_tintas', 'log_tintas'),
            'tiene_tec'           => (bool) $e->asunto_tec,
            'tec_realizado'       => (bool) $e->detalleTecnico?->tec_realizado,
        ]);

        return response()->json($resultados);
    }

    /**
     * Corrige SOLO las cantidades (urnas/cuartos/tintas) de un log ya entregado
     * y devuelve el recibo de reimpresión. No toca fecha, funcionario ni datos
     * de quien retiró, y no genera registros ni notificaciones nuevas.
     */
    public function actualizarCantidadesLog(Request $request, EntradaConNota $conNota)
    {
        abort_unless($conNota->logYaEntregado(), 404);

        $datos = $request->validate([
            'log_urnas'   => 'required|integer|min:0',
            'log_cuartos' => 'required|integer|min:0',
            'log_tintas'  => 'required|integer|min:0',
        ]);

        $conNota->update($datos);

        return app(\App\Http\Controllers\Secretaria\EntradaSinNotaController::class)
            ->reimprimirRecibo($conNota->id);
    }

    /**
     * Datos para reabrir el popup de Log de Urgencia en modo "Reimprimir":
     * cantidades y datos de quien retiró, tal como quedaron guardados.
     */
    public function datosLogUrgencia(EntradaConNota $conNota)
    {
        return response()->json([
            'id'              => $conNota->id,
            'nombre'          => $conNota->nombre_organizacion,
            'log_urnas'       => (int) ($conNota->log_urnas ?? 0),
            'log_cuartos'     => (int) ($conNota->log_cuartos ?? 0),
            'log_tintas'      => (int) ($conNota->log_tintas ?? 0),
            'fecha_entrega'   => $conNota->fecha_entrega?->format('Y-m-d\TH:i'),
            'persona_retira'  => $conNota->persona_retira,
            'telefono_retira' => $conNota->telefono_retira,
        ]);
    }

    public function index(Request $request)
{
    $asesores = Asesor::orderBy('nombre')->get();

    $entradas = EntradaConNota::with(['user', 'charla'])
        ->when($request->organizacion, fn($q) =>
            $q->where(function($sub) use ($request) {
                $sub->where('nombre_organizacion', 'like', '%' . $request->organizacion . '%')
                    ->orWhere('codigo_org', 'like', '%' . $request->organizacion . '%');
            })
        )
        ->when($request->asesor, fn($q) =>
            $q->where('asesor_asignado', $request->asesor)
        )
        ->when($request->asunto, function($q) use ($request) {
            $asunto = $request->asunto;
            if (in_array($asunto, ['char_realizada', 'char_pendiente', 'char_suspendida', 'char_cancelada'])) {
                $estado = str_replace('char_', '', $asunto);
                $q->where('asunto_char', true)
                  ->whereHas('charla', fn($q) => $q->where('estado', $estado));
            } elseif ($asunto === 'char') {
                $q->where('asunto_char', true);
            } elseif ($asunto === 'log') {
                $q->where('asunto_log', true);
            } elseif ($asunto === 'tec') {
                $q->where('asunto_tec', true);
            } elseif ($asunto === 'tec_log') {
                $q->where(fn($s) => $s->where('asunto_tec', true)->orWhere('asunto_log', true));
            } elseif ($asunto === 'tec_pendiente') {
                $q->where('asunto_tec', true)
                  ->where(fn($q) => $q
                      ->whereHas('detalleTecnico', fn($q) => $q->where('tec_realizado', false))
                      ->orWhereDoesntHave('detalleTecnico')
                  );
            } elseif ($asunto === 'obs') {
                $q->where('asunto_obs', true);
            } elseif ($asunto === 'obs_pendiente') {
                $q->where('asunto_obs', true)
                  ->where(fn($q) => $q
                      ->whereHas('observador', fn($q) => $q->where('estado', 'pendiente'))
                      ->orWhereDoesntHave('observador')
                  );
                  } elseif ($asunto === 'inf') {
    $q->where('asunto_inf', true);
            } elseif ($asunto === 'suspendida') {
                $q->where('eleccion_suspendida', 1);
            }
        })
        ->when($request->eleccion, function($q) use ($request) {
            if ($request->eleccion === 'proxima') {
                $q->whereNotNull('fecha_eleccion')
                  ->where('fecha_eleccion', '>=', now())
                  ->where('fecha_eleccion', '<=', now()->addDays(30))
                  ->where('mostrar_en_ticker', true);
            } elseif ($request->eleccion === 'sin_fecha') {
                $q->whereNull('fecha_eleccion');
            }
        })
        ->when($request->mes_ingreso, fn($q) =>
            $q->whereYear('created_at', substr($request->mes_ingreso, 0, 4))
              ->whereMonth('created_at', substr($request->mes_ingreso, 5, 2))
        )
        ->when($request->mes_eleccion, fn($q) =>
            $q->whereYear('fecha_eleccion', substr($request->mes_eleccion, 0, 4))
              ->whereMonth('fecha_eleccion', substr($request->mes_eleccion, 5, 2))
        )
        ->latest()
        ->paginate(10)->withQueryString();

    $charlasPendientes = EntradaConNota::where('asunto_char', true)
        ->where(fn($q) => $q
            ->whereDoesntHave('charla')
            ->orWhereHas('charla', fn($q2) => $q2->whereIn('estado', ['pendiente', 'vencida']))
        )
        ->with('charlas')
        ->orderByRaw("COALESCE((SELECT CASE WHEN estado='vencida' THEN 10000000000 - UNIX_TIMESTAMP(fecha_hora) WHEN fecha_hora IS NULL THEN 20000000000 ELSE UNIX_TIMESTAMP(fecha_hora) END FROM charlas WHERE charlas.entrada_con_nota_id = entradas_con_nota.id ORDER BY CASE WHEN estado='vencida' THEN 1 WHEN fecha_hora IS NULL THEN 2 ELSE 0 END ASC, fecha_hora ASC LIMIT 1), 20000000000)")
        ->take(5)
        ->get();

    $observadoresPendientes = EntradaConNota::where('asunto_obs', true)
        ->where(fn($q) => $q
            ->whereDoesntHave('observador')
            ->orWhereHas('observador', fn($q2) => $q2->whereIn('estado', ['pendiente', 'vencida']))
        )
        ->with('observador')
        ->orderByRaw("COALESCE((SELECT CASE WHEN estado='vencida' THEN 10000000000 - UNIX_TIMESTAMP(fecha_hora) WHEN fecha_hora IS NULL THEN 20000000000 ELSE UNIX_TIMESTAMP(fecha_hora) END FROM observadores WHERE observadores.entrada_con_nota_id = entradas_con_nota.id ORDER BY CASE WHEN estado='vencida' THEN 1 WHEN fecha_hora IS NULL THEN 2 ELSE 0 END ASC, fecha_hora ASC LIMIT 1), 20000000000)")
        ->take(5)
        ->get();

    return view('secretaria.con_nota.index', compact('entradas', 'asesores', 'charlasPendientes', 'observadoresPendientes'));
}

    public function create()
    {
        $asesores = Asesor::orderBy('nombre')->get();
        $tipos = \App\Models\TipoOrganizacion::orderBy('nombre')->get();
        return view('secretaria.con_nota.create', compact('asesores', 'tipos'));
    }

   public function store(Request $request)
{
   $request->validate([
    'nombre_organizacion'    => 'required|string|max:255',
    'tipo_organizacion'      => 'required|string|max:255',
    'nombre_representante'   => 'required|string|max:255',
    'telefono_representante' => 'required|string|max:50',
    'fecha_eleccion'         => 'nullable|date',
    'asesor_asignado'        => 'required|string|max:255',
    'via_ingreso'            => 'required|in:correo,presencial',
    'asunto'                 => 'required|array|min:1',
    'asunto.*'               => 'in:char,log,tec,obs,inf',
    'direccion'              => 'nullable|string|max:255',
], [
    'asunto.required' => 'Elegí al menos un asunto.',
    'telefono_representante.required' => 'El teléfono del representante es obligatorio.',
]);

    // El asunto "inf" (informativo) es excluyente: no puede combinarse con otros.
    if (in_array('inf', $request->asunto) && count($request->asunto) > 1) {
        return back()->withInput()->withErrors([
            'asunto' => 'El asunto "Informativo" no puede combinarse con otros asuntos. Desmarcá "Informativo" o los demás para continuar.',
        ]);
    }

    $entrada = EntradaConNota::create([
        'nombre_organizacion'    => $request->nombre_organizacion,
        'tipo_organizacion'      => $request->tipo_organizacion,
        'nombre_representante'   => $request->nombre_representante,
        'telefono_representante' => $request->telefono_representante,
        'fecha_eleccion'         => $request->fecha_eleccion,
        'asesor_asignado'        => $request->asesor_asignado,
        'via_ingreso'            => $request->via_ingreso,
        'asunto_char'            => in_array('char', $request->asunto),
        'asunto_log'             => in_array('log', $request->asunto),
        'asunto_tec'             => in_array('tec', $request->asunto),
        'log_urnas'              => in_array('log', $request->asunto) ? (int)$request->log_urnas : 0,
        'log_cuartos'            => in_array('log', $request->asunto) ? (int)$request->log_cuartos : 0,
        'log_tintas'             => in_array('log', $request->asunto) ? (int)$request->log_tintas : 0,
        'user_id'                => auth()->id(),
        'asunto_obs'             => in_array('obs', $request->asunto),
        'asunto_inf'             => in_array('inf', $request->asunto),
        'direccion'              => $request->direccion,
    ]);
    // Enviar WhatsApp al asesor asignado
$asesor = \App\Models\Asesor::whereRaw("CONCAT(nombre, ' ', apellido) = ?", [$request->asesor_asignado])->first();
if ($asesor && $asesor->telefono) {
    $whatsapp = new \App\Services\WhatsAppService();
    $asuntos = collect([
        in_array('char', $request->asunto) ? 'Charla' : null,
        in_array('log', $request->asunto)  ? 'Logística' : null,
        in_array('tec', $request->asunto)  ? 'Técnica' : null,
        in_array('obs', $request->asunto)  ? 'Observador' : null,
        in_array('inf', $request->asunto)  ? 'Informativo' : null,
    ])->filter()->implode(', ');

    $whatsapp->enviar(
        $asesor->telefono,
        "📋 *Nueva entrada asignada*\n" .
        "🏢 *Organización:* {$request->nombre_organizacion}\n" .
        "📌 *Asunto:* {$asuntos}\n" .
        "📅 *Fecha elección:* " . ($request->fecha_eleccion ?? 'Sin fecha') . "\n\n" .
        "_Sistema de Gestión Electoral_"
    );
}
// Notificaciones según rol
if (auth()->user()->hasRole('Asesor')) {
    $secretarias = \App\Models\User::role('Secretaria Con Nota')->get();
    foreach ($secretarias as $secretaria) {
        $secretaria->notify(new \App\Notifications\TrabajoPendienteNotification(
            'Nueva entrada: ' . $request->nombre_organizacion . ' cargada por ' . auth()->user()->name,
            'Mesa de Entrada',
            $entrada->id
        ));
        \App\Services\NotificationPruner::prune($secretaria);
    }
    return redirect()->route('asesor.organizacion.edit', $entrada)
        ->with('success', 'Mesa de entrada registrada correctamente.');
} else {
    $asesor = \App\Models\Asesor::whereRaw("CONCAT(nombre, ' ', apellido) = ?", [$request->asesor_asignado])->first();
    if ($asesor && $asesor->user_id) {
        $usuario = \App\Models\User::find($asesor->user_id);
        $usuario?->notify(new \App\Notifications\TrabajoPendienteNotification(
            'Nueva entrada asignada: ' . $request->nombre_organizacion,
            'Mis Organizaciones',
            $entrada->id
        ));
        if ($usuario) {
            \App\Services\NotificationPruner::prune($usuario);
        }
    }

    // Notificar al Supervisor
    $supervisores = \App\Models\User::role('Supervisor')->get();
    foreach ($supervisores as $supervisor) {
        $supervisor->notify(new \App\Notifications\TrabajoPendienteNotification(
            'Nueva entrada: ' . $request->nombre_organizacion,
            'Mis Organizaciones',
            $entrada->id
        ));
        \App\Services\NotificationPruner::prune($supervisor);
    }

    return redirect()->route('secretaria.con-nota.show', $entrada)
        ->with('success', 'Mesa de entrada registrada correctamente.');
}
}
    public function show(EntradaConNota $conNota)
{
    $conNota->load(['charlas', 'charla', 'detalleTecnico', 'observador', 'documentos.user']);

    $charlasPendientes = EntradaConNota::where('asunto_char', true)
        ->where(fn($q) => $q
            ->whereDoesntHave('charla')
            ->orWhereHas('charla', fn($q2) => $q2->whereIn('estado', ['pendiente', 'vencida']))
        )
        ->with('charlas')
        ->orderByRaw("COALESCE((SELECT CASE WHEN estado='vencida' THEN 10000000000 - UNIX_TIMESTAMP(fecha_hora) WHEN fecha_hora IS NULL THEN 20000000000 ELSE UNIX_TIMESTAMP(fecha_hora) END FROM charlas WHERE charlas.entrada_con_nota_id = entradas_con_nota.id ORDER BY CASE WHEN estado='vencida' THEN 1 WHEN fecha_hora IS NULL THEN 2 ELSE 0 END ASC, fecha_hora ASC LIMIT 1), 20000000000)")
        ->take(5)
        ->get();

    $observadoresPendientes = EntradaConNota::where('asunto_obs', true)
        ->where(fn($q) => $q
            ->whereDoesntHave('observador')
            ->orWhereHas('observador', fn($q2) => $q2->whereIn('estado', ['pendiente', 'vencida']))
        )
        ->with('observador')
        ->orderByRaw("COALESCE((SELECT CASE WHEN estado='vencida' THEN 10000000000 - UNIX_TIMESTAMP(fecha_hora) WHEN fecha_hora IS NULL THEN 20000000000 ELSE UNIX_TIMESTAMP(fecha_hora) END FROM observadores WHERE observadores.entrada_con_nota_id = entradas_con_nota.id ORDER BY CASE WHEN estado='vencida' THEN 1 WHEN fecha_hora IS NULL THEN 2 ELSE 0 END ASC, fecha_hora ASC LIMIT 1), 20000000000)")
        ->take(5)
        ->get();

    return view('secretaria.con_nota.show', compact('conNota', 'charlasPendientes', 'observadoresPendientes'));
}

    public function edit(EntradaConNota $conNota)
    {
        $asesores = Asesor::orderBy('nombre')->get();
        $tipos = \App\Models\TipoOrganizacion::orderBy('nombre')->get();
        return view('secretaria.con_nota.edit', compact('conNota', 'asesores', 'tipos'));
    }

    public function update(Request $request, EntradaConNota $conNota)
{
    $request->validate([
        'nombre_organizacion'    => 'required|string|max:255',
        'tipo_organizacion'      => 'required|string|max:255',
        'nombre_representante'   => 'required|string|max:255',
        'telefono_representante' => 'nullable|string|max:50',
        'fecha_eleccion'         => 'nullable|date',
        'asesor_asignado'        => 'required|string|max:255',
        'via_ingreso'            => 'required|in:correo,presencial',
        'asunto'                 => 'required|array|min:1',
        'asunto.*'               => 'in:char,log,tec,obs,inf',
        'direccion'              => 'nullable|string|max:255',
    ], [
        'asunto.required' => 'Elegí al menos un asunto.',
    ]);

    // El asunto "inf" (informativo) es excluyente: no puede combinarse con otros.
    if (in_array('inf', $request->asunto) && count($request->asunto) > 1) {
        return back()->withInput()->withErrors([
            'asunto' => 'El asunto "Informativo" no puede combinarse con otros asuntos. Desmarcá "Informativo" o los demás para continuar.',
        ]);
    }

    $asesorAnterior = $conNota->asesor_asignado;

    $conNota->update([
        'nombre_organizacion'    => $request->nombre_organizacion,
        'tipo_organizacion'      => $request->tipo_organizacion,
        'nombre_representante'   => $request->nombre_representante,
        'telefono_representante' => $request->telefono_representante,
        'fecha_eleccion'         => $request->fecha_eleccion,
        'asesor_asignado'        => $request->asesor_asignado,
        'via_ingreso'            => $request->via_ingreso,
        'asunto_char'            => in_array('char', $request->asunto ?? []),
        'asunto_log'             => in_array('log', $request->asunto ?? []),
        'asunto_tec'             => in_array('tec', $request->asunto ?? []),
        // Las cantidades de logística ya no se cargan en este formulario: se
        // cargan al momento de imprimir (popup de "Imprimir Logística"/"Entrega
        // de Log"). Si no vienen en el request, se conserva lo que ya había
        // en vez de resetear a 0.
        'log_urnas'              => $request->filled('log_urnas')   ? (int) $request->log_urnas   : $conNota->log_urnas,
        'log_cuartos'            => $request->filled('log_cuartos') ? (int) $request->log_cuartos : $conNota->log_cuartos,
        'log_tintas'             => $request->filled('log_tintas')  ? (int) $request->log_tintas  : $conNota->log_tintas,
        'asunto_obs'             => in_array('obs', $request->asunto ?? []),
        'asunto_inf'             => in_array('inf', $request->asunto ?? []),
        'direccion'             => $request->direccion,
    ]);

    // Avisar por WhatsApp solo si el asesor asignado cambió
    if ($asesorAnterior !== $request->asesor_asignado) {
        $asesor = \App\Models\Asesor::whereRaw("CONCAT(nombre, ' ', apellido) = ?", [$request->asesor_asignado])->first();
        if ($asesor && $asesor->telefono) {
            $whatsapp = new \App\Services\WhatsAppService();
            $asuntos = collect([
                in_array('char', $request->asunto ?? []) ? 'Charla' : null,
                in_array('log', $request->asunto ?? [])  ? 'Logística' : null,
                in_array('tec', $request->asunto ?? [])  ? 'Técnica' : null,
                in_array('obs', $request->asunto ?? [])  ? 'Observador' : null,
            ])->filter()->implode(', ');

            $whatsapp->enviar(
                $asesor->telefono,
                "📋 *Organización reasignada a vos*\n" .
                "🏢 *Organización:* {$request->nombre_organizacion}\n" .
                "📌 *Asunto:* {$asuntos}\n" .
                "📅 *Fecha elección:* " . ($request->fecha_eleccion ?? 'Sin fecha') . "\n\n" .
                "_Sistema de Gestión Electoral_"
            );
        }
    }

   if ($request->from === 'asesor') {
    return redirect()->route('asesor.organizacion.edit', $conNota->id)
        ->with('success', 'Entrada actualizada correctamente.');
}

return redirect()->route('secretaria.con-nota.show', ['conNota' => $conNota, 'volver' => $request->volver])
    ->with('success', 'Entrada actualizada correctamente.');
}

    public function destroy(EntradaConNota $conNota)
    {
        $nombre = $conNota->nombre_organizacion;
        $codigo = $conNota->codigo_org;
        $quienBorra = auth()->user();

        // Borrado suave: la fila queda oculta en todo el sistema, pero no
        // desaparece de la base — un admin la puede ver y restaurar desde
        // la Papelera. Guardamos quién la borró antes de que el soft-delete
        // marque deleted_at.
        $conNota->update(['eliminado_por_user_id' => $quienBorra?->id]);
        $conNota->delete();

        // Avisar a Secretaria Con Nota, que es quien maneja esta grilla día a
        // día (Admin no necesita el aviso, ya tiene la Papelera para revisar
        // cuando quiera). Se excluye a quien acaba de borrarla, por si la
        // borró la propia secretaria.
        $secretarias = \App\Models\User::role('Secretaria Con Nota')->get()
            ->reject(fn($u) => $u->id === $quienBorra?->id);
        foreach ($secretarias as $secretaria) {
            $secretaria->notify(new \App\Notifications\OrganizacionEliminadaNotification(
                ($quienBorra?->name ?? 'Alguien') . ' eliminó la organización ' . $codigo . ' — ' . $nombre,
                $conNota->id
            ));
        }

        return redirect()->route('secretaria.con-nota.index')
            ->with('error', 'Se elimino la entrada ' . $codigo . ' — ' . $nombre . '.');
    }

    public function entregarLog(EntradaConNota $conNota)
{
    $conNota->update(['log_estado' => 'entregada']);

    $asesor = \App\Models\Asesor::whereRaw("CONCAT(nombre, ' ', apellido) = ?", [$conNota->asesor_asignado])->first();

    \App\Models\EntradaSinNota::create([
    'numero_entrada'  => $conNota->codigo_org,
    'nombre_completo' => $conNota->nombre_organizacion,
    'tipo_charla'     => 'Materiales Entregados',
    'asesor_id'       => $asesor?->id,
    'user_id'         => auth()->id(),
    'fecha'           => now()->format('Y-m-d'),
]);

    return redirect()->route('secretaria.con-nota.show', $conNota)
        ->with('success', 'Logística entregada — ' . $conNota->codigo_org);
}
    public function toggleTicker(EntradaConNota $conNota)
{
    $conNota->update(['mostrar_en_ticker' => !$conNota->mostrar_en_ticker]);
    $conNota->refresh();
    return response()->json(['mostrar_en_ticker' => $conNota->mostrar_en_ticker]);
}
public function entregarTec(EntradaConNota $conNota)
{
    $conNota->update(['log_estado' => 'entregada']);

    $asesor = \App\Models\Asesor::whereRaw("CONCAT(nombre, ' ', apellido) = ?", [$conNota->asesor_asignado])->first();

    \App\Models\EntradaSinNota::create([
    'nombre_completo' => $conNota->nombre_organizacion,
    'tipo_charla'     => 'Materiales Entregados',
    'asesor_id'       => $asesor?->id,
    'user_id'         => auth()->id(),
]);

    return redirect()->back()->with('success', 'Marcado como entregado correctamente.');
}
public function exportPdf(Request $request)
{
    $entradas = EntradaConNota::with(['charla'])
        ->when($request->organizacion, fn($q) =>
            $q->where(function($sub) use ($request) {
                $sub->where('nombre_organizacion', 'like', '%' . $request->organizacion . '%')
                    ->orWhere('codigo_org', 'like', '%' . $request->organizacion . '%');
            })
        )
        ->when($request->asesor, fn($q) =>
            $q->where('asesor_asignado', $request->asesor)
        )
        ->when($request->asunto, function($q) use ($request) {
            $asunto = $request->asunto;
            if (in_array($asunto, ['char_realizada', 'char_pendiente', 'char_suspendida', 'char_cancelada'])) {
                $estado = str_replace('char_', '', $asunto);
                $q->where('asunto_char', true)
                  ->whereHas('charla', fn($q) => $q->where('estado', $estado));
            } elseif ($asunto === 'char') { $q->where('asunto_char', true); }
            elseif ($asunto === 'log')    { $q->where('asunto_log', true); }
            elseif ($asunto === 'tec')    { $q->where('asunto_tec', true); }
            elseif ($asunto === 'tec_log') { $q->where(fn($s) => $s->where('asunto_tec', true)->orWhere('asunto_log', true)); }
            elseif ($asunto === 'obs')    { $q->where('asunto_obs', true); }
            elseif ($asunto === 'inf')    { $q->where('asunto_inf', true); }
            elseif ($asunto === 'suspendida') { $q->where('eleccion_suspendida', 1); }

        })
        ->when($request->mes_ingreso, fn($q) =>
            $q->whereYear('created_at', substr($request->mes_ingreso, 0, 4))
              ->whereMonth('created_at', substr($request->mes_ingreso, 5, 2))
        )
        ->when($request->mes_eleccion, fn($q) =>
            $q->whereYear('fecha_eleccion', substr($request->mes_eleccion, 0, 4))
              ->whereMonth('fecha_eleccion', substr($request->mes_eleccion, 5, 2))
        )
        ->latest()
        ->get();

    $fecha      = now()->format('d/m/Y H:i');
    $logoPath   = public_path('images/logo.png');
    $logoBase64 = base64_encode(file_get_contents($logoPath));
    $logoSrc    = 'data:image/png;base64,' . $logoBase64;

    // Descripción del filtro activo
    $filtros = [];
    if ($request->organizacion) $filtros[] = 'Org: ' . $request->organizacion;
    if ($request->asesor)       $filtros[] = 'Asesor: ' . $request->asesor;
    if ($request->asunto)       $filtros[] = 'Asunto: ' . ($request->asunto === 'tec_log' ? 'TÉCNICA / LOGÍSTICA' : strtoupper($request->asunto));
    if ($request->mes_ingreso) {
    $meses = ['01'=>'Enero','02'=>'Febrero','03'=>'Marzo','04'=>'Abril','05'=>'Mayo','06'=>'Junio','07'=>'Julio','08'=>'Agosto','09'=>'Septiembre','10'=>'Octubre','11'=>'Noviembre','12'=>'Diciembre'];
    $partes = explode('-', $request->mes_ingreso);
    $filtros[] = 'Ingreso: ' . $partes[0] . '-' . ($meses[$partes[1]] ?? $partes[1]);
}
    if ($request->mes_eleccion) {
    $meses = ['01'=>'Enero','02'=>'Febrero','03'=>'Marzo','04'=>'Abril','05'=>'Mayo','06'=>'Junio','07'=>'Julio','08'=>'Agosto','09'=>'Septiembre','10'=>'Octubre','11'=>'Noviembre','12'=>'Diciembre'];
    $partes = explode('-', $request->mes_eleccion);
    $filtros[] = 'Elección: ' . $partes[0] . '-' . ($meses[$partes[1]] ?? $partes[1]);
}
    $filtroTexto = count($filtros) ? implode(' · ', $filtros) : 'Sin filtros — listado completo';

    $filas = '';
    foreach ($entradas as $e) {
       $asunto = $e->eleccion_suspendida
    ? 'Susp.'
    : collect([
        $e->asunto_char ? 'Char' : null,
        $e->asunto_log  ? 'Log'  : null,
        $e->asunto_tec  ? 'Tec'  : null,
        $e->asunto_obs  ? 'Obs'  : null,
        $e->asunto_inf  ? 'Inf'  : null,
    ])->filter()->implode(' · ');
        $filas .= '
        <tr>
            <td>' . htmlspecialchars($e->codigo_org) . '</td>
            <td>' . htmlspecialchars($e->nombre_organizacion) . '</td>
            <td>' . htmlspecialchars($e->asesor_asignado ?? '—') . '</td>
            <td style="text-align:center;">' . ($e->fecha_eleccion ? $e->fecha_eleccion->format('d/m/Y') : '—') . '</td>
            <td style="text-align:center;">' . $asunto . '</td>
        </tr>';
    }

    $html = '
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: Arial, sans-serif; font-size: 10px; color: #000; margin: 20px 30px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .header { display:flex; align-items:center; gap:12px; border-bottom:3px solid #1e3a5f; padding-bottom:8px; margin-bottom:10px; }
        .inst h1 { font-size:12px; font-weight:700; margin:0 0 2px; text-transform:uppercase; color:#1e3a5f; }
        .inst p  { font-size:8px; color:#555; margin:0; }
        .filtro  { font-size:9px; color:#555; margin-bottom:10px; border:1px solid #e5e7eb; padding:5px 8px; border-radius:4px; background:#f9fafb; }
        .total   { font-size:9px; font-weight:700; color:#1e3a5f; margin-bottom:8px; }
        table    { width:100%; border-collapse:collapse; }
       thead tr { background:#1e3a5f; color:#fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        thead th { padding:6px 8px; font-size:9px; text-align:left; text-transform:uppercase; letter-spacing:0.5px; }
        tbody tr:nth-child(even) { background:#f9fafb; }
        tbody td { padding:6px 8px; border-bottom:1px solid #e5e7eb; font-size:9px; }
        .footer  { margin-top:16px; font-size:8px; color:#aaa; text-align:right; }
    </style>
</head>
<body>
    <div class="header">
        <img src="' . $logoSrc . '" style="width:48px; height:48px;">
        <div class="inst">
            <h1>Dirección de Organizaciones Intermedias</h1>
            <p>Tribunal Superior de Justicia Electoral — República del Paraguay</p>
            <p>Avda. E. Ayala No. 2929 c/Pasaje Tembetary &nbsp;|&nbsp; Teléf. 6180452 &nbsp;|&nbsp; org.intermedias@gmail.com</p>
        </div>
    </div>

    <div class="filtro">Filtros aplicados: ' . $filtroTexto . '</div>
    <div class="total">Total de registros: ' . count($entradas) . '</div>

    <table>
        <thead>
            <tr>
                <th>Código</th>
                <th>Organización</th>
                <th>Asesor/a</th>
                <th style="text-align:center;">Fecha Elección</th>
                <th style="text-align:center;">Asunto</th>
            </tr>
        </thead>
        <tbody>
            ' . $filas . '
        </tbody>
    </table>

    <div class="footer">Generado el ' . $fecha . ' — Sistema de Gestión Electoral</div>
</body>
</html>';

   if (request()->expectsJson()) {
    return response()->json(['html' => $html]);
}

$dompdf = new \Dompdf\Dompdf();
$dompdf->loadHtml($html);
$dompdf->setPaper('letter', 'portrait');
$dompdf->render();

return new \Illuminate\Http\Response($dompdf->output(), 200, [
    'Content-Type'        => 'application/pdf',
    'Content-Disposition' => 'inline; filename="listado-con-nota-' . now()->format('Y-m-d') . '.pdf"',
]);
}
public function toggleSuspender(EntradaConNota $conNota)
{
    $suspendida = !$conNota->eleccion_suspendida;
    $conNota->update([
        'eleccion_suspendida'    => $suspendida,
        'eleccion_suspendida_at' => $suspendida ? now() : null,
    ]);
    return response()->json([
        'suspendida' => $suspendida,
        'fecha'      => $suspendida ? now()->format('d/m/Y H:i') : null,
    ]);
}
}
