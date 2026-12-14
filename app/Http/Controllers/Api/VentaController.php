<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Venta\AjustarAnticipoRequest;
use App\Http\Requests\Api\Venta\CambiarCompradorRequest;
use App\Http\Requests\Api\Venta\CancelVentaRequest;
use App\Http\Requests\Api\Venta\ChangeMoratoriumParametersRequest;
use App\Http\Requests\Api\Venta\StoreVentaRequest;
use App\Http\Requests\Api\Venta\UpdateVentaRequest;
use App\Http\Resources\Api\VentaResource;
use App\Models\Venta;
use App\Services\Api\AjusteAnticipoService;
use App\Services\Api\VentaService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class VentaController extends Controller
{
    public function __construct(
        private readonly VentaService $service
    ) {}

    /**
     * Get a listing of sales.
     *
     * Returns a paginated list of sales with filters for person, property, and state.
     */
    public function index(Request $request)
    {
        $paginator = $this->service->paginate($request->all());

        return ApiResponse::ok([
            'items' => VentaResource::collection($paginator),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'links' => $paginator->linkCollection(),
            ],
        ]);
    }

    /**
     * Store a newly created sale.
     *
     * Registers a property sale and automatically generates installments if "meses" is selected.
     */
    public function store(StoreVentaRequest $request)
    {
        $venta = $this->service->create($request->validated(), $request->user()->id);

        return ApiResponse::ok(
            new VentaResource($venta),
            'Venta registrada correctamente',
            HttpResponse::HTTP_CREATED
        );
    }

    /**
     * Genera el PDF del estado de cuenta de la venta.
     */
    public function estadoDeCuenta(Venta $venta): Response
    {
        $pdfContent = $this->service->generateEstadoCuenta($venta);

        $filename = 'estado_cuenta_'.($venta->folio ?: $venta->id).'.pdf';

        return response($pdfContent)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="'.$filename.'"');
    }

    /**
     * Display the specified sale.
     *
     * Shows detailed information about a sale, including its installments and their payment status.
     */
    public function show(Venta $venta)
    {
        $venta->calcularIntereses();
        return ApiResponse::ok(new VentaResource($this->service->find($venta)));
    }

    /**
     * Update the specified sale.
     */
    public function update(UpdateVentaRequest $request, Venta $venta)
    {
        $venta = $this->service->update($venta, $request->validated());

        return ApiResponse::ok(
            new VentaResource($venta),
            'Venta actualizada correctamente'
        );
    }

    /**
     * Marca una venta como escriturada.
     */
    public function escriturar(Request $request)
    {
        $validated = $request->validate([
            'venta_id' => ['required', 'exists:ventas,id'],
            'fecha_escrituracion' => ['nullable', 'date'],
        ]);

        $venta = Venta::findOrFail($validated['venta_id']);
        $venta = $this->service->escriturarVenta($venta, $validated['fecha_escrituracion'] ?? null);

        return ApiResponse::ok(
            new VentaResource($venta),
            'Venta escriturada correctamente'
        );
    }

    /**
     * Cancel a sale.
     *
     * Marks a sale as cancelled and records the user and reason for cancellation.
     */
    public function cancel(CancelVentaRequest $request, Venta $venta)
    {
        $venta = $this->service->cancel($venta, $request->comentario_cancelacion, $request->user()->id);

        return ApiResponse::ok(
            new VentaResource($venta),
            'Venta cancelada correctamente'
        );
    }

    /**
     * Change the buyer (comprador) of a sale.
     *
     * Updates the person_id and optionally the aval_id of the sale.
     */
    public function cambiarComprador(CambiarCompradorRequest $request, Venta $venta)
    {
        $venta = $this->service->cambiarComprador(
            $venta,
            $request->comprador_id,
            $request->aval_id,
        );

        return ApiResponse::ok(
            new VentaResource($venta),
            'Comprador actualizado correctamente'
        );
    }

    /**
     * See the details of the interest moratorium.
     *
     * 
     */
    public function detalleInteresMoratorio(Venta $venta)
    {
        $detalle = $this->service->detalleInteresMoratorio($venta);
        return ApiResponse::ok($detalle, 'Detalle de intereses moratorio');
    }

    /**
     * Adjust the down payment (anticipo) of a sale.
     *
     * Sets the anticipo amount and how much of it is paid, optionally how many
     * monthly installments are paid, and recalculates balances. With
     * `simular=true` it only returns the before/after preview without saving.
     */
    public function ajustarAnticipo(AjustarAnticipoRequest $request, Venta $venta, AjusteAnticipoService $ajustes)
    {
        $simular = $request->boolean('simular');

        $resultado = $ajustes->ajustar($venta, $request->validated(), $request->user(), $simular);

        return ApiResponse::ok(
            $resultado,
            $simular ? 'Vista previa del ajuste (no se guardó nada)' : 'Anticipo ajustado correctamente'
        );
    }

    /**
     * Change moratorium interest parameters for a sale.
     *
     * Updates intereses_porcentaje and intereses_dias_tregua, then recalculates interests and cache.
     */
    public function changeMoratoriumParameters(ChangeMoratoriumParametersRequest $request, Venta $venta)
    {
        $venta = $this->service->changeMoratoriumParameters($venta, $request->validated());

        return ApiResponse::ok(new VentaResource($venta), 'Parámetros de moratoria actualizados correctamente');
    }

    /**
     * Toggle interests for a sale.
     *
     * If active, deactivates and resets all interest amounts.
     * If inactive, activates and recalculates interests for overdue installments.
     */
    public function toggleIntereses(Venta $venta)
    {
        $venta = $this->service->toggleIntereses($venta);

        $mensaje = $venta->intereses_activo
            ? 'Intereses activados correctamente'
            : 'Intereses inactivados correctamente';

        return ApiResponse::ok(new VentaResource($venta), $mensaje);
    }
}
