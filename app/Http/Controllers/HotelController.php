<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AplicaFiltrosListado;
use App\Http\Controllers\Concerns\RechazaCambioDePk;
use App\Http\Controllers\Concerns\SyncRedesSociales;
use App\Http\Resources\HotelAdminResource;
use App\Http\Resources\HotelPublicResource;
use App\Models\DireccionGoogle;
use App\Models\Foto;
use App\Models\Hotel;
use App\Services\FotoStorageService;
use App\Services\PortadaService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class HotelController extends Controller
{
    use AplicaFiltrosListado;
    use RechazaCambioDePk;
    use SyncRedesSociales;

    protected $fotos;

    public function __construct(FotoStorageService $fotos)
    {
        $this->fotos = $fotos;
    }

    public function getAllHoteles(Request $request)
    {
        // Vitrina pública: solo visibles, campos mínimos y paginado anti-scraping.
        // Filtros: ?search= (nombre). Orden: ?sort=-calificacion_salud,nombre
        // (alias ?ordering=), siempre antes del paginate().
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $query = Hotel::select([
            'id_hotel', 'nombre', 'celular', 'calificacion_salud', 'is_visible', 'id_direccion',
        ])
            ->where('is_visible', true)
            ->with([
                'direccion:id_direccion,direccion',
                'fotos:id_foto,url_foto,is_portada,id_hotel',
                'redesSociales:id_redes_sociales,nombre',
            ]);

        $this->aplicarBusqueda($query, $request, ['nombre']);
        $this->aplicarOrdenamiento($query, $request, ['calificacion_salud', 'nombre', 'id_hotel']);

        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => HotelPublicResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function getHotelesDestacados(Request $request)
    {
        // Ranking público para la vitrina: mejores calificacion_salud primero,
        // nulos al final, solo visibles. ?per_page= (default 8, tope 50).
        $perPage = min(max((int) $request->query('per_page', 8), 1), 50);

        $query = Hotel::select([
            'id_hotel', 'nombre', 'celular', 'calificacion_salud', 'is_visible', 'id_direccion',
        ])
            ->where('is_visible', true)
            ->with([
                'direccion:id_direccion,direccion',
                'fotos:id_foto,url_foto,is_portada,id_hotel',
                'redesSociales:id_redes_sociales,nombre',
            ]);

        $this->aplicarBusqueda($query, $request, ['nombre']);

        $query->orderByRaw('calificacion_salud DESC NULLS LAST')
            ->orderBy('id_hotel', 'asc');

        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => HotelPublicResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function getAllHotelesAdmin(Request $request)
    {
        // Gestión admin: todos (visibles + ocultos), con contacto e is_visible para la columna Estado.
        // Filtros opcionales: ?is_visible= y ?search= (nombre). Orden: ?sort= (alias ?ordering=).
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $query = Hotel::select([
            'id_hotel', 'nombre', 'rnt', 'celular', 'correo', 'nombre_contacto',
            'calificacion_salud', 'is_visible', 'id_direccion',
        ])->with([
            'direccion:id_direccion,direccion',
            'fotos:id_foto,url_foto,is_portada,id_hotel',
        ]);

        if ($request->has('is_visible')) {
            $query->where('is_visible', filter_var($request->is_visible, FILTER_VALIDATE_BOOLEAN));
        }

        $this->aplicarBusqueda($query, $request, ['nombre']);
        $this->aplicarOrdenamiento($query, $request, ['calificacion_salud', 'nombre', 'id_hotel']);

        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => HotelAdminResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function getHotelById($id)
    {
        $hotel = Hotel::with(['direccion', 'fotos', 'redesSociales'])->find($id);

        if (! $hotel) {
            return response()->json(['success' => false, 'message' => 'Hotel no encontrado'], 404);
        }

        return response()->json(['success' => true, 'data' => $hotel]);
    }

    public function updateVisibility(Request $request, $id)
    {
        $hotel = Hotel::find($id);

        if (! $hotel) {
            return response()->json(['success' => false, 'message' => 'hotel no encontrado'], 404);
        }

        $validador = Validator::make($request->all(), [
            'is_visible' => 'required|boolean',
        ]);

        if ($validador->fails()) {
            return response()->json(['success' => false, 'message' => $validador->errors()->first(), 'errors' => $validador->errors()], 400);
        }

        try {
            // Se actualiza únicamente el campo de visibilidad
            $hotel->is_visible = $request->is_visible;
            $hotel->save();

            return response()->json([
                'success' => true,
                'message' => 'Visibilidad actualizada correctamente',
                'data' => [
                    'id_hotel' => $hotel->id_hotel,
                    'is_visible' => $hotel->is_visible,
                ],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar visibilidad: '.$e->getMessage(),
            ], 500);
        }
    }

    public function createHotel(Request $request)
    {
        // 1. Validación exhaustiva de los datos del Hotel
        $validador = Validator::make($request->all(), array_merge([
            'id_hotel' => ['required', 'string', 'max:15', Rule::unique(Hotel::class, 'id_hotel')],
            'nombre' => 'required|string|max:255',
            'direccion' => 'required|string',
            'latitud' => 'nullable|numeric',
            'longitud' => 'nullable|numeric',
            'rnt' => 'nullable|string|max:80',
            'celular' => 'nullable|integer',
            'correo' => ['nullable', 'email', 'max:150', Rule::unique(Hotel::class, 'correo')],
            'nombre_contacto' => 'nullable|string|max:150',
            'n_habitaciones_totales' => 'nullable|integer',
            'n_habitaciones_simples' => 'nullable|integer',
            'n_habitaciones_dobles' => 'nullable|integer',
            'n_habitaciones_suites' => 'nullable|integer',

            // Validaciones booleanas
            'petfriendly' => 'nullable|boolean',
            'acceso_discapacidad' => 'nullable|boolean',
            'parqueadero' => 'nullable|boolean',
            'restaurante' => 'nullable|boolean',
            'visita_inspeccion_turismo' => 'nullable|boolean',

            'calificacion_salud' => 'nullable|numeric',
            'observacion' => 'nullable|string',
            'is_visible' => 'nullable|boolean',

            // Fotos
            'fotos' => 'sometimes|array',
            'fotos.*' => 'image|mimes:jpeg,png,jpg,webp|max:10240',
        ], $this->reglasRedesSociales()));

        if ($validador->fails()) {
            return response()->json(['success' => false, 'message' => $validador->errors()->first(), 'errors' => $validador->errors()], 400);
        }

        $fotosGuardadas = [];

        try {
            DB::beginTransaction();

            // Crear la ubicación geográfica
            $direccion = DireccionGoogle::create([
                'direccion' => $request->direccion,
                'latitud' => $request->latitud,
                'longitud' => $request->longitud,
            ]);

            // Crear el Hotel
            $hotel = Hotel::create([
                'id_hotel' => $request->id_hotel,
                'nombre' => $request->nombre,
                'rnt' => $request->rnt,
                'celular' => $request->celular,
                'correo' => $request->correo,
                'nombre_contacto' => $request->nombre_contacto,
                'n_habitaciones_totales' => $request->n_habitaciones_totales,
                'n_habitaciones_simples' => $request->n_habitaciones_simples,
                'n_habitaciones_dobles' => $request->n_habitaciones_dobles,
                'n_habitaciones_suites' => $request->n_habitaciones_suites,

                // Convertimos los valores a booleanos estrictos en PHP por seguridad antes de insertarlos
                'petfriendly' => filter_var($request->petfriendly, FILTER_VALIDATE_BOOLEAN),
                'acceso_discapacidad' => filter_var($request->acceso_discapacidad, FILTER_VALIDATE_BOOLEAN),
                'parqueadero' => filter_var($request->parqueadero, FILTER_VALIDATE_BOOLEAN),
                'restaurante' => filter_var($request->restaurante, FILTER_VALIDATE_BOOLEAN),
                'visita_inspeccion_turismo' => filter_var($request->visita_inspeccion_turismo, FILTER_VALIDATE_BOOLEAN),

                'calificacion_salud' => $request->calificacion_salud,
                'observacion' => $request->observacion,
                'is_visible' => filter_var($request->is_visible, FILTER_VALIDATE_BOOLEAN),
                'id_direccion' => $direccion->id_direccion,
            ]);

            // Redes sociales del hotel (pivote hotel_redes_sociales)
            $this->syncRedesSociales(
                'culturayturismo.hotel_redes_sociales',
                'id_hotel',
                $hotel->id_hotel,
                $request->input('redes_sociales')
            );

            // Procesar y guardar las fotos en el almacenamiento local
            if ($request->hasFile('fotos')) {
                foreach ($request->file('fotos') as $index => $archivo) {
                    $rutaFoto = $this->fotos->guardar($archivo, 'hoteles', 'hotel_'.$hotel->id_hotel);
                    $fotosGuardadas[] = $rutaFoto;

                    Foto::create([
                        'url_foto' => $rutaFoto,
                        'is_portada' => $index === 0,
                        'id_hotel' => $hotel->id_hotel,
                    ]);
                }
            }

            DB::commit();

            $hotel->load(['direccion', 'fotos', 'redesSociales']);

            return response()->json([
                'success' => true,
                'message' => 'Hotel registrado exitosamente',
                'data' => $hotel,
            ], 201);
        } catch (Exception $e) {
            $revertirFotos = DB::transactionLevel() > 0;
            DB::rollBack();
            if ($revertirFotos) {
                foreach ($fotosGuardadas as $urlFoto) {
                    $this->fotos->eliminar($urlFoto);
                }
            }

            return response()->json([
                'success' => false,
                'message' => 'Error al registrar el hotel: '.$e->getMessage(),
            ], 500);
        }
    }

    public function updateHotel(Request $request, $id)
    {
        $hotel = Hotel::with(['direccion', 'fotos', 'redesSociales'])->find($id);

        if (! $hotel) {
            return response()->json(['success' => false, 'message' => 'Hotel no encontrado'], 404);
        }

        // El ID es la PK inmutable: el front puede reenviarlo si coincide con la URL.
        if ($respuesta = $this->rechazarCambioDePk($request, 'id_hotel', $id)) {
            return $respuesta;
        }

        $validador = Validator::make($request->all(), array_merge([
            'nombre' => 'sometimes|string|max:255',
            'direccion' => 'sometimes|string',
            'latitud' => 'nullable|numeric',
            'longitud' => 'nullable|numeric',
            'rnt' => 'nullable|string|max:80',
            'celular' => 'nullable|integer',
            'correo' => ['nullable', 'email', 'max:150', Rule::unique(Hotel::class, 'correo')->ignore($id, 'id_hotel')],
            'nombre_contacto' => 'nullable|string|max:150',
            'n_habitaciones_totales' => 'nullable|integer',
            'n_habitaciones_simples' => 'nullable|integer',
            'n_habitaciones_dobles' => 'nullable|integer',
            'n_habitaciones_suites' => 'nullable|integer',

            // Booleanos
            'petfriendly' => 'nullable|boolean',
            'acceso_discapacidad' => 'nullable|boolean',
            'parqueadero' => 'nullable|boolean',
            'restaurante' => 'nullable|boolean',
            'visita_inspeccion_turismo' => 'nullable|boolean',

            'calificacion_salud' => 'nullable|numeric',
            'observacion' => 'nullable|string',
            'is_visible' => 'nullable|boolean',

            // Fotos
            'nuevas_fotos' => 'sometimes|array',
            'nuevas_fotos.*' => 'image|mimes:jpeg,png,jpg,webp|max:10240',
            'fotos_a_eliminar' => 'sometimes|array',
            'fotos_a_eliminar.*' => 'integer',
            'id_foto_portada' => 'nullable|integer', // ID de foto existente que será la portada
        ], $this->reglasRedesSociales()));

        if ($validador->fails()) {
            return response()->json(['success' => false, 'message' => $validador->errors()->first(), 'errors' => $validador->errors()], 400);
        }

        // La portada debe ser una foto existente de este hotel y no puede
        // eliminarse en la misma petición (se valida antes de abrir la transacción).
        if ($request->filled('id_foto_portada')) {
            $aEliminar = array_map('intval', (array) $request->input('fotos_a_eliminar', []));
            if (in_array((int) $request->input('id_foto_portada'), $aEliminar, true)) {
                return response()->json(['success' => false, 'message' => 'La foto elegida como portada no puede eliminarse en la misma petición'], 422);
            }
            $portadaPertenece = Foto::where('id_foto', $request->input('id_foto_portada'))
                ->where('id_hotel', $id)
                ->exists();
            if (! $portadaPertenece) {
                return response()->json(['success' => false, 'message' => 'La foto elegida como portada no pertenece a este hotel'], 422);
            }
        }

        $fotosGuardadas = [];

        try {
            DB::beginTransaction();

            // Actualizar Dirección
            if ($request->hasAny(['direccion', 'latitud', 'longitud'])) {
                $hotel->direccion->update($request->only([
                    'direccion',
                    'latitud',
                    'longitud',
                ]));
            }

            // Preparar y actualizar datos del Hotel
            $datosHotel = $request->only([
                'nombre',
                'rnt',
                'celular',
                'correo',
                'nombre_contacto',
                'n_habitaciones_totales',
                'n_habitaciones_simples',
                'n_habitaciones_dobles',
                'n_habitaciones_suites',
                'calificacion_salud',
                'observacion',
            ]);

            // Rutina para convertir booleanos de forma segura si vienen en el request
            $camposBooleanos = ['petfriendly', 'acceso_discapacidad', 'parqueadero', 'restaurante', 'visita_inspeccion_turismo', 'is_visible'];
            foreach ($camposBooleanos as $campo) {
                if ($request->has($campo)) {
                    $datosHotel[$campo] = filter_var($request->$campo, FILTER_VALIDATE_BOOLEAN);
                }
            }

            $hotel->update($datosHotel);

            // Reemplazar redes sociales si se enviaron
            if ($request->has('redes_sociales')) {
                $this->syncRedesSociales(
                    'culturayturismo.hotel_redes_sociales',
                    'id_hotel',
                    $id,
                    $request->input('redes_sociales')
                );
            }

            // Eliminar fotos especificadas
            if ($request->has('fotos_a_eliminar')) {
                $fotosAEliminar = Foto::whereIn('id_foto', $request->fotos_a_eliminar)
                    ->where('id_hotel', $id)
                    ->get();

                foreach ($fotosAEliminar as $foto) {
                    $this->fotos->eliminar($foto->url_foto);
                    $foto->delete();
                }
            }

            // Subir nuevas fotos
            if ($request->hasFile('nuevas_fotos')) {
                foreach ($request->file('nuevas_fotos') as $archivo) {
                    $rutaFoto = $this->fotos->guardar($archivo, 'hoteles', 'hotel_'.$id);
                    $fotosGuardadas[] = $rutaFoto;

                    Foto::create([
                        'url_foto' => $rutaFoto,
                        'is_portada' => false,
                        'id_hotel' => $id,
                    ]);
                }
            }

            // Portada: se marca la elegida o se garantiza una si quedó sin ninguna
            // (ej. se eliminó la portada anterior).
            $portadas = app(PortadaService::class);
            if ($request->filled('id_foto_portada')) {
                $portadas->asignar('id_hotel', $id, (int) $request->input('id_foto_portada'));
            } else {
                $portadas->asegurar('id_hotel', $id);
            }

            DB::commit();

            $hotel->load(['direccion', 'fotos', 'redesSociales']);

            return response()->json([
                'success' => true,
                'message' => 'Hotel actualizado correctamente',
                'data' => $hotel,
            ]);
        } catch (Exception $e) {
            $revertirFotos = DB::transactionLevel() > 0;
            DB::rollBack();
            if ($revertirFotos) {
                foreach ($fotosGuardadas as $urlFoto) {
                    $this->fotos->eliminar($urlFoto);
                }
            }

            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el hotel: '.$e->getMessage(),
            ], 500);
        }
    }

    public function deleteHotel($id)
    {
        $hotel = Hotel::with('fotos')->find($id);

        if (! $hotel) {
            return response()->json(['success' => false, 'message' => 'Hotel no encontrado'], 404);
        }

        try {
            DB::beginTransaction();

            // Borrar fotos del almacenamiento local
            foreach ($hotel->fotos as $foto) {
                $this->fotos->eliminar($foto->url_foto);
            }

            $idDireccion = $hotel->id_direccion;

            // Borrar Hotel (fotos y redes sociales se eliminan en cascada)
            $hotel->delete();

            // Borrar Dirección asociada
            DireccionGoogle::where('id_direccion', $idDireccion)->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Hotel y sus imágenes eliminados correctamente',
            ]);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar el hotel: '.$e->getMessage(),
            ], 500);
        }
    }
}
