# Handoff: anticipo del contrato Mza 16 · Lote 8

Rama: `ajustar-anticipo` · Fecha: 14/12/2026

> Este repositorio es público: aquí no van el nombre completo del cliente, teléfonos
> ni credenciales. El contrato se identifica por manzana y lote.

## 1. El problema

Diana (quien opera el sistema de Maribel / Avita) reportó por WhatsApp (12/12/2026)
lo siguiente sobre el contrato de la **Mza 16, Lote 8**:

- El anticipo real es de **$3,500** y el cliente lo **pagó completo**.
- En el sistema aparecía como anticipo de $3,500 con **sólo $2,000 pagados**. El
  restante ($1,500) quedaba "arrastrando" y descuadraba las letras adeudadas.
- Jeremy lo "corrigió" cambiando el anticipo a **$2,000 pagado $2,000**. Con eso ya
  cuadran las letras vencidas, pero **no es lo correcto**.
- Lo correcto: **anticipo $3,500, pagado $3,500, letras 1 a 3 pagadas y pendiente
  desde la letra 4**.

## 2. Por qué pasa (código)

- El anticipo es una letra más: `letras.tipo = 'anticipo'`, `consecutivo = 0`. El
  mismo importe vive también en `ventas.enganche`.
- `PagoService::create` (`app/Services/Api/PagoService.php`, ~línea 132) reparte
  cada pago entre las letras pendientes **en orden**. Si el anticipo tiene saldo, el
  siguiente pago primero lo tapa y el resto se recorre: la letra 3 queda con saldo
  y aparecen letras "adeudadas" que no lo son.
- `PUT /api/letras/{id}` (`LetraService::update`, `app/Services/Api/LetraService.php:39`)
  sólo hace `$letra->update($data)`: **no** recalcula `saldo`/`estado` de la letra,
  ni `ventas.enganche`, ni `saldo_venta`/`proxima_letra_id`, ni deja bitácora.
  Así se hizo la corrección de Jeremy, por eso quedó "cuadrado pero mal".
- Saldo de una letra: el campo `letras.saldo` es la verdad para cobrar
  (`PagoService` lo usa); `Letra::montoRestante()` = monto − abonos activos sólo se
  usa al calcular intereses de letras pendientes vencidas.
- Las ventas importadas del padrón (`PadronImportService`) se crean con letras
  pagadas **sin pagos ni abonos** (no hay fechas reales de pago). Las de la
  migración de Maribel (`MigradorService::createLetras`) crean el anticipo
  pendiente y tienen comentado el pago inicial. Es normal que en esos contratos lo
  pagado no tenga abonos en el sistema.

## 3. Datos de producción que necesitaba (y no pude ver)

En la sesión donde se hizo esto **no había MCP de Coolify** (sólo la sesión
"DESARROLLO" lo tiene) ni acceso de red al servidor, así que **no se revisó la base
de producción**. Para confirmar el estado real del contrato hace falta:

- `ventas`: `id`, `folio`, `costo_lote`, `enganche`, `saldo_venta`, `estado`,
  `proxima_letra_id`.
- Todas sus `letras` (no canceladas): `id`, `tipo`, `consecutivo`, `monto`, `saldo`,
  `estado`, `fecha_vencimiento`.
- Los `abonos` activos por letra y los `pagos` de la venta (para saber si los
  $2,000 / $1,500 se registraron como pagos o sólo como saldo).
- Las `predios_observaciones` del predio (para ver si quedó rastro del cambio).

Consulta sugerida (en la terminal de la app en Coolify, `php artisan tinker`), de
sólo lectura:

```php
$v = App\Models\Venta::whereHas('predio', fn($q) => $q->where('manzana', '16')->where('lote', '8'))->with(['predio','letras.abonos'])->get(); $v->map(fn($x)=>['id'=>$x->id,'folio'=>$x->folio,'costo'=>$x->costo_lote,'enganche'=>$x->enganche,'saldo'=>$x->saldo_venta,'estado'=>$x->estado,'letras'=>$x->letras->map(fn($l)=>[$l->id,$l->tipo,$l->consecutivo,$l->monto,$l->saldo,$l->estado,$l->abonos->where('estado','activo')->sum('monto')])])->toJson();
```

(Si hay varias zonas con Mza 16 Lote 8, filtrar además por zona. Más sencillo aún:
el comando de la sección 4 sin `--anticipo` sólo muestra el estado del contrato.)

## 4. Qué se implementó

Commit `28b84cb` en `ajustar-anticipo`:

| Archivo | Qué hace |
|---|---|
| `app/Services/Api/AjusteAnticipoService.php` | Lógica del ajuste |
| `app/Http/Requests/Api/Venta/AjustarAnticipoRequest.php` | Validación de la API |
| `app/Http/Controllers/Api/VentaController.php` | Acción `ajustarAnticipo` |
| `routes/ventas.php` | `POST ventas/{venta}/ajustar-anticipo` |
| `app/Console/Commands/AjustarAnticipoCommand.php` | Comando `ventas:ajustar-anticipo` |
| `tests/Feature/Api/AjustarAnticipoTest.php` | 6 pruebas |

Qué hace el ajuste, en una transacción:

1. Letra de anticipo: `monto = anticipo`, `saldo = anticipo − anticipo_pagado`,
   `estado` pagado/pendiente.
2. `ventas.enganche = anticipo`.
3. Si se indica `letras_pagadas = N`: las primeras N mensualidades quedan pagadas
   (saldo 0, intereses en 0); las demás pendientes con `saldo = monto − abonos
   activos de esa letra` (respeta abonos parciales reales y lo avisa).
4. Recalcula intereses y caché de la venta (`saldo_venta`, `proxima_letra_id`); si la
   venta estaba "pagado" y quedan pendientes, vuelve a "pagando".
5. Deja una observación en el predio: antes/después, quién y motivo.

**No** modifica los montos de las mensualidades ni mueve/crea pagos o abonos.

Avisos que devuelve (no bloquean):

- Lo que el contrato da por pagado es mayor que los abonos activos en el sistema
  → esa diferencia se toma como "pagada fuera del sistema" (no entra a caja).
- El anticipo tiene más abonos que lo marcado como pagado.
- Anticipo + mensualidades no suman `costo_lote` (diferencia > $1).

Validaciones: venta no cancelada, que tenga letra de anticipo, `0 ≤ anticipo ≤
costo_lote`, `0 ≤ anticipo_pagado ≤ anticipo`, `0 ≤ letras_pagadas ≤ nº de letras`,
`motivo` obligatorio en la API (y para `--aplicar` en el comando). Si el anticipo
queda con saldo, `anticipo_pagado` debe coincidir con los abonos activos del anticipo:
una letra pendiente vencida recalcula su saldo como monto − abonos al calcular
intereses, así que un pago parcial "fuera del sistema" se perdería. Pagado completo
sí se permite sin abonos.

### Uso por API (para un botón en el front)

```http
POST /api/ventas/{id}/ajustar-anticipo
{
  "anticipo": 3500,
  "anticipo_pagado": 3500,
  "letras_pagadas": 3,
  "motivo": "Anticipo real de 3,500 pagado completo",
  "simular": true
}
```

Con `simular: true` responde `{aplicado: false, antes, despues, avisos}` sin guardar
nada. Igual sin `simular` lo guarda.

### Uso por consola (terminal de la app en Coolify)

```bash
# Ver el estado actual del contrato
php artisan ventas:ajustar-anticipo FOLIO

# Vista previa (no guarda)
php artisan ventas:ajustar-anticipo FOLIO --anticipo=3500 --letras-pagadas=3

# Aplicar
php artisan ventas:ajustar-anticipo FOLIO --anticipo=3500 --letras-pagadas=3 --aplicar --motivo="Anticipo real 3,500 pagado completo"
```

`FOLIO` es el folio del contrato o el id de la venta. `--pagado` es opcional; si no
se pone, el anticipo se toma como pagado completo.

## 5. Cómo correr las pruebas

`phpunit.xml` usa MySQL (`avt_testing` en `127.0.0.1:3306`, usuario `root`, sin
contraseña). En un entorno limpio:

```bash
composer install
cp .env.example .env && php artisan key:generate
# Con MariaDB/MySQL corriendo y root sin contraseña:
mysql -uroot -e "CREATE DATABASE IF NOT EXISTS avt_testing"
php artisan test tests/Feature/Api/AjustarAnticipoTest.php
```

Resultado: **6 pruebas, 56 aserciones, todas pasan**. Una reproduce el caso real:
anticipo de 3,500 con pago de 2,000, luego pago de 6,000 (3 letras) que se recorre
y deja la letra 3 con 1,500; tras el ajuste queda pendiente desde la 4 y el
siguiente pago cae en la 4.

Suite completa: 59 pasan, 1 omitida, **6 fallan sin relación con este cambio**
(`PredioTest`, `VentaCreationTest`, `VentaDocumentTest`, `PredioImportTest`); fallan
igual en el código anterior.

## 6. Qué falta

1. Revisar la rama y fusionarla a `main` (no se fusionó por si `main` despliega
   automáticamente en Coolify).
2. Con el despliegue hecho, correr la vista previa sobre el contrato Mza 16 Lote 8,
   revisar la tabla y avisos, y luego aplicar con `--aplicar --motivo=...`.
3. Decidir el botón en el front (otro repositorio) que use el endpoint con
   `simular: true` primero y luego confirmar.
4. Opcional: endurecer `PUT /api/letras/{id}` para que no cambie `monto` sin
   recalcular, o restringirlo a administradores. No se tocó porque en letras
   importadas (pagadas sin abonos) recalcular desde abonos las volvería pendientes.
5. La rama `claude/zen-ramanujan-ftm9gs` en origin se creó al iniciar la sesión y
   no tiene trabajo: se puede borrar.

## 7. Decisiones que te tocan

- **¿Los $1,500 se pagaron de verdad?** Confirmar con Diana. Si se pagaron fuera del
  sistema, el aviso de "pagado fuera del sistema" es esperado. Si no, falta un pago
  real y el anticipo debería quedar con saldo.
- **¿Registrar un pago de ajuste?** Hoy el ajuste no crea pagos (para no inflar los
  reportes de caja). Si quieren rastro en pagos/tickets, habría que agregar un
  método de pago "ajuste" que los reportes excluyan.
- **¿Quién puede usar el ajuste?** El endpoint sólo exige sesión (`auth:sanctum`),
  igual que el resto de la API. Decidir si se restringe por rol.
- **¿Recalcular mensualidades?** Si el contrato no cuadra con `costo_lote`, el ajuste
  sólo avisa. Decidir si se agrega una opción para recalcular montos.
- **MCP para la app:** `laravel/mcp` ya viene con Boost. Recomendación: sólo para el
  equipo de desarrollo, de lectura (contratos, letras, pagos) y con operaciones
  auditadas como ésta para escribir; no escritura libre a la base.
