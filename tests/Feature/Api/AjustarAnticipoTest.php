<?php

use App\Models\Letra;
use App\Models\PredioObservacion;
use App\Models\User;
use App\Models\Venta;
use App\Services\Api\PagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

/**
 * Contrato de 24 letras de 2,000 con anticipo de 3,500 (costo 51,500). El anticipo
 * se crea con el monto y saldo indicados; las mensualidades, todas pendientes.
 */
function ventaConAnticipo(float $montoAnticipo = 3500, float $saldoAnticipo = 3500): Venta
{
    $venta = Venta::factory()->create([
        'folio' => 'MZ16-L8',
        'costo_lote' => 51500,
        'enganche' => $montoAnticipo,
        'meses_a_pagar' => 24,
        'intereses_activo' => false,
    ]);

    $inicio = Carbon::parse('2026-01-10');

    $venta->letras()->create([
        'descripcion' => 'Anticipo',
        'monto' => $montoAnticipo,
        'saldo' => $saldoAnticipo,
        'consecutivo' => 0,
        'tipo' => 'anticipo',
        'estado' => $saldoAnticipo > 0 ? 'pendiente' : 'pagado',
        'fecha_vencimiento' => $inicio,
    ]);

    for ($i = 1; $i <= 24; $i++) {
        $venta->letras()->create([
            'descripcion' => "Letra {$i}",
            'monto' => 2000,
            'saldo' => 2000,
            'consecutivo' => $i,
            'tipo' => 'letra',
            'estado' => 'pendiente',
            'fecha_vencimiento' => $inicio->copy()->addMonths($i),
        ]);
    }

    $venta->calcularCache();

    return $venta->fresh();
}

function pagar(Venta $venta, float $monto, User $user): void
{
    app(PagoService::class)->create([
        'venta_id' => $venta->id,
        'monto' => $monto,
        'recibi' => $monto,
        'cambio' => 0,
        'metodo_pago' => 'efectivo',
    ], $user->id);
}

function letra(Venta $venta, int $consecutivo, string $tipo = 'letra'): Letra
{
    return $venta->letras()->where('tipo', $tipo)->where('consecutivo', $consecutivo)->firstOrFail();
}

it('reacomoda los pagos cuando el anticipo se registró incompleto', function () {
    $user = User::factory()->create();
    $venta = ventaConAnticipo();

    // Pagó 2,000 de anticipo y luego sus 3 letras (6,000): el sistema se lleva 1,500
    // al anticipo y la letra 3 queda con saldo, como le pasaba a Diana.
    pagar($venta, 2000, $user);
    pagar($venta, 6000, $user);

    expect((float) letra($venta, 3)->fresh()->saldo)->toBe(1500.0);

    $response = actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 3500,
        'letras_pagadas' => 3,
        'motivo' => 'El anticipo era de 3,500 y se pagó completo',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.aplicado', true)
        ->assertJsonPath('data.despues.letras_pagadas', 3)
        ->assertJsonPath('data.despues.primera_pendiente', 4);

    $anticipo = letra($venta, 0, 'anticipo')->fresh();
    expect((float) $anticipo->monto)->toBe(3500.0)
        ->and((float) $anticipo->saldo)->toBe(0.0)
        ->and($anticipo->estado)->toBe('pagado');

    expect(letra($venta, 3)->fresh()->estado)->toBe('pagado')
        ->and((float) letra($venta, 4)->fresh()->saldo)->toBe(2000.0);

    $venta->refresh();
    expect((float) $venta->enganche)->toBe(3500.0)
        ->and((float) $venta->saldo_venta)->toBe(42000.0)
        ->and($venta->proxima_letra_id)->toBe(letra($venta, 4)->id);

    expect(PredioObservacion::where('predio_id', $venta->predio_id)->latest('id')->value('observacion'))
        ->toContain('Ajuste de anticipo')
        ->toContain('$3,500.00');

    // El siguiente pago ya cae en la letra 4.
    pagar($venta, 2000, $user);
    expect(letra($venta, 4)->fresh()->estado)->toBe('pagado');
});

it('corrige un anticipo que se había bajado a 2,000 para que cuadrara', function () {
    $user = User::factory()->create();
    $venta = ventaConAnticipo(2000, 0);

    $venta->letras()->where('tipo', 'letra')->where('consecutivo', '<=', 3)
        ->update(['saldo' => 0, 'estado' => 'pagado']);
    $venta->update(['enganche' => 2000]);

    $response = actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 3500,
        'motivo' => 'Anticipo real de 3,500',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.despues.anticipo.monto', 3500)
        ->assertJsonPath('data.despues.anticipo.estado', 'pagado')
        ->assertJsonPath('data.despues.letras_pagadas', 3)
        ->assertJsonPath('data.despues.suma_letras', 51500);

    // No hay abonos en el sistema para el anticipo: se avisa que se toma como pagado fuera.
    expect($response->json('data.avisos.0'))->toContain('fuera del sistema');
});

it('la simulación no guarda nada', function () {
    $user = User::factory()->create();
    $venta = ventaConAnticipo(3500, 1500);

    $response = actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 3500,
        'letras_pagadas' => 3,
        'motivo' => 'prueba',
        'simular' => true,
    ]);

    $response->assertOk()
        ->assertJsonPath('data.aplicado', false)
        ->assertJsonPath('data.antes.anticipo.saldo', 1500)
        ->assertJsonPath('data.despues.anticipo.saldo', 0)
        ->assertJsonPath('data.despues.letras_pagadas', 3);

    expect((float) letra($venta, 0, 'anticipo')->fresh()->saldo)->toBe(1500.0)
        ->and(letra($venta, 1)->fresh()->estado)->toBe('pendiente')
        ->and(PredioObservacion::count())->toBe(0);
});

it('rechaza datos que no cuadran', function () {
    $user = User::factory()->create();
    $venta = ventaConAnticipo();

    actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 4000,
        'motivo' => 'x',
    ])->assertStatus(422)->assertJsonValidationErrors('anticipo_pagado');

    actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 3500,
        'letras_pagadas' => 30,
        'motivo' => 'x',
    ])->assertStatus(422)->assertJsonValidationErrors('letras_pagadas');
});

it('un anticipo con saldo sólo acepta lo pagado que tenga abonos en el sistema', function () {
    $user = User::factory()->create();
    $venta = ventaConAnticipo();

    // Sin abonos: dejarlo pagado a medias no se sostendría al recalcular intereses.
    actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 1000,
        'motivo' => 'x',
    ])->assertStatus(422)->assertJsonValidationErrors('anticipo_pagado');

    pagar($venta, 2000, $user);

    actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 3000,
        'motivo' => 'x',
    ])->assertStatus(422)->assertJsonValidationErrors('anticipo_pagado');

    // Lo pagado coincide con los abonos: se acepta y el saldo se mantiene al recalcular.
    actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 2000,
        'motivo' => 'Anticipo con 1,500 pendientes',
    ])->assertOk()->assertJsonPath('data.despues.anticipo.saldo', 1500);

    $venta->refresh()->update(['intereses_activo' => true]);
    $venta->calcularIntereses();

    expect((float) letra($venta, 0, 'anticipo')->fresh()->saldo)->toBeGreaterThanOrEqual(1500.0);

    // Pagado completo sigue permitido aunque no haya abonos por todo.
    actingAs($user)->postJson("/api/ventas/{$venta->id}/ajustar-anticipo", [
        'anticipo' => 3500,
        'anticipo_pagado' => 3500,
        'motivo' => 'Pagado completo',
    ])->assertOk()->assertJsonPath('data.despues.anticipo.estado', 'pagado');
});

it('el comando muestra la vista previa y aplica con --aplicar', function () {
    $venta = ventaConAnticipo(3500, 1500);

    $this->artisan('ventas:ajustar-anticipo', ['venta' => 'MZ16-L8', '--anticipo' => 3500, '--letras-pagadas' => 3])
        ->expectsOutputToContain('Vista previa')
        ->assertSuccessful();

    expect((float) letra($venta, 0, 'anticipo')->fresh()->saldo)->toBe(1500.0);

    $this->artisan('ventas:ajustar-anticipo', [
        'venta' => 'MZ16-L8',
        '--anticipo' => 3500,
        '--letras-pagadas' => 3,
        '--motivo' => 'Corrección pedida por Diana',
        '--aplicar' => true,
    ])->expectsOutputToContain('Ajuste guardado')->assertSuccessful();

    expect((float) letra($venta, 0, 'anticipo')->fresh()->saldo)->toBe(0.0)
        ->and(letra($venta, 3)->fresh()->estado)->toBe('pagado')
        ->and(letra($venta, 4)->fresh()->estado)->toBe('pendiente');
});
